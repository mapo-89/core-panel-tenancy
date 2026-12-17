<?php

declare(strict_types=1);

use CorePanel\Contracts\SettingsLogoUrlGenerator;
use CorePanel\Support\Migrations\ManagedMigrationScaffoldMigrator;
use CorePanel\Support\Migrations\MigrationPathResolver;
use CorePanel\Support\Permissions\RoutePermissionResolver;
use CorePanel\Support\Publishing\CorePanelPublisher;
use CorePanelTenancy\Console\InstallTenancyCommand;
use CorePanelTenancy\Console\UpdateTenancyCommand;
use CorePanelTenancy\CorePanelTenancyServiceProvider;
use CorePanelTenancy\Support\Install\HandleInertiaRequestsTenancyMerger;
use CorePanelTenancy\Support\Install\InertiaPageResolverTenancyMerger;
use CorePanelTenancy\Support\Install\TenancyAdministrationPageMigrator;
use CorePanelTenancy\Support\Install\TenancyUpdateMigrationRunner;
use CorePanelTenancy\Support\Install\ViteConfigTenancyMerger;
use CorePanelTenancy\Support\Media\TenantAwareUrlGenerator;
use CorePanelTenancy\Support\Settings\TenantAwareSettingsLogoUrlGenerator;
use CorePanelTenancy\Support\Tenancy\CentralImpersonationContext;
use CorePanelTenancy\Support\Tenancy\TenantSwitcher;
use CorePanelTenancy\Support\Wayfinder\WayfinderRouteUrlNormalizer;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

function tenancyMigrationStubPath(string $filename, string $scope = ''): string
{
    $roots = match ($scope) {
        'tenancy' => [__DIR__.'/../../database/migrations'],
        'tenant' => [
            __DIR__.'/../../stubs/database/migrations/tenant',
            __DIR__.'/../../database/tenant-migrations',
            __DIR__.'/../../../core-panel/database/migrations',
        ],
        default => [__DIR__.'/../../stubs/database/migrations'],
    };

    foreach ($roots as $root) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() === $filename) {
                return $file->getPathname();
            }
        }
    }

    return $roots[0].'/'.$filename;
}

function makeTenancyUpdateBasePath(string $suffix): string
{
    return corePanelTestTemporaryPath('tenancy-update-'.$suffix);
}

function readTenancyPublishManifest(string $basePath): array
{
    $contents = file_get_contents($basePath.'/storage/app/core-panel/published.json');

    expect($contents)->not->toBeFalse();

    $decoded = json_decode((string) $contents, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded)->toBeArray();

    return $decoded;
}

it('inherits central permission rules for tenant CorePanel routes and respects exact tenant overrides', function (): void {
    config()->set('core-panel-access.route_permissions', array_replace(config('core-panel-access.route_permissions'), [
        'core-panel.forms.submissions.attachment' => 'host.custom',
        'tenant.core-panel.forms.submissions.export' => 'host.export',
        'tenant.core-panel.user-groups.preview' => null,
    ]));
    config()->set('core-panel-access.ignored_route_names', [
        'core-panel.users.edit',
        'tenant.core-panel.users.show',
    ]);

    $resolver = app(RoutePermissionResolver::class);
    $permission = fn (string $name): ?string => $resolver->resolve((new Route('GET', '/', fn () => null))->name($name));

    expect($permission('tenant.core-panel.user-groups.import'))->toBe('user-groups.import')
        ->and($permission('tenant.core-panel.user-groups.permissions.update'))->toBeNull()
        ->and($permission('tenant.core-panel.users.destroy'))->toBe('users.delete')
        ->and($permission('tenant.core-panel.users.edit'))->toBeNull()
        ->and($permission('tenant.core-panel.users.show'))->toBeNull()
        ->and($permission('tenant.core-panel.forms.submissions.attachment'))->toBe('host.custom')
        ->and($permission('tenant.core-panel.forms.submissions.export'))->toBe('host.export')
        ->and($permission('tenant.core-panel.user-groups.preview'))->toBeNull()
        ->and($permission('tenant.tenants.impersonate'))->toBeNull();
});

