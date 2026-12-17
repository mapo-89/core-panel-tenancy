<?php

declare(strict_types=1);

use CorePanel\Domain\User\Policies\UserPolicy;
use CorePanel\Tests\FakeUser;
use CorePanelTenancy\Domain\Tenancy\Policies\TenantPolicy;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupSettings;
use CorePanelTenancy\Support\TenantModelResolver;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\Tenancy;

final class ManagementDirectoryTestTenant extends Tenant
{
    use HasDomains;

    public function getIncrementing(): bool
    {
        return false;
    }
}

function configureTenantManagementFixtures(Closure $migrateScaffoldDatabase): void
{
    config([
        'core-panel.user_model' => FakeUser::class,
        'tenancy.bootstrappers' => [],
        'tenancy.database.central_connection' => 'sqlite',
        'tenancy.tenant_model' => ManagementDirectoryTestTenant::class,
        'tenancy.domain_model' => Domain::class,
    ]);
    $migrateScaffoldDatabase();
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php')->up();
    (require __DIR__.'/../../database/migrations/2026_01_01_000020_create_domains_table.php')->up();
    Gate::policy(app(TenantModelResolver::class)->tenantModelClass(), TenantPolicy::class);
    Gate::policy(FakeUser::class, UserPolicy::class);
    app(PermissionRegistrar::class)->registerPermissions(Gate::getFacadeRoot());
    Route::middleware(['web', 'auth', 'check.permission'])->prefix('review')->group(function (): void {
        require __DIR__.'/../../routes/web/tenants.php';
    });
    Route::getRoutes()->refreshNameLookups();
}

