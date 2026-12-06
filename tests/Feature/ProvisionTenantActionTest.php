<?php

declare(strict_types=1);

use CorePanel\Tests\FakeUser;
use CorePanelTenancy\Domain\Tenancy\Actions\ProvisionTenantAction;
use CorePanelTenancy\Domain\Tenancy\Actions\UpsertTenantSuperAdminAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\Tenancy;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;
use Stancl\Tenancy\UUIDGenerator;

final class ProvisioningTestTenant extends Tenant implements TenantWithDatabase
{
    use HasDatabase;
}

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php')->up();
    (require __DIR__.'/../../database/migrations/2026_01_01_000020_create_domains_table.php')->up();
    $this->originalDatabasePath = app()->databasePath();
    $this->provisionDirectory = corePanelTestTemporaryPath('tenant-provisioning');
    mkdir($this->provisionDirectory);
    app()->useDatabasePath($this->provisionDirectory);
    app()->bind(UniqueIdentifierGenerator::class, UUIDGenerator::class);
    config([
        'tenancy.tenant_model' => ProvisioningTestTenant::class,
        'tenancy.domain_model' => Domain::class,
        'tenancy.database.central_connection' => 'sqlite',
        'tenancy.database.template_tenant_connection' => 'sqlite',
        'tenancy.database.managers.sqlite' => SQLiteDatabaseManager::class,
    ]);
});

afterEach(function (): void {
    if (isset($this->originalDatabasePath)) {
        app()->useDatabasePath($this->originalDatabasePath);
    }
});

it('publishes tenant domains only after successful initialization', function (): void {
    $tenant = app(ProvisionTenantAction::class)->execute(['alpha.example.test'], tenantId: 'alpha', initialize: function (): void {
        expect(Domain::query()->count())->toBe(0);
    });

    expect($tenant->getKey())->toBe('alpha')
        ->and(Domain::query()->where('tenant_id', 'alpha')->count())->toBe(1);
});

it('compensates a failed initialization using the database creation event', function (): void {
    Event::listen(TenantCreated::class, function (TenantCreated $event): void {
        touch($this->provisionDirectory.'/alpha.sqlite');
        event(new DatabaseCreated($event->tenant));
    });

    expect(fn () => app(ProvisionTenantAction::class)->execute(['alpha.example.test'], 'alpha', 'alpha.sqlite', initialize: static function (): void {
        throw new RuntimeException('Initialization failed.');
    }))->toThrow(RuntimeException::class, 'Initialization failed.');

    expect(ProvisioningTestTenant::query()->count())->toBe(0)
        ->and(Domain::query()->count())->toBe(0)
        ->and(is_file($this->provisionDirectory.'/alpha.sqlite'))->toBeFalse();
});

it('leaves an existing database untouched when creation did not complete', function (): void {
    touch($this->provisionDirectory.'/existing.sqlite');
    Event::listen(TenantCreated::class, static function (): void {
        throw new RuntimeException('Database creation was not completed.');
    });

    expect(fn () => app(ProvisionTenantAction::class)->execute(['existing.example.test'], 'existing', 'existing.sqlite'))
        ->toThrow(RuntimeException::class, 'Database creation was not completed.');

    expect(ProvisioningTestTenant::query()->count())->toBe(0)
        ->and(Domain::query()->count())->toBe(0)
        ->and(is_file($this->provisionDirectory.'/existing.sqlite'))->toBeTrue();
});

it('does not accept an administrator when role tables are not available', function (): void {
    Schema::create('users', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });
    app()->singleton(Tenancy::class);
    $tenant = new ProvisioningTestTenant(['id' => 'alpha']);
    $tenant->saveQuietly();

    expect(app(UpsertTenantSuperAdminAction::class)->execute($tenant, [
        'first_name' => 'Tenant', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-password',
    ]))->toBeNull()
        ->and(DB::table('users')->count())->toBe(0)
        ->and(tenancy()->initialized)->toBeFalse();
});

it('confirms the persisted super admin role before returning success', function (): void {
    $this->migrateScaffoldDatabase();
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php')->up();
    app()->singleton(Tenancy::class);
    config(['core-panel.user_model' => FakeUser::class]);
    $tenant = new ProvisioningTestTenant(['id' => 'alpha']);
    $tenant->saveQuietly();

    $admin = app(UpsertTenantSuperAdminAction::class)->execute($tenant, [
        'first_name' => 'Tenant', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret-password',
    ]);

    expect($admin)->toBeInstanceOf(FakeUser::class)
        ->and($admin->fresh()->hasRole('super-admin', 'web'))->toBeTrue()
        ->and($tenant->fresh()->getAttribute('super_admin_user_id'))->toBe((string) $admin->getAuthIdentifier());
});