it('registers central tenancy migrations and tenant-specific migration overrides', function (): void {
    $basePath = makeTenancyUpdateBasePath('package-migration-paths');
    $hostMigrations = MigrationPathResolver::host($basePath);
    $tenantMigrations = MigrationPathResolver::tenant($basePath);
    $authenticationLogMigration = collect($tenantMigrations)->first(
        static fn (string $path): bool => basename($path) === '2026_01_01_000021_create_authentication_logs_table.php',
    );

    expect($hostMigrations)->toContain((string) realpath(__DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php'))
        ->and($tenantMigrations)->not->toContain((string) realpath(__DIR__.'/../../../core-panel/database/migrations/2026_01_01_000021_create_authentication_logs_table.php'))
        ->and($authenticationLogMigration)->toBe((string) realpath(__DIR__.'/../../database/tenant-migrations/2026_01_01_000021_create_authentication_logs_table.php'))
        ->and(array_map('basename', $tenantMigrations))->toBe(array_values(array_unique(array_map('basename', $tenantMigrations))));
});

it('refreshes materialized tenancy migration parameters after registering addon paths', function (): void {
    config()->set('core-panel.migrations.tenant_paths', []);

    $materializedPaths = MigrationPathResolver::tenant();
    $customTenantMigrationPath = base_path('database/application-tenant-migrations');
    $materializedAuthenticationLogMigration = collect($materializedPaths)->first(
        static fn (string $path): bool => basename($path) === '2026_01_01_000021_create_authentication_logs_table.php',
    );

    config()->set('tenancy.migration_parameters', [
        '--force' => false,
        '--path' => [...$materializedPaths, $customTenantMigrationPath, $customTenantMigrationPath],
        '--realpath' => true,
        '--step' => 2,
    ]);

    (new CorePanelTenancyServiceProvider(app()))->register();

    $migrationParameters = config('tenancy.migration_parameters');

    if (! is_array($migrationParameters)) {
        throw new UnexpectedValueException('Expected tenancy migration parameters to be an array.');
    }

    $refreshedPaths = $migrationParameters['--path'] ?? null;

    if (! is_array($refreshedPaths)) {
        throw new UnexpectedValueException('Expected tenancy migration paths to be an array.');
    }

    $refreshedAuthenticationLogMigration = collect($refreshedPaths)->first(
        static fn (mixed $path): bool => is_string($path)
            && basename($path) === '2026_01_01_000021_create_authentication_logs_table.php',
    );

    expect($materializedAuthenticationLogMigration)
        ->toBe((string) realpath(__DIR__.'/../../../core-panel/database/migrations/2026_01_01_000021_create_authentication_logs_table.php'))
        ->and($refreshedPaths)->toBe([...MigrationPathResolver::tenant(), $customTenantMigrationPath])
        ->and($refreshedAuthenticationLogMigration)
        ->toBe((string) realpath(__DIR__.'/../../database/tenant-migrations/2026_01_01_000021_create_authentication_logs_table.php'))
        ->and($migrationParameters['--force'])->toBeFalse()
        ->and($migrationParameters['--realpath'])->toBeTrue()
        ->and($migrationParameters['--step'])->toBe(2);
});

it('keeps tenancy migration baselines aligned with package migration contents', function (): void {
    foreach (ManagedMigrationScaffoldMigrator::tenancyHostScaffolds() as $legacyPath => $legacyHash) {
        $packageMigration = __DIR__.'/../../database/migrations/'.basename($legacyPath);

        expect(hash_file('sha256', $packageMigration))->toBe($legacyHash);
    }

    foreach (ManagedMigrationScaffoldMigrator::coreTenantScaffolds() as $legacyPath => $legacyHash) {
        $basename = basename($legacyPath);
        $packageMigration = $basename === '2026_01_01_000021_create_authentication_logs_table.php'
            ? __DIR__.'/../../database/tenant-migrations/'.$basename
            : __DIR__.'/../../../core-panel/database/migrations/'.$basename;

        expect(hash_file('sha256', $packageMigration))->toBe($legacyHash);
    }
});

it('publishes the stancl tenancy foundation for host applications', function (): void {
    $readme = file_get_contents(__DIR__.'/../../README.md');
    $installCommand = file_get_contents(__DIR__.'/../../src/Console/InstallTenancyCommand.php');
    $provider = file_get_contents(__DIR__.'/../../src/CorePanelTenancyServiceProvider.php');
    $tenantController = file_get_contents(__DIR__.'/../../src/Http/Controllers/TenantController.php');
    $storeTenantRequest = file_get_contents(__DIR__.'/../../src/Http/Requests/StoreTenantRequest.php');
    $updateTenantRequest = file_get_contents(__DIR__.'/../../src/Http/Requests/UpdateTenantRequest.php');
    $upsertTenantSuperAdminAction = file_get_contents(__DIR__.'/../../src/Domain/Tenancy/Actions/UpsertTenantSuperAdminAction.php');
    $tenantModel = file_get_contents(__DIR__.'/../../stubs/app/Models/Tenant.php');
    $centralRouteFile = file_get_contents(__DIR__.'/../../stubs/routes/central.php');
    $tenancyConfig = file_get_contents(__DIR__.'/../../stubs/config/tenancy.php');
    $tenantRouteFile = file_get_contents(__DIR__.'/../../stubs/routes/tenant.php');
    $universalRouteFile = file_get_contents(__DIR__.'/../../stubs/routes/universal.php');
    $tenantCentralRouteFile = file_get_contents(__DIR__.'/../../routes/web/tenants.php');
    $tenantSettingsRouteFile = file_get_contents(__DIR__.'/../../routes/web/admin/settings.php');
    $tenantUsersOverride = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Users/Index.vue');
    $tenantIndexPage = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Tenants/Index.vue');
    $tenantEditPage = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Tenants/Edit.vue');
    $tenantTab = file_get_contents(__DIR__.'/../../resources/js/components/Users/UserTenantsTab.vue');
    $tenantForm = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Tenants/components/TenantForm.vue');
    $tenantImpersonationController = file_get_contents(__DIR__.'/../../src/Http/Controllers/CentralTenantImpersonationController.php');
    $tenantAppImpersonationController = file_get_contents(__DIR__.'/../../src/Http/Controllers/TenantImpersonationController.php');
    $leaveTenantImpersonationController = file_get_contents(__DIR__.'/../../src/Http/Controllers/LeaveTenantImpersonationController.php');
    $centralImpersonationContext = file_get_contents(__DIR__.'/../../src/Support/Tenancy/CentralImpersonationContext.php');
    $tenantSwitcher = file_get_contents(__DIR__.'/../../src/Support/Tenancy/TenantSwitcher.php');
    $coreAdminTheme = file_get_contents(__DIR__.'/../../../core-panel/resources/css/theme/_admin.css');
    $coreSidebar = file_get_contents(__DIR__.'/../../../core-panel/resources/js/layouts/components/AppSidebar.vue');
    $appServiceProviderStub = file_get_contents(__DIR__.'/../../stubs/app/Providers/AppServiceProvider.php');
    $addonTypesAwareUsersIndex = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Users/Index.vue');
    $tenancyServiceProviderStub = file_get_contents(__DIR__.'/../../stubs/app/Providers/TenancyServiceProvider.php');
    $appServiceProviderTenancyMerger = file_get_contents(__DIR__.'/../../src/Support/Install/AppServiceProviderTenancyMerger.php');
    $corePanelTypesTenancyMerger = file_get_contents(__DIR__.'/../../src/Support/Install/CorePanelTypesTenancyMerger.php');
    $handleInertiaRequestsTenancyMerger = file_get_contents(__DIR__.'/../../src/Support/Install/HandleInertiaRequestsTenancyMerger.php');
    $appServiceProviderTenancyHook = file_get_contents(__DIR__.'/../../stubs/merge/app-service-provider.tenancy-hook.stub');
    $corePanelTenancyContextStub = file_get_contents(__DIR__.'/../../stubs/merge/core-panel-tenancy-context.stub');
    $sessionCookieMiddleware = file_get_contents(__DIR__.'/../../src/Http/Middleware/SetTenantAwareSessionCookie.php');
    $handleInertiaRequests = file_get_contents(__DIR__.'/../../../core-panel/stubs/app/Http/Middleware/HandleInertiaRequests.php');
    $corePanelSharedProps = file_get_contents(__DIR__.'/../../../core-panel/src/Support/Inertia/CorePanelSharedProps.php');
    $tenantsMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000001_create_tenants_table.php', 'tenancy'));
    $domainsMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000020_create_domains_table.php', 'tenancy'));
    $impersonationTokensMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php', 'tenancy'));
    $tenantUsersMigration = file_get_contents(tenancyMigrationStubPath('0001_01_01_000000_create_users_table.php', 'tenant'));
    $tenantSettingsMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000003_create_core_panel_settings_table.php', 'tenant'));
    $tenantUserGroupsMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000019_create_user_groups_table.php', 'tenant'));
    $tenantPermissionMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000014_create_permission_tables.php', 'tenant'));
    $tenantOauthAuthCodesMigration = file_get_contents(tenancyMigrationStubPath('2016_06_01_000001_create_oauth_auth_codes_table.php', 'tenant'));
    $tenantOauthAccessTokensMigration = file_get_contents(tenancyMigrationStubPath('2016_06_01_000002_create_oauth_access_tokens_table.php', 'tenant'));
    $tenantOauthAccessTokensLastUsedMigration = file_get_contents(tenancyMigrationStubPath('2026_01_01_000022_add_last_used_at_to_oauth_access_tokens_table.php', 'tenant'));
    $tenantOauthClientsMigration = file_get_contents(tenancyMigrationStubPath('2016_06_01_000004_create_oauth_clients_table.php', 'tenant'));
    $tenantOauthDeviceCodesMigration = file_get_contents(tenancyMigrationStubPath('2024_06_01_000001_create_oauth_device_codes_table.php', 'tenant'));
    $tenantMediaMigration = file_get_contents(tenancyMigrationStubPath('2019_01_01_000001_create_media_table.php', 'tenant'));
    $tenantAwareUrlGenerator = file_get_contents(__DIR__.'/../../src/Support/Media/TenantAwareUrlGenerator.php');
    $tenantDatabaseSeeder = file_get_contents(__DIR__.'/../../stubs/database/seeders/Tenant/TenantDatabaseSeeder.php');
    $tenantRolePermissionSeeder = file_get_contents(__DIR__.'/../../stubs/database/seeders/Tenant/TenantRolePermissionSeeder.php');
    $tenantGermanTranslations = file_get_contents(__DIR__.'/../../resources/lang/de/page-tenants.php');
    $tenantEnglishTranslations = file_get_contents(__DIR__.'/../../resources/lang/en/page-tenants.php');
    $tenantGermanTenancyTranslations = file_get_contents(__DIR__.'/../../resources/lang/de/tenancy.php');
    $tenantEnglishTenancyTranslations = file_get_contents(__DIR__.'/../../resources/lang/en/tenancy.php');
    $upsertTenantSuperAdminAction = file_get_contents(__DIR__.'/../../src/Domain/Tenancy/Actions/UpsertTenantSuperAdminAction.php');
    $tenantSettingsController = file_get_contents(__DIR__.'/../../src/Http/Controllers/SettingsController.php');

    expect($readme)->toContain('Read-only split repository')
        ->and($readme)->toContain('mapo-89/core-panel-monorepo')
        ->and($readme)->toContain('composer update mapo-89/core-panel-tenancy')
        ->and($readme)->toContain('php artisan core-panel:tenancy:update --force')
        ->and($readme)->toContain('composer update mapo-89/core-panel mapo-89/core-panel-tenancy')
        ->and($readme)->toContain('php artisan core-panel:update --force --with-addon-updates')
        ->and($readme)->toContain('npm install')
        ->and($readme)->toContain('npm run build')
        ->and($readme)->toContain('php artisan optimize:clear')
        ->and($readme)->toContain('git rm -r --cached -- resources/js/actions resources/js/routes resources/js/wayfinder public/build public/hot')
        ->and($readme)->toContain('applies outstanding central migrations, and then runs `tenants:migrate --force`')
        ->and($installCommand)->toContain('core-panel-tenancy-core')
        ->and($installCommand)->toContain('core-panel-tenancy-config')
        ->and($installCommand)->toContain('core-panel-tenancy-migrations')
        ->and($installCommand)->toContain('core-panel-tenancy-lang-vendor')
        ->and($installCommand)->not->toContain("'core-panel-tenancy-ui'")
        ->and($installCommand)->toContain('CorePanelPublisher::class')
        ->and($installCommand)->toContain('publishForProvider(')
        ->and($installCommand)->not->toContain("\$this->call('vendor:publish'")
        ->and($installCommand)->toContain('AppServiceProviderTenancyMerger')
        ->and($installCommand)->toContain('CorePanelTypesTenancyMerger')
        ->and($installCommand)->toContain('HandleInertiaRequestsTenancyMerger')
        ->and($installCommand)->toContain('InertiaPageResolverTenancyMerger')
        ->and($installCommand)->toContain('TenancyAdministrationPageMigrator')
        ->and($installCommand)->toContain('ViteConfigTenancyMerger')
        ->and($installCommand)->toContain('appServiceProviderTenancyMerger->merge();')
        ->and($installCommand)->toContain('corePanelTypesTenancyMerger->merge();')
        ->and($installCommand)->toContain('handleInertiaRequestsTenancyMerger->merge();')
        ->and($installCommand)->toContain('administrationPageMigrator->migrate();')
        ->and($installCommand)->toContain("database_path('migrations/2026_01_01_000021_add_data_column_to_existing_tenants_table.php')")
        ->and($installCommand)->toContain("resource_path('js/routes/core-panel/tenants.ts')")
        ->and($installCommand)->toContain("'CENTRAL_DOMAINS' =>")
        ->and($installCommand)->toContain("config('tenancy.central_domains_env', '')")
        ->and($installCommand)->toContain("return \$domains === ['127.0.0.1', 'localhost'];")
        ->and($installCommand)->toContain("'TENANCY_CENTRAL_CONNECTION' =>")
        ->and($installCommand)->toContain("config('tenancy.database.central_connection_env', '')")
        ->and($installCommand)->toContain("config('database.default_env', '')")
        ->and($installCommand)->not->toContain('CORE_PANEL_TENANCY_ADAPTER')
        ->and($installCommand)->not->toContain('CORE_PANEL_TENANCY_MODE')
        ->and($provider)->toContain('core-panel-tenancy-core')
        ->and($provider)->toContain('mergeFortifyMiddlewareConfig')
        ->and($provider)->toContain('configureMediaLibraryForTenancy')
        ->and($provider)->toContain('shareTenancyContext')
        ->and($provider)->toContain('shareNavigation')
        ->and($provider)->toContain('SettingsLogoUrlGenerator::class')
        ->and($provider)->toContain('TenantAwareSettingsLogoUrlGenerator::class')
        ->and($provider)->toContain("Inertia::share('tenancy'")
        ->and($provider)->toContain("Inertia::share(\n            'navigation.tenant_switcher'")
        ->and($provider)->toContain("config()->set('fortify.middleware', \$fortifyMiddleware);")
        ->and($provider)->toContain("config()->set('media-library.url_generator', TenantAwareUrlGenerator::class);")
        ->and($provider)->toContain('InitializeTenancyByDomain::class')
        ->and($provider)->toContain("middlewareGroup('universal', [])")
        ->and($provider)->toContain("stubs/routes/central.php' => base_path('routes/central.php')")
        ->and($provider)->toContain("stubs/routes/tenant.php' => base_path('routes/tenant.php')")
        ->and($provider)->toContain("stubs/routes/universal.php' => base_path('routes/universal.php')")
        ->and($provider)->toContain("routes/web/admin/settings.php' => base_path('routes/web/admin/settings.php')")
        ->and($provider)->toContain("routes/web/tenants.php' => base_path('routes/web/tenants.php')")
        ->and($provider)->not->toContain('stubs/app/Providers/AppServiceProvider.php')
        ->and($provider)->toContain("publishableMigrationsTree(__DIR__.'/../stubs/database/migrations', database_path('migrations'))")
        ->and($provider)->toContain("publishableTree(__DIR__.'/../stubs/database/seeders', database_path('seeders'))")
        ->and($provider)->toContain("publishableTree(__DIR__.'/../stubs/lang', lang_path())")
        ->and($provider)->toContain("publishableTree(__DIR__.'/../resources/lang', \$this->app->langPath('vendor/core-panel-tenancy'))")
        ->and($provider)->toContain("resources/js/pages/Admin/Users/Index.vue' => resource_path('js/pages/Admin/Users/Index.vue')")
        ->and($tenantRouteFile)->toContain('new ReflectionClass(CorePanelServiceProvider::class)')
        ->and($tenantRouteFile)->toContain("\$hostWebRoutesManifest = base_path('routes/web/routes.php');")
        ->and($tenantRouteFile)->toContain("\$packageWebRoutesManifest = \$corePanelPackageRoot.'/stubs/routes/web/routes.php';")
        ->and($tenantRouteFile)->toContain('is_file($hostWebRoutesManifest)')
        ->and($tenantRouteFile)->toContain('Unable to locate CorePanel tenant web route fragment')
        ->and($tenantUsersOverride)->toContain('resyncManagedRoles')
        ->and($tenantUsersOverride)->toContain("'assignableRoles'")
        ->and($tenantUsersOverride)->toContain("'canAssignRoles'")
        ->and($tenantUsersOverride)->toContain("from '@core-panel-tenancy/components/Users/UserTenantsTab.vue'")
        ->and($tenantUsersOverride)->toContain("from '@core-panel-tenancy/pages/Admin/Tenants/components/TenantForm.vue'")
        ->and($tenantUsersOverride)->not->toContain("from '@/components/")
        ->and($tenantUsersOverride)->not->toContain("from '@/pages/")
        ->and($tenantIndexPage)->toContain("from '@core-panel-tenancy/components/Users/UserTenantsTab.vue'")
        ->and($tenantIndexPage)->toContain("from '@core-panel-tenancy/pages/Admin/Tenants/components/TenantForm.vue'")
        ->and($tenantEditPage)->toContain("from '@core-panel-tenancy/pages/Admin/Tenants/components/TenantForm.vue'")
        ->and($tenantTab)->toContain("from '@core-panel-tenancy/pages/Admin/Tenants/components/TenantForm.vue'")
        ->and($tenantForm)->not->toContain("from '@/components/")
        ->and($tenantForm)->not->toContain("from '@/pages/")
        ->and($appServiceProviderTenancyMerger)->toContain('stubs/app/Providers/AppServiceProvider.php')
        ->and($appServiceProviderTenancyMerger)->toContain('stubs/merge/app-service-provider.tenancy-hook.stub')
        ->and($handleInertiaRequestsTenancyMerger)->toContain('app/Http/Middleware/HandleInertiaRequests.php')
        ->and($handleInertiaRequestsTenancyMerger)->toContain('TenantSwitcher::class')
        ->and($handleInertiaRequestsTenancyMerger)->toContain("'tenant_switcher' => fn (): ?array =>")
        ->and($handleInertiaRequestsTenancyMerger)->toContain('app(\\\\CorePanelTenancy\\\\Support\\\\Tenancy\\\\TenantSwitcher::class)->forRequest(\$request)')
        ->and($handleInertiaRequestsTenancyMerger)->toContain('forRequest(\$request)')
        ->and($installCommand)->toContain('inertiaPageResolverTenancyMerger->merge();')
        ->and($installCommand)->toContain('viteConfigTenancyMerger->merge();')
        ->and($appServiceProviderTenancyHook)->toContain('Vite::createAssetPathsUsing(')
        ->and($appServiceProviderTenancyHook)->toContain('CommandFinished $event')
        ->and($corePanelTypesTenancyMerger)->toContain('stubs/merge/core-panel-tenancy-context.stub')
        ->and($corePanelTenancyContextStub)->toContain('export type CorePanelTenancyContext = {')
        ->and($appServiceProviderStub)->toContain("if (function_exists('global_asset')) {")
        ->and($appServiceProviderStub)->toContain('Vite::createAssetPathsUsing(')
        ->and($appServiceProviderStub)->toContain('Event::listen(static function (CommandFinished $event) use ($wayfinderRouteUrlNormalizer): void {')
        ->and($appServiceProviderStub)->toContain('app($wayfinderRouteUrlNormalizer)->normalize();')
        ->and($tenancyServiceProviderStub)->toContain('use Stancl\Tenancy\Controllers\TenantAssetsController;')
        ->and($tenancyServiceProviderStub)->toContain('TenantAssetsController::$tenancyMiddleware = Middleware\InitializeTenancyByDomain::class;')
        ->and($tenantModel)->toContain('class Tenant extends BaseTenant implements TenantWithDatabase')
        ->and($tenantModel)->toContain('use HasDatabase;')
        ->and($tenantModel)->toContain('use HasDomains;')
        ->and($tenantModel)->toContain('public function getDisplayNameAttribute(): string')
        ->and($tenantModel)->toContain('return $this->primary_domain ?? (string) $this->getKey();')
        ->and($tenantModel)->not->toContain('getCustomColumns')
        ->and($tenantController)->toContain("return redirect()->route('core-panel.users.index', ['tab' => 'tenants']);")
        ->and($tenantController)->toContain('public function dtApi(): JsonResponse')
        ->and($tenantController)->toContain('public function edit(string $tenant): Response')
        ->and($tenantController)->toContain('UpsertTenantSuperAdminAction')
        ->and($tenantController)->toContain("Inertia::render('Admin/Tenants/Index'")
        ->and($tenantController)->toContain("return 'tenants.index';")
        ->and($tenantImpersonationController)->toContain('ImpersonationToken::create([')
        ->and($tenantImpersonationController)->toContain("route('tenant.core-panel.dashboard', absolute: false)")
        ->and($tenantAppImpersonationController)->toContain('ImpersonationToken::findOrFail($token)')
        ->and($leaveTenantImpersonationController)->toContain('return Inertia::location($url);')
        ->and($centralImpersonationContext)->toContain("public const SESSION_KEY = 'tenant_impersonation.central_user_id';")
        ->and($tenantSwitcher)->toContain('public function forRequest(Request $request): ?array')
        ->and($tenantSwitcher)->toContain("'tenant.tenants.impersonate'")
        ->and($tenantSwitcher)->toContain("'tenants.impersonate'")
        ->and($provider)->not->toContain("'tenant.tenants.impersonate' => 'tenants.update'")
        ->and($tenantRolePermissionSeeder)->toContain("unset(\$tenantAccess['route_permissions']['tenants.dtApi']);")
        ->and($tenantRolePermissionSeeder)->toContain("unset(\$tenantAccess['route_permissions']['tenants.index']);")
        ->and($tenantRolePermissionSeeder)->toContain("unset(\$tenantAccess['route_permissions']['tenants.data']);")
        ->and($storeTenantRequest)->toContain("'database_name' => ['nullable', 'string', 'max:255']")
        ->and($storeTenantRequest)->toContain("'super_admin_password' => ['required', 'confirmed', Password::defaults()]")
        ->and($updateTenantRequest)->toContain('shouldManageTenantSuperAdmin')
        ->and($upsertTenantSuperAdminAction)->toContain("Role::findOrCreate('super-admin', 'web');")
        ->and($tenancyConfig)->toContain("'tenant_model' => Tenant::class")
        ->and($tenancyConfig)->toContain('use CorePanel\Support\Migrations\MigrationPathResolver;')
        ->and($tenancyConfig)->toContain('UserImpersonation::class')
        ->and($tenancyConfig)->toContain('UniversalRoutes::class')
        ->and($tenantsMigration)->toContain('$table->timestampsTz();')
        ->and($domainsMigration)->toContain('$table->timestampsTz();')
        ->and($impersonationTokensMigration)->toContain("\$table->timestampTz('created_at');")
        ->and($tenantUsersMigration)->toContain("\$table->timestampTz('email_verified_at')->nullable();")
        ->and($tenantUsersMigration)->toContain('$table->softDeletesTz();')
        ->and($tenantUsersMigration)->toContain('$table->timestampsTz();')
        ->and($tenancyConfig)->toContain("'asset_helper_tenancy' => false")
        ->and($tenancyConfig)->toContain("'--path' => MigrationPathResolver::tenant()")
        ->and($tenancyConfig)->toContain("'--class' => 'Database\\\\Seeders\\\\Tenant\\\\TenantDatabaseSeeder'")
        ->and($tenantUsersOverride)->toContain("key: 'tenants'")
        ->and($tenantUsersOverride)->toContain("label: 'page-tenants.page_title'")
        ->and($tenantUsersOverride)->toContain("panelSurfaceVariant: 'card'")
        ->and($addonTypesAwareUsersIndex)->toContain('CorePanelTenancyContext')
        ->and($tenantUsersOverride)->toContain('const canManageTenants = computed(')
        ->and($tenantUsersOverride)->toContain('page.props.tenancy?.isCentral === true')
        ->and($tenantUsersOverride)->toContain("import UserTenantsTab from '@core-panel-tenancy/components/Users/UserTenantsTab.vue'")
        ->and($tenantTab)->toContain("import { useDateTime } from '@core-panel/composables/useDateTime'")
        ->and($tenantTab)->toContain('const { formatDateTime } = useDateTime()')
        ->and($tenantTab)->toContain('formatDateTime(String(row.created_at))')
        ->and($tenantEditPage)->toContain("import TenantForm from '@core-panel-tenancy/pages/Admin/Tenants/components/TenantForm.vue'")
        ->and($tenantTab)->toContain('destroy as destroyTenant')
        ->and($tenantTab)->toContain('dtApi as tenantDtApi')
        ->and($tenantTab)->toContain('impersonate as impersonateTenant')
        ->and($tenantTab)->toContain("from '@/routes/tenants'")
        ->and($tenantTab)->toContain('primary_domain')
        ->and($tenantTab)->toContain('database_name')
        ->and($tenantTab)->toContain("import TableBuilderDataTable from '@core-panel/components/TableBuilder/DataTable.vue'")
        ->and($tenantTab)->toContain('<TableBuilderDataTable')
        ->and($tenantTab)->toContain('mode="local"')
        ->and($tenantTab)->toContain("\$t('page-tenants.impersonate')")
        ->and($tenantTab)->toContain("v-if=\"can('tenants.update') && row.super_admin?.id\"")
        ->and($tenantTab)->toContain('<AppIcon name="user-round-plus" />')
        ->and($tenantTab)->toContain('cp-datatable__action-button')
        ->and($tenantTab)->toContain('surface-class="cp-user-tenants-tab__surface"')
        ->and($coreAdminTheme)->toContain('.cp-datatable__action-button {')
        ->and($coreSidebar)->toContain('tenantSwitcher')
        ->and($coreSidebar)->toContain('tenantSwitcherOptions.length > 0')
        ->and($coreSidebar)->toContain("\$t('common.ui.search')")
        ->and($handleInertiaRequests)->toContain('CorePanelSharedProps')
        ->and($corePanelSharedProps)->toContain("'corePanel' => [")
        ->and($tenantForm)->toContain('index as tenantsIndex')
        ->and($tenantForm)->toContain('store as storeTenant')
        ->and($tenantForm)->toContain('update as updateTenant')
        ->and($tenantForm)->toContain("from '@/routes/tenants'")
        ->and($tenantForm)->toContain('super_admin_first_name')
        ->and($tenantForm)->toContain('database_name')
        ->and($tenantForm)->toContain('page-tenants.tenant_id_hint')
        ->and($tenantForm)->toContain('page-tenants.database_name_hint')
        ->and($tenantForm)->toContain("import TranslatedPassword from '@core-panel/components/TranslatedPassword.vue'")
        ->and($tenantForm)->toContain('<TranslatedPassword')
        ->and($tenantForm)->toContain(':min-length="8"')
        ->and($tenantForm)->toContain(':match-password="form.super_admin_password"')
        ->and($tenantForm)->not->toContain('const showPasswordRequirements = computed(() => {')
        ->and($tenantGermanTranslations)->toContain("'super_admin_password_hint' =>")
        ->and($tenantGermanTranslations)->toContain("'impersonate' => 'Impersonalisieren'")
        ->and($tenantGermanTenancyTranslations)->toContain("'assigned_domains' =>")
        ->and($tenantEnglishTranslations)->toContain("'super_admin_password_hint' =>")
        ->and($tenantEnglishTranslations)->toContain("'impersonate' => 'Impersonate'")
        ->and($tenantEnglishTenancyTranslations)->toContain("'assigned_domains' =>")
        ->and($sessionCookieMiddleware)->toContain("\$cookieName = \$defaultCookie.'_'.\$suffix;")
        ->and($sessionCookieMiddleware)->toContain("config()->set('session.cookie_base', \$defaultCookie);")
        ->and($sessionCookieMiddleware)->toContain("config()->set('session.cookie', \$cookieName);")
        ->and($sessionCookieMiddleware)->toContain("app('session')->setName(\$cookieName);")
        ->and($sessionCookieMiddleware)->toContain("app('session.store')->setName(\$cookieName);")
        ->and($sessionCookieMiddleware)->toContain("return 'central';")
        ->and($sessionCookieMiddleware)->toContain("preg_replace('/[^A-Za-z0-9]+/', '_', \$host)")
        ->and($centralRouteFile)->toContain("require base_path('routes/universal.php');")
        ->and($centralRouteFile)->toContain('$hostTenantRoutesPath = base_path(\'routes/web/tenants.php\');')
        ->and($centralRouteFile)->toContain('$packageTenantRoutesPath = base_path(\'vendor/mapo-89/core-panel-tenancy/routes/web/tenants.php\');')
        ->and($centralRouteFile)->toContain('$loadTenantCentralRoutes = static function () use ($hostTenantRoutesPath, $packageTenantRoutesPath): void {')
        ->and($centralRouteFile)->toContain('if (is_file($hostTenantRoutesPath)) {')
        ->and($centralRouteFile)->toContain('if (is_file($packageTenantRoutesPath)) {')
        ->and($tenantRouteFile)->toContain('TenantImpersonationController::class')
        ->and($tenantRouteFile)->toContain('LeaveTenantImpersonationController::class')
        ->and($tenantRouteFile)->toContain('RedirectImpersonatingTenantGuest::class')
        ->and($tenantRouteFile)->toContain("Route::get('/impersonate/{token}', TenantImpersonationController::class)->name('impersonate');")
        ->and($tenantRouteFile)->toContain("Route::get('/leave-impersonation', LeaveTenantImpersonationController::class)->name('leave-impersonation');")
        ->and($tenantRouteFile)->toContain('RedirectImpersonatingTenantGuest::class,')
        ->and($tenantRouteFile)->toContain('CentralTenantImpersonationController::class')
        ->and($tenantRouteFile)->toContain('Route::middleware($tenantWebMiddleware)->group(function () use ($corePanelRouteMiddleware, $loadTenantWebRouteFile, $webRoutes): void {')
        ->and($tenantRouteFile)->toContain("Route::name('tenant.')->group(function () use (\$corePanelRouteMiddleware, \$loadTenantWebRouteFile, \$webRoutes): void {")
        ->and($tenantRouteFile)->toContain('])->group(function () use ($loadTenantWebRouteFile, $webRoutes): void {')
        ->and($tenantRouteFile)->toContain("Route::post('/tenants/{tenant}/impersonate', CentralTenantImpersonationController::class)")
        ->and($tenantRouteFile)->not->toContain('$hostTenantRoutesPath = base_path(\'routes/web/tenants.php\');')
        ->and($tenantRouteFile)->not->toContain('$packageTenantRoutesPath =')
        ->and($tenantRouteFile)->toContain('InitializeTenancyByDomain::class')
        ->and($tenantRouteFile)->toContain('PreventAccessFromCentralDomains::class')
        ->and($tenantRouteFile)->toContain("Route::name('tenant.')->group(function () use")
        ->and($tenantRouteFile)->toContain("foreach (\$webRoutes['public'] as \$publicRouteFile)")
        ->and($universalRouteFile)->not->toContain("\$loadUniversalWebRouteFile('auth.php');")
        ->and($universalRouteFile)->toContain("\$loadUniversalWebRouteFile('platform.php');")
        ->and($tenantRouteFile)->toContain("\$packageWebRoutesRoot = \$corePanelPackageRoot.'/routes/web';")
        ->and($tenantRouteFile)->toContain('Unable to locate CorePanel tenant web route fragment')
        ->and($tenantSettingsRouteFile)->toContain('use CorePanelTenancy\Http\Controllers\SettingsController;')
        ->and($tenantSettingsRouteFile)->toContain("Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');")
        ->and($tenantSettingsRouteFile)->toContain("Route::put('/settings/styles', [SettingsController::class, 'updateStyles'])->name('settings.styles');")
        ->and($tenantSettingsRouteFile)->toContain("Route::put('/settings/{group}', [SettingsController::class, 'update'])->name('settings.update');")
        ->and($tenantCentralRouteFile)->toContain("Route::get('/tenants/dt', 'dtApi')->name('tenants.dtApi');")
        ->and($tenantCentralRouteFile)->toContain("Route::get('/tenants/{tenant}/edit', 'edit')->name('tenants.edit');")
        ->and($tenantCentralRouteFile)->toContain("Route::post('/tenants/{tenant}/impersonate', CentralTenantImpersonationController::class)")
        ->and($tenantsMigration)->toContain("\$table->string('id')->primary()")
        ->and($tenantsMigration)->toContain('$table->timestampsTz();')
        ->and($tenantsMigration)->toContain("\$table->json('data')->nullable()")
        ->and($tenantsMigration)->not->toContain("\$table->string('name');")
        ->and($tenantsMigration)->not->toContain("\$table->string('tenancy_db_name')->nullable();")
        ->and($domainsMigration)->toContain("\$table->string('domain', 255)->unique()")
        ->and($domainsMigration)->toContain("\$table->string('tenant_id');")
        ->and($impersonationTokensMigration)->toContain("Schema::create('tenant_user_impersonation_tokens'")
        ->and($impersonationTokensMigration)->toContain("\$table->string('token', 128)->primary();")
        ->and($impersonationTokensMigration)->toContain("\$table->foreign('tenant_id')")
        ->and($tenantUsersMigration)->toContain("\$table->uuid('id')->primary();")
        ->and($tenantUsersMigration)->toContain("\$table->string('first_name');")
        ->and($tenantUsersMigration)->toContain("\$table->string('last_name');")
        ->and($tenantUsersMigration)->toContain("\$table->string('locale', 12)->nullable();")
        ->and($tenantUsersMigration)->toContain("\$table->string('user_id')->nullable()->index();")
        ->and($tenantUsersMigration)->toContain("\$table->boolean('requires_password_setup')->default(false);")
        ->and($tenantUsersMigration)->toContain("\$table->timestampTz('invited_at')->nullable();")
        ->and($tenantUsersMigration)->toContain("\$table->timestampTz('invitation_accepted_at')->nullable();")
        ->and($tenantUsersMigration)->toContain('$table->softDeletesTz();')
        ->and($tenantUserGroupsMigration)->toContain("\$table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();")
        ->and($tenantPermissionMigration)->toContain("\$table->string('core_panel_group')->nullable();")
        ->and($tenantPermissionMigration)->toContain("\$table->string(\$columnNames['model_morph_key']);")
        ->and($tenantOauthAuthCodesMigration)->toContain("\$table->uuid('user_id')->index();")
        ->and($tenantOauthAccessTokensMigration)->toContain("\$table->uuid('user_id')->nullable()->index();")
        ->and($tenantOauthAccessTokensMigration)->toContain("\$table->timestampTz('last_used_at')->nullable();")
        ->and($tenantOauthAccessTokensLastUsedMigration)->toContain("Schema::table('oauth_access_tokens'")
        ->and($tenantOauthAccessTokensLastUsedMigration)->toContain("\$table->timestampTz('last_used_at')->nullable()->after('updated_at');")
        ->and($tenantOauthClientsMigration)->toContain("\$table->nullableUuidMorphs('owner');")
        ->and($tenantOauthDeviceCodesMigration)->toContain("\$table->uuid('user_id')->nullable()->index();")
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2019_12_14_000001_create_personal_access_tokens_table.php'))->toBeFalse()
        ->and($tenantSettingsMigration)->toContain("Schema::create('settings'")
        ->and(tenancyMigrationStubPath('2026_01_01_000021_create_authentication_logs_table.php', 'tenant'))->toContain('/database/tenant-migrations/')
        ->and($tenantMediaMigration)->toContain("\$table->string('model_id');")
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2026_01_01_000004_add_core_panel_fields_to_users_table.php'))->toBeFalse()
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2026_01_01_000016_add_core_panel_metadata_to_roles_table.php'))->toBeFalse()
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2026_01_01_000020_add_requires_password_setup_to_users_table.php'))->toBeFalse()
        ->and(tenancyMigrationStubPath('2026_01_01_000023_add_invitation_tracking_columns_to_users_table.php', 'tenant'))->toContain('/core-panel/database/migrations/')
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2026_01_01_000021_change_activity_log_morph_ids_to_strings.php'))->toBeFalse()
        ->and(file_exists(__DIR__.'/../../stubs/database/migrations/tenant/2026_01_01_000022_change_media_model_morph_ids_to_strings.php'))->toBeFalse()
        ->and($tenantAwareUrlGenerator)->toContain('class TenantAwareUrlGenerator extends DefaultUrlGenerator')
        ->and($tenantAwareUrlGenerator)->toContain('$url = asset($this->getPathRelativeToRoot());')
        ->and($tenantSettingsController)->toContain("'apiTokenManager' => \$this->apiTokenManagerPayload(\$request)")
        ->and($tenantSettingsController)->toContain("'key' => 'api'")
        ->and($tenantSettingsController)->toContain("__('page-settings.tab_api')")
        ->and($tenantSettingsController)->toContain("'abilities' => ApiTokenAbilityOptions::options()")
        ->and($tenantSettingsController)->toContain("'canCreate' => true")
        ->and($tenantSettingsController)->toContain("'canDelete' => true")
        ->and($tenantSettingsController)->toContain("->route(app(SettingsIndexRoute::class)->name(\$request), ['tab' => \$tab])")
        ->and($tenantSettingsController)->toContain("->route(\$this->tenantAwareRouteName('core-panel.settings.index'), ['tab' => 'appearance'])")
        ->and($tenantSettingsController)->toContain("return 'tenant.'.\$routeName;")
        ->and($tenantSettingsController)->toContain("if (\$group === 'general' && \$key === 'app_subtitle' && \$value === null) {")
        ->and($tenantSettingsController)->toContain("\$value = '';")
        ->and($tenantDatabaseSeeder)->toContain('TenantRolePermissionSeeder::class')
        ->and($tenantDatabaseSeeder)->toContain('CorePanelSettingsSeeder::class')
        ->and($tenantRolePermissionSeeder)->toContain('CorePanelPermissionSeeder::class')
        ->and($tenantRolePermissionSeeder)->toContain("unset(\$tenantAccess['resources']['tenants']);")
        ->and($upsertTenantSuperAdminAction)->toContain("if (in_array('mobile', \$userColumns, true))")
        ->and($upsertTenantSuperAdminAction)->toContain("\$attributes['requires_password_setup'] = false;");
});

it('keeps the collapsed sidebar expanded while the tenant switcher menu is open', function (): void {
    $coreSidebar = file_get_contents(__DIR__.'/../../../core-panel/resources/js/layouts/components/AppSidebar.vue');

    expect($coreSidebar)->not->toBeFalse()
        ->and($coreSidebar)->toContain('!tenantSwitcherMenuOpen.value')
        ->and($coreSidebar)->toContain('isCollapsed && !tenantSwitcherMenuOpen')
        ->and($coreSidebar)->toContain('@hide="tenantSwitcherMenuOpen = false"')
        ->and($coreSidebar)->toContain('@show="handleTenantSwitcherMenuShow"');
});

it('keeps package-internal tenancy Vue imports independent from host aliases', function (): void {
    $root = __DIR__.'/../../resources/js';
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'vue') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        expect($contents)->not->toMatch("/from ['\"]@\\/(?:components|pages)\\//");
        expect($contents)->not->toMatch("/from ['\"](?:\\.\\.?\\/).*\\.vue['\"]/");
    }
});