it('opens central tenant management without granting access to the user directory', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    configureTenantManagementFixtures($this->migrateScaffoldDatabase(...));

    $tenantView = Permission::findOrCreate('tenants.view', 'web');
    $userView = Permission::findOrCreate('users.view', 'web');
    $actor = FakeUser::query()->create([
        'email' => 'tenant-directory@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Tenant',
        'last_name' => 'Reader',
        'password' => 'secret',
    ]);
    $actor->givePermissionTo($tenantView);

    $this->actingAs($actor)->get(route('tenants.index'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('component', 'Admin/Tenants/Index')
        ->assertJsonPath('props.tenantRecords', [])
        ->assertJsonPath('props.tenancy.managementUrl', route('tenants.index', absolute: false))
        ->assertJsonPath('props.adminNavigation.administrationPermissions', null)
        ->assertJsonPath('props.adminNavigation.userMenuLinks', [[
            'href' => route('tenants.index', absolute: false),
            'iconName' => 'building',
            'labelKey' => 'page-tenants.page_title',
        ]]);
    $this->getJson(route('tenants.dtApi'))->assertOk()->assertJsonPath('tenants', []);
    $this->get(route('core-panel.users.index'))->assertForbidden();

    ManagementDirectoryTestTenant::withoutEvents(function (): void {
        ManagementDirectoryTestTenant::create(['id' => 'allowed-tenant']);
        ManagementDirectoryTestTenant::create(['id' => 'restricted-tenant']);
    });
    Gate::before(static function ($user, string $ability, array $arguments): ?bool {
        $tenant = $arguments[0] ?? null;

        return $ability === 'view' && $tenant instanceof ManagementDirectoryTestTenant && $tenant->getKey() === 'restricted-tenant'
            ? false
            : null;
    });
    $this->get(route('tenants.index'), ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(1, 'props.tenantRecords')->assertJsonPath('props.tenantRecords.0.id', 'allowed-tenant');
    $this->getJson(route('tenants.dtApi'))->assertOk()
        ->assertJsonCount(1, 'tenants')->assertJsonPath('tenants.0.id', 'allowed-tenant');

    $actor->givePermissionTo($userView);
    $this->get(route('tenants.index'))->assertRedirectToRoute('core-panel.users.index', ['tab' => 'tenants']);
    $actor->revokePermissionTo($tenantView);
    $this->get(route('tenants.index'))->assertForbidden();
    $this->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.tenancy.managementUrl', null)
        ->assertJsonPath('props.adminNavigation.userMenuLinks', []);
});

it('opens the group workspace and exposes tenant navigation within the tenant routes', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    configureTenantManagementFixtures($this->migrateScaffoldDatabase(...));
    Route::middleware(['web', 'auth', 'check.permission'])->name('tenant.core-panel.')->prefix('review-tenant')->group(function (): void {
        require __DIR__.'/../../../core-panel/routes/web/admin/user-groups.php';
        require __DIR__.'/../../../core-panel/routes/web/admin/users.php';
    });
    Route::getRoutes()->refreshNameLookups();

    $actor = FakeUser::query()->create([
        'email' => 'tenant-groups@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Tenant',
        'last_name' => 'Group Reader',
        'password' => 'secret',
    ]);
    $groupView = Permission::findOrCreate('user-groups.view', 'web');
    $actor->givePermissionTo($groupView, Permission::findOrCreate('tenants.view', 'web'));

    $this->actingAs($actor)->get(route('core-panel.user-groups.index'))
        ->assertRedirectToRoute('core-panel.users.index', ['tab' => 'user_groups']);

    $tenantContext = tenancy();
    app()->instance(Tenancy::class, $tenantContext);
    $tenantContext->initialized = true;
    try {
        $groupIndex = route('tenant.core-panel.user-groups.index');
        $workspace = route('tenant.core-panel.users.index', ['tab' => 'user_groups']);
        $this->get($groupIndex)->assertRedirect($workspace);
        $this->get($workspace, ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.activeTab', 'user_groups')
            ->assertJsonPath('props.adminNavigation.administrationPermissions', ['horizon.view'])
            ->assertJsonPath('props.adminNavigation.userMenuLinks', []);
        $actor->revokePermissionTo($groupView);
        $this->get($groupIndex)->assertForbidden();
    } finally {
        $tenantContext->initialized = false;
    }
});

it('redirects tenant editors after saving to a page they may open', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    configureTenantManagementFixtures($this->migrateScaffoldDatabase(...));
    $tenant = ManagementDirectoryTestTenant::withoutEvents(fn () => ManagementDirectoryTestTenant::create(['id' => 'edit-fixture']));
    $tenant->domains()->create(['domain' => 'edit-fixture.example.test']);
    $actor = FakeUser::query()->create([
        'email' => 'tenant-editor@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Tenant',
        'last_name' => 'Editor',
        'password' => 'secret',
    ]);
    $userView = Permission::findOrCreate('users.view', 'web');
    $tenantView = Permission::findOrCreate('tenants.view', 'web');
    $actor->givePermissionTo(Permission::findOrCreate('tenants.update', 'web'), $userView);

    $this->actingAs($actor)->get(route('tenants.index'))->assertForbidden();
    $this->get(route('tenants.edit', $tenant->getKey()), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.returnUrl', route('core-panel.users.index', absolute: false));
    $update = route('tenants.update', $tenant->getKey());
    $payload = ['name' => 'Updated fixture', 'primary_domain' => 'edit-fixture.example.test'];
    $this->put($update, $payload)->assertRedirectToRoute('core-panel.users.index')->assertSessionHasNoErrors();
    expect($tenant->refresh()->getAttribute('name'))->toBe('Updated fixture');
    $this->get(route('core-panel.users.index'), ['X-Inertia' => 'true'])->assertOk();

    $actor->revokePermissionTo($userView);
    $this->put($update, $payload)->assertRedirectToRoute('core-panel.dashboard');
    $this->get(route('core-panel.dashboard'), ['X-Inertia' => 'true'])->assertOk();

    $actor->givePermissionTo($tenantView);
    $this->put($update, $payload)->assertRedirectToRoute('tenants.index');
});

it('allows central backup operators and rejects backup actions in tenant context', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $backupPath = corePanelTestTemporaryPath('tenancy-backup-management-access');
    File::ensureDirectoryExists($backupPath);
    $filename = 'tenancy-access-check.dump';
    File::put($backupPath.'/'.$filename, 'synthetic scoped backup fixture');
    config([
        'core-panel.administration.database_backups.enabled' => true,
        'core-panel.administration.database_backups.path' => $backupPath,
        'core-panel.administration.system_updates.enabled' => false,
        'core-panel.horizon.enabled' => false,
        'tenancy.database.central_connection' => 'sqlite',
    ]);
    $this->migrateScaffoldDatabase();
    app(PermissionRegistrar::class)->registerPermissions(Gate::getFacadeRoot());
    Route::middleware(['web', 'auth', 'check.permission'])->name('tenant.core-panel.')->prefix('review')->group(function (): void {
        require __DIR__.'/../../../core-panel/routes/web/admin/administration.php';
        require __DIR__.'/../../../core-panel/routes/web/admin/database-backups.php';
    });
    Route::getRoutes()->refreshNameLookups();

    Permission::findOrCreate('database-backups.view', 'web');
    $create = Permission::findOrCreate('database-backups.create', 'web');
    $update = Permission::findOrCreate('database-backups.update', 'web');
    $actor = FakeUser::query()->create([
        'email' => 'tenancy-backup-access@example.test',
        'email_verified_at' => now(),
        'first_name' => 'Backup',
        'last_name' => 'Editor',
        'password' => 'secret',
    ]);
    $actor->givePermissionTo($create);

    $index = route('core-panel.administration.index');
    $settingsUrl = route('core-panel.database-backups.settings.update');
    $settings = app(TenancyDatabaseBackupSettings::class);
    $values = array_replace($settings->toArray(), [
        'automatic_scope' => 'central_only',
        'encryption_code' => 'TEST-TENANCY-BACKUP-CODE',
        'retention_count' => 16,
        'retention_mode' => 'count',
    ]);
    $settings->update($values);

    $this->actingAs($actor)->get($index, ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.activeTab', 'database-backups')
        ->assertJsonPath('props.databaseBackupsTab.backups.0.name', $filename)
        ->assertJsonPath('props.databaseBackupsTab.routes.settings', null)
        ->assertJsonPath('props.databaseBackupsTab.settings.encryption_code', '')
        ->assertJsonPath('props.databaseBackupsTab.routes.download', null);
    $this->put($settingsUrl, [...$values, 'retention_count' => 20])->assertForbidden();
    expect($settings->toArray()['retention_count'])->toBe(16);

    $actor->revokePermissionTo($create);
    $actor->givePermissionTo($update);
    $this->get($index, ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.databaseBackupsTab.routes.settings', route('core-panel.database-backups.settings.update', absolute: false))
        ->assertJsonPath('props.databaseBackupsTab.routes.downloadSql', null);
    $this->get(route('tenant.core-panel.database-backups.download', $filename))->assertForbidden();
    $this->get(route('tenant.core-panel.database-backups.download-sql', $filename))->assertForbidden();
    $this->from($index)->put($settingsUrl, [...$values, 'retention_count' => 19])
        ->assertRedirect($index)->assertSessionHasNoErrors();
    expect($settings->toArray()['retention_count'])->toBe(19);

    $actor->givePermissionTo($create, Permission::findOrCreate('database-backups.restore', 'web'));
    $tenantContext = tenancy();
    app()->instance(Tenancy::class, $tenantContext);
    $tenantContext->initialized = true;
    try {
        $this->get(route('tenant.core-panel.administration.index'), ['X-Inertia' => 'true'])->assertForbidden();
        $this->put(route('tenant.core-panel.database-backups.settings.update'), [...$values, 'retention_count' => 22])
            ->assertForbidden();
        $this->post(route('tenant.core-panel.database-backups.store'))->assertForbidden();
        $this->post(route('tenant.core-panel.database-backups.restore', $filename))->assertForbidden();
        expect($settings->toArray()['retention_count'])->toBe(19);
    } finally {
        $tenantContext->initialized = false;
    }
});
