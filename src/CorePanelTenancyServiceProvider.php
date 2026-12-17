<?php

declare(strict_types=1);

namespace CorePanelTenancy;

use CorePanel\Console\RunAutomaticDatabaseBackupCommand;
use CorePanel\Contracts\HorizonAccess;
use CorePanel\Contracts\PresenceCacheKeyResolver;
use CorePanel\Contracts\SettingsLogoUrlGenerator;
use CorePanel\Contracts\SystemUpdateSettingsAccess;
use CorePanel\Http\Controllers\Administration\AdministrationController;
use CorePanel\Http\Controllers\Administration\DatabaseBackupController;
use CorePanel\Support\Migrations\MigrationPathResolver;
use CorePanel\Support\Notifications\PendingNotificationRecovery;
use CorePanel\Support\Settings\BrandingChanged;
use CorePanel\Support\Settings\SettingsIndexRoute;
use CorePanel\Support\UserGroups\UserGroupWorkspaceRoute;
use CorePanelTenancy\Console\ConvertMySqlDatetimesCommand;
use CorePanelTenancy\Console\ConvertTimestampsToTimestamptzCommand;
use CorePanelTenancy\Console\InstallTenancyCommand;
use CorePanelTenancy\Console\TenancyRunAutomaticDatabaseBackupCommand;
use CorePanelTenancy\Console\UpdateTenancyCommand;
use CorePanelTenancy\Domain\Tenancy\Policies\TenantPolicy;
use CorePanelTenancy\Http\Controllers\Administration\TenancyAdministrationController;
use CorePanelTenancy\Http\Controllers\Administration\TenancyDatabaseBackupController;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupRestoreService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupSettings;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupTenancySupport;
use CorePanelTenancy\Support\Administration\SystemUpdates\CentralSystemUpdateSettingsAccess;
use CorePanelTenancy\Support\Horizon\TenantAwareHorizonAccess;
use CorePanelTenancy\Support\Media\TenantAwareUrlGenerator;
use CorePanelTenancy\Support\Notifications\TenantPendingNotificationRecovery;
use CorePanelTenancy\Support\Presence\TenantAwarePresenceCacheKeyResolver;
use CorePanelTenancy\Support\Settings\TenantAwareSettingsLogoUrlGenerator;
use CorePanelTenancy\Support\Settings\TenantSettingsIndexRoute;
use CorePanelTenancy\Support\Tenancy\CentralBrandingCache;
use CorePanelTenancy\Support\Tenancy\TenantSwitcher;
use CorePanelTenancy\Support\Tenancy\TenantUserGroupWorkspaceRoute;
use CorePanelTenancy\Support\TenantModelResolver;
use CorePanelTenancy\Support\TenantProvisioningTracker;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;