it('shows a loading indicator while creating a full tenancy backup', function (): void {
    $databaseBackups = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Administration/components/DatabaseBackupsTab.vue');

    expect($databaseBackups)->toContain('v-model:visible="createBackupDialogVisible"')
        ->and($databaseBackups)->toContain('v-if="createBackupProcessing"')
        ->and($databaseBackups)->toContain('name="refresh-cw"')
        ->and($databaseBackups)->toContain('class="cp-icon animate-spin"')
        ->and($databaseBackups)->toContain('@click="submitCreateBackup(selectedCreateScope)"');
});

it('allows backup set archives in the tenancy backup import dialog', function (): void {
    $databaseBackups = file_get_contents(__DIR__.'/../../resources/js/pages/Admin/Administration/components/DatabaseBackupsTab.vue');

    expect($databaseBackups)->toContain('accept=".dump,.dump.enc,.zip,.zip.enc"');
});

it('includes SQL exports for every database in tenancy backup sets', function (): void {
    $backupService = file_get_contents(__DIR__.'/../../src/Support/Administration/DatabaseBackups/TenancyDatabaseBackupService.php');

    expect($backupService)->toContain("'sql_file' => 'central.sql'")
        ->and($backupService)->toContain("str_replace('.dump', '.sql', \$relativePath)")
        ->and($backupService)->toContain("\$entries = ['manifest.json', 'central.dump', 'central.sql'];")
        ->and($backupService)->toContain("\$entries[] = \$tenantEntry['sql_file'];")
        ->and($backupService)->toContain("if (! \$zip->addFile(\$workspace.'/'.\$entry, \$entry))")
        ->and($backupService)->toContain("'pg_restore'")
        ->and($backupService)->toContain("'sqlite3'");
});

it('adds tenancy page resolution only when the tenancy addon is installed', function (): void {
    $basePath = makeTenancyUpdateBasePath('inertia-page-resolution');
    $appPath = $basePath.'/resources/js/app.ts';
    $corePanelStub = __DIR__.'/../../../core-panel/stubs/resources/js/app.ts';

    mkdir(dirname($appPath), 0777, true);
    copy($corePanelStub, $appPath);

    app(InertiaPageResolverTenancyMerger::class)->merge($basePath);

    $contents = (string) file_get_contents($appPath);

    expect($contents)->toContain('const tenancyPageModules = import.meta.glob<{ default: DefineComponent }>(')
        ->and($contents)->toContain('../../vendor/mapo-89/core-panel-tenancy/resources/js/pages/**/*.vue')
        ->and($contents)->toContain('return tenancyPage')
        ->and(strpos($contents, 'return hostPage.default'))->toBeLessThan(
            strpos($contents, 'return tenancyPage'),
        )->and(strpos($contents, 'return tenancyPage'))->toBeLessThan(
            strpos($contents, 'return vendorPage'),
        );
});

it('adds the tenancy import alias only when the tenancy addon is installed', function (): void {
    $basePath = makeTenancyUpdateBasePath('vite-config');
    $viteConfigPath = $basePath.'/vite.config.ts';
    $corePanelStub = __DIR__.'/../../../core-panel/stubs/vite.config.ts';

    mkdir($basePath, 0777, true);
    copy($corePanelStub, $viteConfigPath);

    app(ViteConfigTenancyMerger::class)->merge($basePath);

    $contents = (string) file_get_contents($viteConfigPath);

    expect($contents)->toContain('const tenancyPackageJsPath = path.resolve(')
        ->and($contents)->toContain('vendor/mapo-89/core-panel-tenancy/resources/js')
        ->and($contents)->toContain(<<<'TS'
    path.resolve(
        import.meta.dirname,
        'vendor/mapo-89/core-panel-tenancy/resources/lang',
    ),
TS)
        ->and($contents)->not->toContain('__dirname')
        ->and($contents)->toContain('function resolveCorePanelTenancyImport(importee: string): string | null {')
        ->and($contents)->toContain("importee.startsWith('@core-panel-tenancy/')")
        ->and($contents)->toContain('resolveCorePanelTenancyImport(importee) ??')
        ->and($contents)->toContain('resolveCorePanelImport(importee)');
});