final class CorePanelTenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerTenantMigrationPaths();
        $this->mergeCorePanelAccessConfig();
        $this->mergeTimestampTzConversionConfig();
        $this->mergeFortifyMiddlewareConfig();
        $this->configureMediaLibraryForTenancy();
        $this->bindTenancyDatabaseBackups();
        $this->app->scoped(TenantProvisioningTracker::class);
        $this->app->bind(PendingNotificationRecovery::class, TenantPendingNotificationRecovery::class);
        $this->app->bind(SettingsIndexRoute::class, TenantSettingsIndexRoute::class);
        $this->app->bind(UserGroupWorkspaceRoute::class, TenantUserGroupWorkspaceRoute::class);
        $this->app->bind(SystemUpdateSettingsAccess::class, CentralSystemUpdateSettingsAccess::class);
        $this->app->bind(SettingsLogoUrlGenerator::class, TenantAwareSettingsLogoUrlGenerator::class);
        $this->app->bind(PresenceCacheKeyResolver::class, TenantAwarePresenceCacheKeyResolver::class);
        $this->app->bind(HorizonAccess::class, TenantAwareHorizonAccess::class);
    }

    private function registerTenantMigrationPaths(): void
    {
        $previousPackagePaths = MigrationPathResolver::tenantPackage();

        $this->appendMigrationPath('host_paths', __DIR__.'/../database/migrations');
        $this->appendMigrationPath('tenant_paths', __DIR__.'/../database/tenant-migrations');

        $this->refreshTenantMigrationParameters($previousPackagePaths);
    }

    /**
     * @param  list<string>  $previousPackagePaths
     */
    private function refreshTenantMigrationParameters(array $previousPackagePaths): void
    {
        $currentPackagePaths = MigrationPathResolver::tenantPackage();
        $packagePaths = array_unique([...$previousPackagePaths, ...$currentPackagePaths]);
        $configuredPaths = config('tenancy.migration_parameters.--path', []);
        $hostPaths = array_filter(
            is_array($configuredPaths) ? $configuredPaths : [],
            static fn (mixed $path): bool => is_string($path)
                && $path !== ''
                && ! in_array($path, $packagePaths, true),
        );

        config()->set('tenancy.migration_parameters.--path', array_values(array_unique([
            ...MigrationPathResolver::tenant(),
            ...$hostPaths,
        ])));
    }

    private function appendMigrationPath(string $key, string $path): void
    {
        /** @var list<string> $paths */
        $paths = array_values(array_filter(
            (array) config("core-panel.migrations.{$key}", []),
            static fn (mixed $configuredPath): bool => is_string($configuredPath) && $configuredPath !== '',
        ));

        config()->set("core-panel.migrations.{$key}", array_values(array_unique([...$paths, $path])));
    }

    public function boot(): void
    {
        Event::listen(BrandingChanged::class, static function (): void {
            app(CentralBrandingCache::class)->invalidate();
        });

        Event::listen(DatabaseCreated::class, static function (DatabaseCreated $event): void {
            app(TenantProvisioningTracker::class)->record($event);
        });
        $this->ensureUniversalMiddlewareGroup();
        $this->shareTenancyContext();
        $this->shareNavigation();
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'core-panel-tenancy');
        $tenantModel = config('tenancy.tenant_model');

        if (is_string($tenantModel) && $tenantModel !== '' && class_exists($tenantModel)) {
            Gate::policy($tenantModel, TenantPolicy::class);
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->commands([
            ConvertMySqlDatetimesCommand::class,
            ConvertTimestampsToTimestamptzCommand::class,
            InstallTenancyCommand::class,
            UpdateTenancyCommand::class,
        ]);

        $this->publishes([
            __DIR__.'/../stubs/app/Models/Tenant.php' => app_path('Models/Tenant.php'),
            __DIR__.'/../stubs/app/Providers/TenancyServiceProvider.php' => app_path('Providers/TenancyServiceProvider.php'),
            __DIR__.'/../stubs/routes/central.php' => base_path('routes/central.php'),
            __DIR__.'/../stubs/routes/tenant.php' => base_path('routes/tenant.php'),
            __DIR__.'/../stubs/routes/universal.php' => base_path('routes/universal.php'),
            __DIR__.'/../stubs/tests/Feature/CorePanelTenancyHostTest.php' => base_path('tests/Feature/CorePanelTenancyHostTest.php'),
            __DIR__.'/../routes/web/admin/settings.php' => base_path('routes/web/admin/settings.php'),
            __DIR__.'/../routes/web/tenants.php' => base_path('routes/web/tenants.php'),
        ], 'core-panel-tenancy-core');

        $this->publishes([
            __DIR__.'/../stubs/config/tenancy.php' => config_path('tenancy.php'),
        ], 'core-panel-tenancy-config');

        $this->publishes([
            ...$this->publishableMigrationsTree(__DIR__.'/../stubs/database/migrations', database_path('migrations')),
            ...$this->publishableTree(__DIR__.'/../stubs/database/seeders', database_path('seeders')),
        ], 'core-panel-tenancy-migrations');

        $this->publishes(
            $this->publishableTree(__DIR__.'/../stubs/lang', lang_path()),
            'core-panel-tenancy-lang',
        );

        $this->publishes(
            $this->publishableTree(__DIR__.'/../resources/lang', $this->app->langPath('vendor/core-panel-tenancy')),
            'core-panel-tenancy-lang-vendor',
        );

        $this->publishes([
            __DIR__.'/../resources/js/components/Users/UserTenantsTab.vue' => resource_path('js/components/Users/UserTenantsTab.vue'),
            __DIR__.'/../resources/js/pages/Admin/Administration/Index.vue' => resource_path('js/pages/Admin/Administration/Index.vue'),
            __DIR__.'/../resources/js/pages/Admin/Administration/components/DatabaseBackupsTab.vue' => resource_path('js/pages/Admin/Administration/components/DatabaseBackupsTab.vue'),
            __DIR__.'/../resources/js/pages/Admin/Administration/components/DatabaseBackupRestoreDialog.vue' => resource_path('js/pages/Admin/Administration/components/DatabaseBackupRestoreDialog.vue'),
            __DIR__.'/../resources/js/pages/Admin/Administration/components/DatabaseBackupSettingsDialog.vue' => resource_path('js/pages/Admin/Administration/components/DatabaseBackupSettingsDialog.vue'),
            __DIR__.'/../resources/js/pages/Admin/Tenants/Edit.vue' => resource_path('js/pages/Admin/Tenants/Edit.vue'),
            __DIR__.'/../resources/js/pages/Admin/Tenants/components/TenantForm.vue' => resource_path('js/pages/Admin/Tenants/components/TenantForm.vue'),
            __DIR__.'/../resources/js/pages/Admin/Users/Index.vue' => resource_path('js/pages/Admin/Users/Index.vue'),
        ], 'core-panel-tenancy-ui');
    }

    private function mergeCorePanelAccessConfig(): void
    {
        /** @var array<string, mixed> $coreAccess */
        $coreAccess = (array) config('core-panel-access', []);
        /** @var array<string, mixed> $tenancyAccess */
        $tenancyAccess = require __DIR__.'/../config/core-panel-access.php';

        $coreAccess['resources'] = array_merge(
            (array) ($coreAccess['resources'] ?? []),
            (array) ($tenancyAccess['resources'] ?? []),
        );

        $coreAccess['route_permissions'] = array_merge(
            (array) ($coreAccess['route_permissions'] ?? []),
            (array) ($tenancyAccess['route_permissions'] ?? []),
        );

        $coreAccess['route_name_prefix_aliases'] = array_replace(
            (array) ($tenancyAccess['route_name_prefix_aliases'] ?? []),
            (array) ($coreAccess['route_name_prefix_aliases'] ?? []),
        );

        $coreAccess['custom_permissions'] = array_values(array_unique(array_merge(
            (array) ($coreAccess['custom_permissions'] ?? []),
            (array) ($tenancyAccess['custom_permissions'] ?? []),
        )));

        $coreAccess['permission_groups'] = array_merge(
            (array) ($coreAccess['permission_groups'] ?? []),
            $this->resolveTenantPermissionGroups($tenancyAccess),
        );
        $coreAccess['groups'] = array_merge(
            (array) ($coreAccess['groups'] ?? []),
            $this->resolveTenantPermissionGroups($tenancyAccess, 'groups'),
        );

        $coreAccess['role_permissions'] = $this->mergeRolePermissions(
            (array) ($coreAccess['role_permissions'] ?? []),
            (array) ($tenancyAccess['role_permissions'] ?? []),
        );
        $coreAccess['roles'] = $this->mergeLegacyRolePermissions(
            (array) ($coreAccess['roles'] ?? []),
            (array) ($tenancyAccess['roles'] ?? []),
        );

        $coreAccess['role_groups'] = array_merge(
            (array) ($coreAccess['role_groups'] ?? []),
            (array) ($tenancyAccess['role_groups'] ?? []),
        );
        foreach ((array) ($tenancyAccess['roles'] ?? []) as $roleName => $roleConfig) {
            if (! is_array($roleConfig) || ! isset($roleConfig['group']) || ! is_string($roleConfig['group'])) {
                continue;
            }

            if (! isset($coreAccess['role_groups'][$roleName])) {
                $coreAccess['role_groups'][$roleName] = $roleConfig['group'];
            }
        }

        $coreAccess['display_names'] = array_merge_recursive(
            (array) ($coreAccess['display_names'] ?? []),
            (array) ($tenancyAccess['display_names'] ?? []),
        );

        config()->set('core-panel-access', $coreAccess);
    }

    /**
     * @param  array<string, mixed>  $tenancyAccess
     * @return array<string, list<string>>
     */
    private function resolveTenantPermissionGroups(array $tenancyAccess, string $scope = 'permission_groups'): array
    {
        $groups = (array) ($tenancyAccess[$scope] ?? []);
        if ($groups !== []) {
            return $groups;
        }

        return (array) ($tenancyAccess['groups'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $coreRoles
     * @param  array<string, mixed>  $tenantRoles
     * @return array<string, mixed>
     */
    private function mergeLegacyRolePermissions(array $coreRoles, array $tenantRoles): array
    {
        if (! array_key_exists('admin', $tenantRoles) || ! is_array($tenantRoles['admin'])) {
            return $coreRoles;
        }

        $tenantAdminPermissions = $tenantRoles['admin']['permissions'] ?? null;
        if (! is_array($tenantAdminPermissions)) {
            return $coreRoles;
        }

        $admin = $coreRoles['admin'] ?? null;
        if (! is_array($admin)) {
            $admin = [];
        }

        $coreAdmin = is_array($admin['permissions'] ?? null) ? (array) $admin['permissions'] : [];
        $coreRoles['admin']['permissions'] = array_values(array_unique(array_merge(
            $coreAdmin,
            $tenantAdminPermissions,
        )));

        return $coreRoles;
    }

    /**
     * @param  array<string, list<string>|string>  $coreRolePermissions
     * @param  array<string, list<string>|string>  $tenantRolePermissions
     * @return array<string, list<string>|string>
     */
    private function mergeRolePermissions(array $coreRolePermissions, array $tenantRolePermissions): array
    {
        if (! isset($tenantRolePermissions['admin'])) {
            return $coreRolePermissions;
        }

        $admin = (array) $tenantRolePermissions['admin'];
        if ($admin === ['*']) {
            $coreRolePermissions['admin'] = '*';

            return $coreRolePermissions;
        }

        $current = (array) ($coreRolePermissions['admin'] ?? []);
        if ($current === ['*']) {
            return $coreRolePermissions;
        }

        $coreRolePermissions['admin'] = array_values(array_unique(array_merge($current, $admin)));

        return $coreRolePermissions;
    }

    private function ensureUniversalMiddlewareGroup(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $middlewareGroups = $router->getMiddlewareGroups();

        if (array_key_exists('universal', $middlewareGroups)) {
            return;
        }

        $router->middlewareGroup('universal', []);
    }

    private function mergeFortifyMiddlewareConfig(): void
    {
        $fortifyMiddleware = array_values(array_unique([
            ...(array) config('fortify.middleware', ['web']),
            'universal',
            InitializeTenancyByDomain::class,
        ]));

        config()->set('fortify.middleware', $fortifyMiddleware);
    }

    private function configureMediaLibraryForTenancy(): void
    {
        if (! class_exists(DefaultUrlGenerator::class)) {
            return;
        }

        config()->set('media-library.url_generator', TenantAwareUrlGenerator::class);
    }

    private function mergeTimestampTzConversionConfig(): void
    {
        /** @var array<string, mixed> $databaseConfig */
        $databaseConfig = (array) config('core-panel.database', []);
        /** @var array<string, mixed> $conversionConfig */
        $conversionConfig = (array) ($databaseConfig['timestamp_tz_conversion'] ?? []);
        /** @var array<string, mixed> $datasets */
        $datasets = (array) ($conversionConfig['datasets'] ?? []);

        $datasets['tenancy'] = array_merge(
            (array) ($datasets['tenancy'] ?? []),
            [
                'domains' => ['created_at', 'updated_at'],
                'tenant_user_impersonation_tokens' => ['created_at'],
                'tenants' => ['created_at', 'updated_at'],
            ],
        );

        $datasets['tenant'] = array_merge(
            (array) ($datasets['tenant'] ?? []),
            [
                'activity_log' => ['created_at', 'updated_at'],
                'authentication_logs' => ['created_at', 'last_active_at', 'login_at', 'logout_at', 'updated_at'],
                'failed_jobs' => ['failed_at'],
                'file_folders' => ['created_at', 'updated_at'],
                'form_submissions' => ['created_at', 'updated_at'],
                'form_versions' => ['created_at', 'updated_at'],
                'forms' => ['created_at', 'updated_at'],
                'managed_files' => ['created_at', 'updated_at'],
                'oauth_access_tokens' => ['created_at', 'last_used_at', 'updated_at'],
                'oauth_clients' => ['created_at', 'updated_at'],
                'password_reset_tokens' => ['created_at'],
                'settings' => ['created_at', 'updated_at'],
                'social_accounts' => ['created_at', 'expires_at', 'updated_at'],
                'user_group_user' => ['created_at', 'updated_at'],
                'user_groups' => ['created_at', 'deleted_at', 'updated_at'],
                'users' => ['created_at', 'deleted_at', 'email_verified_at', 'invitation_accepted_at', 'invited_at', 'two_factor_confirmed_at', 'updated_at'],
            ],
        );

        $conversionConfig['datasets'] = $datasets;
        $databaseConfig['timestamp_tz_conversion'] = $conversionConfig;

        /** @var array<string, mixed> $mysqlConversionConfig */
        $mysqlConversionConfig = (array) ($databaseConfig['mysql_datetime_conversion'] ?? []);
        /** @var array<string, mixed> $mysqlDatasets */
        $mysqlDatasets = (array) ($mysqlConversionConfig['datasets'] ?? []);

        foreach (['tenancy', 'tenant'] as $dataset) {
            $mysqlDatasets[$dataset] = array_merge(
                (array) ($mysqlDatasets[$dataset] ?? []),
                (array) ($datasets[$dataset] ?? []),
            );
        }

        $mysqlConversionConfig['datasets'] = $mysqlDatasets;
        $databaseConfig['mysql_datetime_conversion'] = $mysqlConversionConfig;

        config()->set('core-panel.database', $databaseConfig);
    }

    private function bindTenancyDatabaseBackups(): void
    {
        $this->app->singleton(TenancyDatabaseBackupTenancySupport::class);
        $this->app->singleton(TenancyDatabaseBackupSettings::class);
        $this->app->singleton(TenancyDatabaseBackupService::class);
        $this->app->singleton(TenancyDatabaseBackupRestoreService::class);
        $this->app->singleton(AdministrationController::class, TenancyAdministrationController::class);
        $this->app->singleton(DatabaseBackupController::class, TenancyDatabaseBackupController::class);
        $this->app->singleton(RunAutomaticDatabaseBackupCommand::class, TenancyRunAutomaticDatabaseBackupCommand::class);
    }

    private function shareTenancyContext(): void
    {
        Inertia::share('tenancy', static function (): array {
            $isCentral = ! tenancy()->initialized;

            return [
                'isCentral' => $isCentral,
                'isTenant' => ! $isCentral,
                'managementUrl' => self::tenantManagementUrl(),
            ];
        });
    }

    private static function tenantManagementUrl(): ?string
    {
        return ! tenancy()->initialized
            && Route::has('tenants.index')
            && Gate::allows('viewAny', app(TenantModelResolver::class)->tenantModelClass())
                ? route('tenants.index', absolute: false)
                : null;
    }

    private function shareNavigation(): void
    {
        Inertia::share(
            'navigation.tenant_switcher',
            static fn (): ?array => app(TenantSwitcher::class)->forRequest(request()),
        );

        Inertia::share('adminNavigation', static function (): array {
            $managementUrl = self::tenantManagementUrl();

            return [
                'administrationPermissions' => tenancy()->initialized ? ['horizon.view'] : null,
                'userMenuLinks' => $managementUrl === null ? [] : [[
                    'href' => $managementUrl,
                    'iconName' => 'building',
                    'labelKey' => 'page-tenants.page_title',
                ]],
            ];
        });
    }

    /**
     * @return array<string, string>
     */
    private function publishableTree(string $sourceRoot, string $destinationRoot): array
    {
        if (! is_dir($sourceRoot)) {
            return [];
        }

        $paths = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $sourcePath = $file->getPathname();
            $relativePath = ltrim(str_replace($sourceRoot, '', $sourcePath), DIRECTORY_SEPARATOR);
            $paths[$sourcePath] = rtrim($destinationRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relativePath;
        }

        return $paths;
    }

    /**
     * @return array<string, string>
     */
    private function publishableMigrationsTree(string $sourceRoot, string $destinationRoot): array
    {
        if (! is_dir($sourceRoot)) {
            return [];
        }

        $paths = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $sourcePath = $file->getPathname();
            $relativePath = ltrim(str_replace($sourceRoot, '', $sourcePath), DIRECTORY_SEPARATOR);
            $destinationPath = $relativePath;

            $paths[$sourcePath] = rtrim($destinationRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$destinationPath;
        }

        return $paths;
    }
}