it('adds missing tenancy translations to an already merged vite config', function (): void {
    $basePath = makeTenancyUpdateBasePath('vite-config-language-path');
    $viteConfigPath = $basePath.'/vite.config.ts';
    $corePanelStub = __DIR__.'/../../../core-panel/stubs/vite.config.ts';

    mkdir($basePath, 0777, true);
    copy($corePanelStub, $viteConfigPath);

    $merger = app(ViteConfigTenancyMerger::class);
    $merger->merge($basePath);
    $merger->merge($basePath);

    $contents = (string) file_get_contents($viteConfigPath);

    expect(substr_count($contents, 'vendor/mapo-89/core-panel-tenancy/resources/lang'))
        ->toBe(1);
});

it('removes an orphaned ESM dirname compatibility block after migrating path expressions', function (
    string $pathSource,
    string $urlSource,
): void {
    $basePath = makeTenancyUpdateBasePath('vite-config-dirname-compatibility');
    $viteConfigPath = $basePath.'/vite.config.ts';
    $contents = str_replace(
        "import path from 'node:path'",
        implode(PHP_EOL, [
            "import path, { dirname } from '{$pathSource}'",
            "import { fileURLToPath } from '{$urlSource}'",
            '',
            'const __dirname = dirname(fileURLToPath(import.meta.url))',
        ]),
        (string) file_get_contents(__DIR__.'/../../../core-panel/stubs/vite.config.ts'),
    );
    $contents = str_replace('import.meta.dirname', '__dirname', $contents);

    mkdir($basePath, 0777, true);
    file_put_contents($viteConfigPath, $contents);

    app(ViteConfigTenancyMerger::class)->merge($basePath);

    $mergedContents = (string) file_get_contents($viteConfigPath);

    expect($mergedContents)
        ->not->toContain('const __dirname = dirname(fileURLToPath(import.meta.url))')
        ->not->toContain('const import.meta.dirname =')
        ->not->toContain('fileURLToPath')
        ->not->toContain('{ dirname }')
        ->toContain("import path from '{$pathSource}'")
        ->toContain("path.resolve(import.meta.dirname, 'resources/js')")
        ->toContain('vendor/mapo-89/core-panel-tenancy/resources/js')
        ->toContain('vendor/mapo-89/core-panel-tenancy/resources/lang');
})->with([
    'node-prefixed specifiers' => ['node:path', 'node:url'],
    'bare specifiers' => ['path', 'url'],
]);

it('removes an orphaned two-step ESM dirname compatibility block after migrating path expressions', function (
    string $pathSource,
    string $urlSource,
): void {
    $basePath = makeTenancyUpdateBasePath('vite-config-two-step-dirname-compatibility');
    $viteConfigPath = $basePath.'/vite.config.ts';
    $compatibilityBlock = implode("\n", [
        "import path, { dirname } from '{$pathSource}'",
        "import { fileURLToPath } from '{$urlSource}'",
        '',
        'const __filename = fileURLToPath(import.meta.url)',
        'const __dirname = dirname(__filename)',
    ]);
    $contents = str_replace(
        "import path from 'node:path'",
        $compatibilityBlock,
        (string) file_get_contents(__DIR__.'/../../../core-panel/stubs/vite.config.ts'),
    );
    $contents = str_replace('import.meta.dirname', '__dirname', $contents);

    mkdir($basePath, 0777, true);
    file_put_contents($viteConfigPath, $contents);

    app(ViteConfigTenancyMerger::class)->merge($basePath);

    $mergedContents = (string) file_get_contents($viteConfigPath);

    expect($mergedContents)
        ->not->toContain('const __filename = fileURLToPath(import.meta.url)')
        ->not->toContain('const __dirname = dirname(__filename)')
        ->not->toContain('fileURLToPath')
        ->not->toContain('{ dirname }')
        ->toContain("import path from '{$pathSource}'")
        ->toContain("path.resolve(import.meta.dirname, 'resources/js')")
        ->toContain('vendor/mapo-89/core-panel-tenancy/resources/js')
        ->toContain('vendor/mapo-89/core-panel-tenancy/resources/lang');
})->with([
    'node-prefixed specifiers' => ['node:path', 'node:url'],
    'bare specifiers' => ['path', 'url'],
]);

it('preserves an ESM dirname compatibility block when dirname remains in use', function (): void {
    $basePath = makeTenancyUpdateBasePath('vite-config-dirname-compatibility-in-use');
    $viteConfigPath = $basePath.'/vite.config.ts';
    $contents = str_replace(
        "import path from 'node:path'",
        implode(PHP_EOL, [
            "import path, { dirname } from 'node:path'",
            "import { fileURLToPath } from 'node:url'",
            '',
            'const __dirname = dirname(fileURLToPath(import.meta.url))',
        ]),
        (string) file_get_contents(__DIR__.'/../../../core-panel/stubs/vite.config.ts'),
    );
    $contents = str_replace('import.meta.dirname', '__dirname', $contents);
    $contents .= PHP_EOL."export const compatibilityDirectory = __dirname\n";

    mkdir($basePath, 0777, true);
    file_put_contents($viteConfigPath, $contents);

    app(ViteConfigTenancyMerger::class)->merge($basePath);

    $mergedContents = (string) file_get_contents($viteConfigPath);

    expect($mergedContents)
        ->toContain('const __dirname = dirname(fileURLToPath(import.meta.url))')
        ->toContain("import path, { dirname } from 'node:path'")
        ->toContain("import { fileURLToPath } from 'node:url'")
        ->toContain('export const compatibilityDirectory = __dirname')
        ->toContain("path.resolve(import.meta.dirname, 'resources/js')");
});

it('configures Media Library to use the tenant-aware URL generator when the addon is loaded', function (): void {
    expect(config('media-library.url_generator'))->toBe(TenantAwareUrlGenerator::class);
});

it('binds the tenant-aware settings logo url generator when the addon is loaded', function (): void {
    expect(app(SettingsLogoUrlGenerator::class))
        ->toBeInstanceOf(TenantAwareSettingsLogoUrlGenerator::class);
});

it('registers tenancy impersonation helpers in the service container', function (): void {
    expect(app(CentralImpersonationContext::class))
        ->toBeInstanceOf(CentralImpersonationContext::class)
        ->and(app(TenantSwitcher::class))
        ->toBeInstanceOf(TenantSwitcher::class);
});

it('registers publish tags for the direct stancl addon resources', function (): void {
    $rootLangPublishes = ServiceProvider::pathsToPublish(
        CorePanelTenancyServiceProvider::class,
        'core-panel-tenancy-lang',
    );
    $vendorLangPublishes = ServiceProvider::pathsToPublish(
        CorePanelTenancyServiceProvider::class,
        'core-panel-tenancy-lang-vendor',
    );
    $vendorPublishDestinations = array_values($vendorLangPublishes);

    expect(ServiceProvider::pathsToPublish(
        CorePanelTenancyServiceProvider::class,
        'core-panel-tenancy-core',
    ))->not->toBeEmpty()
        ->and(ServiceProvider::pathsToPublish(
            CorePanelTenancyServiceProvider::class,
            'core-panel-tenancy-config',
        ))->not->toBeEmpty()
        ->and(ServiceProvider::pathsToPublish(
            CorePanelTenancyServiceProvider::class,
            'core-panel-tenancy-migrations',
        ))->not->toBeEmpty()
        ->and($rootLangPublishes)->not->toBeEmpty()
        ->and($vendorLangPublishes)->not->toBeEmpty()
        ->and(collect($vendorPublishDestinations)->contains(
            static fn (string $path): bool => str_ends_with($path, '/lang/vendor/core-panel-tenancy/en/page-tenants.php'),
        ))->toBeTrue()
        ->and(collect($vendorPublishDestinations)->contains(
            static fn (string $path): bool => str_ends_with($path, '/lang/vendor/core-panel-tenancy/de/page-tenants.php'),
        ))->toBeTrue();
});

it('injects a fully qualified tenant switcher into existing inertia middleware mergers', function (): void {
    $basePath = makeTenancyUpdateBasePath('handle-inertia-requests-fqcn');
    $middlewarePath = $basePath.'/app/Http/Middleware/HandleInertiaRequests.php';

    mkdir(dirname($middlewarePath), 0777, true);
    file_put_contents($middlewarePath, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware as InertiaMiddleware;

final class HandleInertiaRequests extends InertiaMiddleware
{
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => [
                'current' => app()->currentLocale(),
            ],
        ];
    }
}
PHP);

    app(HandleInertiaRequestsTenancyMerger::class)->merge($basePath);

    $contents = file_get_contents($middlewarePath);

    expect($contents)->toBeString()
        ->and($contents)->toContain("'tenant_switcher' => fn (): ?array => app(\CorePanelTenancy\Support\Tenancy\TenantSwitcher::class)->forRequest(\$request)")
        ->and($contents)->not->toContain('use CorePanelTenancy\\Support\\Tenancy\\TenantSwitcher;');
});

it('normalizes generated wayfinder route urls back to relative paths for central-domain routes', function (): void {
    $basePath = corePanelTestTemporaryPath('wayfinder');
    $routesPath = $basePath.'/resources/js/routes/profile';

    mkdir($routesPath, 0777, true);

    file_put_contents(
        $routesPath.'/index.ts',
        <<<'TS'
export const show = {
    definition: {
        url: 'https://core-panel-app.test/profile',
    },
};

// @route 'https://core-panel-app.test/profile'
TS,
    );

    config()->set('app.url', 'https://core-panel-app.test');
    config()->set('tenancy.central_domains', ['core-panel-app.test']);

    app(WayfinderRouteUrlNormalizer::class)->normalize($basePath);

    $contents = file_get_contents($routesPath.'/index.ts');

    expect($contents)->toContain("url: '/profile'")
        ->and($contents)->toContain("// @route '/profile'")
        ->and($contents)->not->toContain('//core-panel-app.test/profile')
        ->and($contents)->not->toContain('https://core-panel-app.test/profile')
        ->and($contents)->not->toContain('https:/profile');
});

it('composes generated wayfinder controller methods onto multi-route default exports', function (string $lineEnding): void {
    $basePath = corePanelTestTemporaryPath('wayfinder-actions');
    $actionsPath = $basePath.'/resources/js/actions/CorePanel/Http/Controllers/Auth';

    mkdir($actionsPath, 0777, true);

    $generatedAction = <<<'TS'
const SocialiteCallbackController = {
    '/auth/{provider}/callback': centralCallback,
    'tenant /auth/{provider}/callback': tenantCallback,
}

export const showConflict = {}
export const resolveConflict = {}

SocialiteCallbackController.showConflict = showConflict
SocialiteCallbackController.resolveConflict = resolveConflict

export default SocialiteCallbackController
TS;
    file_put_contents(
        $actionsPath.'/SocialiteCallbackController.ts',
        str_replace("\n", $lineEnding, $generatedAction),
    );

    app(WayfinderRouteUrlNormalizer::class)->normalize($basePath);

    $contents = file_get_contents($actionsPath.'/SocialiteCallbackController.ts');

    expect($contents)
        ->toContain('export default Object.assign(SocialiteCallbackController, {')
        ->toContain('    showConflict,')
        ->toContain('    resolveConflict,')
        ->not->toContain('SocialiteCallbackController.showConflict = showConflict')
        ->not->toContain('SocialiteCallbackController.resolveConflict = resolveConflict')
        ->and(preg_match('/(?<!\r)\n/', $contents))->toBe($lineEnding === "\r\n" ? 0 : 1);
})->with([
    'LF' => ["\n"],
    'CRLF' => ["\r\n"],
]);

it('normalizes url-like central domain inputs to bare hosts during tenancy installation', function (): void {
    $command = app(InstallTenancyCommand::class);
    $method = new ReflectionMethod($command, 'normalizeDomains');
    $method->setAccessible(true);

    /** @var list<string> $domains */
    $domains = $method->invoke($command, [
        'https://core-panel-app.test',
        'https://admin.core-panel-app.test/dashboard',
        'admin.core-panel-app.test:8443',
        'core-panel-app.test',
    ]);

    expect($domains)->toBe([
        'core-panel-app.test',
        'admin.core-panel-app.test',
    ]);
});

it('registers tenancy update command', function (): void {
    $commands = Artisan::all();

    expect($commands)->toHaveKeys([
        'core-panel:tenancy:install',
        'core-panel:tenancy:update',
    ])
        ->and($commands['core-panel:tenancy:update'])->toBeInstanceOf(UpdateTenancyCommand::class);
});

it('runs tenancy update command in dry-run', function (): void {
    $this->artisan('core-panel:tenancy:update', [
        '--dry-run' => true,
        '--force' => true,
    ])->assertExitCode(0);
});

it('only reports the CorePanel administration page migration alongside tenancy update tags', function (): void {
    Artisan::call('core-panel:tenancy:update', [
        '--dry-run' => true,
        '--force' => true,
        '--base-path' => makeTenancyUpdateBasePath('dry-run'),
    ]);

    $output = Artisan::output();

    expect($output)->toContain('core-panel-tenancy-core')
        ->and($output)->toContain('core-panel-components')
        ->and($output)->not->toContain('core-panel-theme')
        ->and($output)->not->toContain('core-panel-lang')
        ->and($output)->not->toContain('core-panel-views');
});

it('removes an unchanged CorePanel administration page so the tenancy vendor page resolves', function (): void {
    $basePath = makeTenancyUpdateBasePath('vendor-first-administration-page');
    $target = $basePath.'/resources/js/pages/Admin/Administration/Index.vue';
    $source = __DIR__.'/../../../core-panel/resources/js/pages/Admin/Administration/Index.vue';
    $contents = (string) file_get_contents($source);
    $manifestPath = $basePath.'/storage/app/core-panel/published.json';

    mkdir(dirname($target), 0777, true);
    mkdir(dirname($manifestPath), 0777, true);
    file_put_contents($target, $contents);
    file_put_contents($manifestPath, json_encode([
        'files' => [
            $target => [
                'tag' => 'core-panel-components',
                'source' => $source,
                'source_hash' => md5($contents),
                'destination_hash' => md5($contents),
                'published_at' => now()->subDay()->toAtomString(),
            ],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

    $change = app(TenancyAdministrationPageMigrator::class)->migrate($basePath);
    $manifest = readTenancyPublishManifest($basePath);

    expect($change['status'])->toBe('delete')
        ->and(file_exists($target))->toBeFalse()
        ->and($manifest['files'][$target] ?? null)->toBeNull();
});

it('keeps a customized host administration page as an explicit tenancy override', function (): void {
    $basePath = makeTenancyUpdateBasePath('vendor-first-administration-override');
    $target = $basePath.'/resources/js/pages/Admin/Administration/Index.vue';
    $source = __DIR__.'/../../../core-panel/resources/js/pages/Admin/Administration/Index.vue';
    $sourceContents = (string) file_get_contents($source);
    $hostContents = $sourceContents."\n<!-- host customization -->\n";
    $manifestPath = $basePath.'/storage/app/core-panel/published.json';

    mkdir(dirname($target), 0777, true);
    mkdir(dirname($manifestPath), 0777, true);
    file_put_contents($target, $hostContents);
    file_put_contents($manifestPath, json_encode([
        'files' => [
            $target => [
                'tag' => 'core-panel-components',
                'source' => $source,
                'source_hash' => md5($sourceContents),
                'destination_hash' => md5($sourceContents),
                'published_at' => now()->subDay()->toAtomString(),
            ],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

    $change = app(TenancyAdministrationPageMigrator::class)->migrate($basePath);

    expect($change['status'])->toBe('kept')
        ->and(file_get_contents($target))->toBe($hostContents);
});

it('does not create published snapshots during tenancy update dry-runs for legacy manifest entries', function (): void {
    $basePath = makeTenancyUpdateBasePath('dry-run-legacy-snapshot');
    $relativePath = 'resources/js/pages/Admin/Users/Index.vue';
    $target = $basePath.'/'.$relativePath;
    $source = __DIR__.'/../../resources/js/pages/Admin/Users/Index.vue';
    $contents = (string) file_get_contents($source);
    $hash = md5($contents);
    $manifestPath = $basePath.'/storage/app/core-panel/published.json';

    mkdir(dirname($target), 0777, true);
    mkdir(dirname($manifestPath), 0777, true);

    file_put_contents($target, $contents);
    file_put_contents($manifestPath, json_encode([
        'files' => [
            $target => [
                'tag' => 'core-panel-tenancy-ui',
                'source' => $source,
                'source_hash' => $hash,
                'destination_hash' => $hash,
                'published_at' => now()->subDay()->toAtomString(),
            ],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

    $beforeManifest = (string) file_get_contents($manifestPath);

    $this->artisan('core-panel:tenancy:update', [
        '--dry-run' => true,
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    expect((string) file_get_contents($manifestPath))->toBe($beforeManifest)
        ->and(file_exists($basePath.'/storage/app/core-panel/published'))->toBeFalse();
});

it('leaves legacy tenancy UI publishes as host overrides during force updates', function (): void {
    $basePath = makeTenancyUpdateBasePath('legacy-adopt');
    $target = $basePath.'/resources/js/pages/Admin/Users/Index.vue';

    mkdir(dirname($target), 0777, true);
    file_put_contents($target, "<template>\n    <div>legacy tenancy users</div>\n</template>\n");

    $this->artisan('core-panel:tenancy:update', [
        '--force' => true,
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $backups = glob($basePath.'/.core-panel-backups/*/resources/js/pages/Admin/Users/Index.vue');

    expect(file_get_contents($target))->toContain('legacy tenancy users')
        ->and($backups)->not->toBeFalse()
        ->and($backups)->toBeEmpty();
});

it('leaves managed legacy tenancy UI overrides untouched during updates', function (): void {
    $basePath = makeTenancyUpdateBasePath('managed-published-merge');
    $sourcePath = __DIR__.'/../../resources/js/pages/Admin/Users/Index.vue';
    $originalSourceContents = (string) file_get_contents($sourcePath);

    try {
        app(CorePanelPublisher::class)->publishForProvider(
            CorePanelTenancyServiceProvider::class,
            ['core-panel-tenancy-ui'],
            false,
            false,
            $basePath,
        );

        $target = $basePath.'/resources/js/pages/Admin/Users/Index.vue';
        $targetContents = (string) file_get_contents($target);

        file_put_contents(
            $target,
            str_replace(
                "import UserTenantsTab from '@core-panel-tenancy/components/Users/UserTenantsTab.vue'\n",
                "import UserTenantsTab from '@core-panel-tenancy/components/Users/UserTenantsTab.vue'\nconst localHostCustomization = true\n",
                $targetContents,
            ),
        );

        file_put_contents(
            $sourcePath,
            str_replace(
                "const canManageTenants = computed(() => page.props.tenancy?.isCentral === true)\n",
                "const canManageTenants = computed(() => page.props.tenancy?.isCentral === true)\nconst upstreamPackageChange = true\n",
                $originalSourceContents,
            ),
        );

        $this->artisan('core-panel:tenancy:update', [
            '--base-path' => $basePath,
        ])->assertExitCode(0);

        $updatedTargetContents = (string) file_get_contents($target);
        $manifest = readTenancyPublishManifest($basePath);

        expect($updatedTargetContents)
            ->toContain('const localHostCustomization = true')
            ->and($updatedTargetContents)->not->toContain('const upstreamPackageChange = true')
            ->and($manifest['files'][$target]['snapshot'] ?? null)->toBeString();
    } finally {
        file_put_contents($sourcePath, $originalSourceContents);
    }
});

it('leaves host Vue overrides and CorePanel vendor-first assets unmanaged during tenancy updates', function (): void {
    $basePath = makeTenancyUpdateBasePath('core-types-sync');
    $tenantUsersTarget = $basePath.'/resources/js/pages/Admin/Users/Index.vue';
    $coreDataTableTarget = $basePath.'/resources/js/components/TableBuilder/DataTable.vue';
    $coreUseDataTableTarget = $basePath.'/resources/js/components/TableBuilder/useDataTable.ts';
    $coreTypesTarget = $basePath.'/resources/js/types/core-panel.ts';

    mkdir(dirname($tenantUsersTarget), 0777, true);
    mkdir(dirname($coreDataTableTarget), 0777, true);
    mkdir(dirname($coreTypesTarget), 0777, true);
    file_put_contents($tenantUsersTarget, "<template>\n    <div>legacy tenancy users</div>\n</template>\n");
    file_put_contents($coreDataTableTarget, "<script setup lang=\"ts\">\nconst legacyTable = true\n</script>\n");
    file_put_contents($coreUseDataTableTarget, "export function useDataTable(schema) {\n    return { rows: schema.rows }\n}\n");
    file_put_contents($coreTypesTarget, "export type UserRecord = {\n    id: string\n}\n");

    $this->artisan('core-panel:tenancy:update', [
        '--force' => true,
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $publishedManifest = json_decode(
        (string) file_get_contents($basePath.'/storage/app/core-panel/published.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $dataTableBackups = glob($basePath.'/.core-panel-backups/*/resources/js/components/TableBuilder/DataTable.vue');
    $useDataTableBackups = glob($basePath.'/.core-panel-backups/*/resources/js/components/TableBuilder/useDataTable.ts');
    $typeBackups = glob($basePath.'/.core-panel-backups/*/resources/js/types/core-panel.ts');

    expect(file_get_contents($tenantUsersTarget))->toContain('legacy tenancy users')
        ->and(file_get_contents($coreDataTableTarget))->toContain('const legacyTable = true')
        ->and(file_get_contents($coreUseDataTableTarget))->toContain('return { rows: schema.rows }')
        ->and(file_get_contents($coreTypesTarget))->toContain('id: string')
        ->and($publishedManifest['files'][$coreDataTableTarget] ?? null)->toBeNull()
        ->and($publishedManifest['files'][$coreUseDataTableTarget] ?? null)->toBeNull()
        ->and($publishedManifest['files'][$coreTypesTarget] ?? null)->toBeNull()
        ->and($dataTableBackups)->not->toBeFalse()
        ->and($dataTableBackups)->toBeEmpty()
        ->and($useDataTableBackups)->not->toBeFalse()
        ->and($useDataTableBackups)->toBeEmpty()
        ->and($typeBackups)->not->toBeFalse()
        ->and($typeBackups)->toBeEmpty();
});

it('does not report legacy tenancy UI overrides as conflicts without force', function (): void {
    $basePath = makeTenancyUpdateBasePath('legacy-conflict');
    $target = $basePath.'/resources/js/pages/Admin/Users/Index.vue';

    mkdir(dirname($target), 0777, true);
    file_put_contents($target, "<template>\n    <div>legacy tenancy users</div>\n</template>\n");

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    expect(file_get_contents($target))->toContain('legacy tenancy users')
        ->and(file_exists($basePath.'/storage/app/core-panel/published.json'))->toBeTrue();
});

it('requires breaking-change mode before removing package-owned tenancy migrations', function (): void {
    $basePath = makeTenancyUpdateBasePath('impersonation-migration-breaking-guard');
    $target = $basePath.'/database/migrations/tenancy/2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php';
    $source = tenancyMigrationStubPath('2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php', 'tenancy');

    mkdir(dirname($target), 0777, true);
    file_put_contents($target, (string) file_get_contents($source));

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(1);

    expect(file_get_contents($target))->toBe(file_get_contents($source));
});

it('backs up and removes package-owned tenancy migrations in breaking-change mode', function (): void {
    $basePath = makeTenancyUpdateBasePath('impersonation-migration-relocation');
    $target = $basePath.'/database/migrations/tenancy/2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php';
    $source = tenancyMigrationStubPath('2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php', 'tenancy');

    mkdir(dirname($target), 0777, true);
    file_put_contents($target, (string) file_get_contents($source));

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
        '--breaking-changes' => true,
    ])->assertExitCode(0);

    $backups = glob($basePath.'/.core-panel-backups/*/database/migrations/tenancy/'.basename($target));

    expect(file_exists($target))->toBeFalse()
        ->and($backups)->not->toBeFalse()
        ->and($backups)->toHaveCount(1)
        ->and(file_get_contents($backups[0]))->toBe(file_get_contents($source));
});

it('removes customized managed tenancy migrations from the published asset manifest', function (): void {
    $basePath = makeTenancyUpdateBasePath('managed-tenancy-migration-relocation');
    $relativePath = 'database/migrations/tenancy/2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php';
    $target = $basePath.'/'.$relativePath;
    $manifestPath = $basePath.'/storage/app/core-panel/published.json';
    $customized = "<?php\n// customized managed tenancy migration\n";

    mkdir(dirname($target), 0777, true);
    mkdir(dirname($manifestPath), 0777, true);
    file_put_contents($target, $customized);
    file_put_contents($manifestPath, json_encode(['files' => [
        $relativePath => [
            'tag' => 'core-panel-tenancy-migrations',
            'source' => 'legacy',
            'source_hash' => hash('sha256', 'legacy'),
            'destination_hash' => hash('sha256', $customized),
            'published_at' => now()->toIso8601String(),
        ],
    ]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
        '--breaking-changes' => true,
    ])->assertExitCode(0);

    $manifest = readTenancyPublishManifest($basePath);
    $backups = glob($basePath.'/.core-panel-backups/*/'.$relativePath);

    expect(file_exists($target))->toBeFalse()
        ->and($manifest['files'])->not->toHaveKey($relativePath)
        ->and($backups)->not->toBeFalse()
        ->and($backups)->toHaveCount(1)
        ->and(file_get_contents($backups[0]))->toBe($customized);
});

it('refuses to relocate a published tenancy migration modified after publication', function (): void {
    $basePath = makeTenancyUpdateBasePath('modified-managed-tenancy-migration-conflict');
    $relativePath = 'database/migrations/tenancy/2026_01_01_000024_create_tenant_user_impersonation_tokens_table.php';
    $target = $basePath.'/'.$relativePath;
    $publishedContents = (string) file_get_contents(tenancyMigrationStubPath(basename($target), 'tenancy'));
    $customizedContents = $publishedContents."\n// host schema customization\n";
    $manifestPath = $basePath.'/storage/app/core-panel/published.json';

    mkdir(dirname($target), 0777, true);
    mkdir(dirname($manifestPath), 0777, true);
    file_put_contents($target, $customizedContents);
    file_put_contents($manifestPath, json_encode(['files' => [
        $relativePath => [
            'tag' => 'core-panel-tenancy-migrations',
            'source' => 'legacy',
            'source_hash' => md5($publishedContents),
            'destination_hash' => md5($publishedContents),
            'published_at' => now()->toIso8601String(),
        ],
    ]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
        '--breaking-changes' => true,
    ])->assertExitCode(1);

    $manifest = readTenancyPublishManifest($basePath);

    expect(file_get_contents($target))->toBe($customizedContents)
        ->and($manifest['files'])->toHaveKey($relativePath)
        ->and(glob($basePath.'/.core-panel-backups/*/'.$relativePath))->toBe([]);
});

it('does not recreate removed tenancy translation overrides during updates', function (): void {
    $basePath = makeTenancyUpdateBasePath('removed-tenancy-translation-override');
    $target = $basePath.'/lang/vendor/core-panel-tenancy/de/page-tenants.php';

    app(CorePanelPublisher::class)->publishForProvider(
        CorePanelTenancyServiceProvider::class,
        ['core-panel-tenancy-lang-vendor'],
        false,
        false,
        $basePath,
    );

    unlink($target);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $manifest = readTenancyPublishManifest($basePath);

    expect(file_exists($target))->toBeFalse()
        ->and($manifest['files'][$target] ?? null)->toBeArray();
});

it('refreshes tenancy publish tags through the addon provider for in-place updates', function (): void {
    $command = file_get_contents(__DIR__.'/../../src/Console/UpdateTenancyCommand.php');

    expect($command)->toContain('CorePanelTenancyServiceProvider::class')
        ->and($command)->toContain('adoptUnmanagedExisting: true')
        ->and($command)->not->toContain("'core-panel-tenancy-ui'")
        ->and($command)->toContain('ManagedMigrationScaffoldMigrator::coreTenantScaffolds()')
        ->and($command)->toContain('ManagedMigrationScaffoldMigrator::tenancyHostScaffolds()')
        ->and($command)->toContain("option('breaking-changes')")
        ->and($command)->not->toContain('publishProviderTag(CorePanelTenancyServiceProvider::class, $tag, $force);')
        ->and($command)->toContain('if ($basePath === null) {')
        ->and($command)->toContain('ensureTenancyProviderRegistered($basePath);')
        ->and($command)->toContain('handleInertiaRequestsTenancyMerger->merge($basePath);')
        ->and($command)->toContain('inertiaPageResolverTenancyMerger->merge($basePath);')
        ->and($command)->toContain('administrationPageMigrator->migrate($basePath, $dryRun);')
        ->and($command)->toContain('viteConfigTenancyMerger->merge($basePath);')
        ->and($command)->toContain('App\\\\Providers\\\\TenancyServiceProvider::class')
        ->and($command)->toContain('use App\\\\Providers\\\\TenancyServiceProvider;')
        ->and($command)->toContain('TenancyServiceProvider::class');
});

it('normalizes bootstrap providers to the imported tenancy provider style during updates', function (): void {
    $basePath = makeTenancyUpdateBasePath('normalize-tenancy-provider-import');

    mkdir($basePath.'/bootstrap', 0777, true);
    file_put_contents($basePath.'/bootstrap/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\TenancyServiceProvider::class,
    FortifyServiceProvider::class,
];
PHP);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect($providers)->toContain('use App\\Providers\\TenancyServiceProvider;')
        ->and($providers)->toContain('TenancyServiceProvider::class,')
        ->and($providers)->not->toContain('    App\\Providers\\TenancyServiceProvider::class,');
});

it('normalizes bootstrap providers with CRLF line endings before shortening the tenancy provider class', function (): void {
    $basePath = makeTenancyUpdateBasePath('normalize-tenancy-provider-import-crlf');

    mkdir($basePath.'/bootstrap', 0777, true);

    file_put_contents($basePath.'/bootstrap/providers.php', implode("\r\n", [
        '<?php',
        '',
        '/* host specific header */',
        '',
        'return [',
        '    App\Providers\AppServiceProvider::class,',
        '    App\Providers\TenancyServiceProvider::class,',
        '];',
        '',
    ]));

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect($providers)->toContain("use App\\Providers\\TenancyServiceProvider;\r\n")
        ->and($providers)->toContain('TenancyServiceProvider::class,')
        ->and($providers)->not->toContain('    App\\Providers\\TenancyServiceProvider::class,')
        ->and($providers)->toContain("\r\nreturn [");
});

it('does not prepend a duplicate tenancy provider import when one already exists with an inline comment', function (): void {
    $basePath = makeTenancyUpdateBasePath('preserve-commented-tenancy-provider-import');

    mkdir($basePath.'/bootstrap', 0777, true);
    file_put_contents($basePath.'/bootstrap/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\TenancyServiceProvider; // host note

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
];
PHP);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect(substr_count($providers, 'use App\\Providers\\TenancyServiceProvider;'))->toBe(1)
        ->and($providers)->toContain('use App\\Providers\\TenancyServiceProvider; // host note')
        ->and($providers)->toContain('TenancyServiceProvider::class,');
});

it('registers the tenancy provider when the short class reference only appears in a comment', function (): void {
    $basePath = makeTenancyUpdateBasePath('register-comment-only-tenancy-provider-reference');

    mkdir($basePath.'/bootstrap', 0777, true);
    file_put_contents($basePath.'/bootstrap/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;

// TenancyServiceProvider::class is documented here for host notes.
return [
    AppServiceProvider::class,
];
PHP);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect(substr_count($providers, 'TenancyServiceProvider::class'))->toBe(2)
        ->and($providers)->toContain('// TenancyServiceProvider::class is documented here for host notes.')
        ->and($providers)->toContain('use App\\Providers\\TenancyServiceProvider;')
        ->and($providers)->toContain("    TenancyServiceProvider::class,\n];");
});

it('does not append a duplicate tenancy provider when it is already registered inline', function (): void {
    $basePath = makeTenancyUpdateBasePath('preserve-inline-tenancy-provider-registration');

    mkdir($basePath.'/bootstrap', 0777, true);
    file_put_contents($basePath.'/bootstrap/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

return [App\Providers\TenancyServiceProvider::class];
PHP);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect(substr_count($providers, 'TenancyServiceProvider::class'))->toBe(1)
        ->and($providers)->toContain('use App\\Providers\\TenancyServiceProvider;')
        ->and($providers)->toContain('return [TenancyServiceProvider::class];')
        ->and($providers)->not->toContain("TenancyServiceProvider::class,\n    TenancyServiceProvider::class,");
});

it('does not append a duplicate tenancy provider when it is already registered inline with a root-qualified class', function (): void {
    $basePath = makeTenancyUpdateBasePath('preserve-inline-root-qualified-tenancy-provider-registration');

    mkdir($basePath.'/bootstrap', 0777, true);
    file_put_contents($basePath.'/bootstrap/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

return [\App\Providers\TenancyServiceProvider::class];
PHP);

    $this->artisan('core-panel:tenancy:update', [
        '--base-path' => $basePath,
    ])->assertExitCode(0);

    $providers = file_get_contents($basePath.'/bootstrap/providers.php');

    expect(substr_count($providers, 'TenancyServiceProvider::class'))->toBe(1)
        ->and($providers)->toContain('use App\\Providers\\TenancyServiceProvider;')
        ->and($providers)->toContain('return [TenancyServiceProvider::class];')
        ->and($providers)->not->toContain('\App\\Providers\\TenancyServiceProvider::class')
        ->and($providers)->not->toContain("TenancyServiceProvider::class,\n    TenancyServiceProvider::class,");
});

it('runs tenant migrations after host migrations and propagates tenant command failures', function (): void {
    $command = new class extends Command
    {
        public array $calls = [];

        public function call($command, array $arguments = []): int
        {
            $this->calls[] = [$command, $arguments];

            return $command === 'tenants:migrate' ? self::FAILURE : self::SUCCESS;
        }
    };

    $runner = app(TenancyUpdateMigrationRunner::class);

    expect($runner->run($command))->toBe(Command::FAILURE)
        ->and(array_column($command->calls, 0))->toBe(['migrate', 'tenants:migrate'])
        ->and($command->calls[1][1])->toBe(['--force' => true, '--no-interaction' => true]);
});

it('does not run tenant migrations when host migrations fail', function (): void {
    $command = new class extends Command
    {
        public array $calls = [];

        public function call($command, array $arguments = []): int
        {
            $this->calls[] = $command;

            return self::FAILURE;
        }
    };

    expect(fn () => app(TenancyUpdateMigrationRunner::class)->run($command))
        ->toThrow(RuntimeException::class, 'Host database migrations could not be executed.');

    expect($command->calls)->toBe(['migrate']);
});
