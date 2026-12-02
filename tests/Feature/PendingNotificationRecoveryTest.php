<?php

declare(strict_types=1);

use CorePanel\Jobs\SendOperationalNotification;
use CorePanel\Models\NotificationDelivery;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\Events\TenancyEnded;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;

final class NotificationRecoveryTestTenant extends Tenant implements TenantWithDatabase
{
    use HasDatabase;
}

it('recovers central and tenant pending deliveries and restores the central connection', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }

    $this->migrateScaffoldDatabase();
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php')->up();
    $originalPath = app()->databasePath();
    $directory = corePanelTestTemporaryPath('notification-recovery');
    mkdir($directory);
    app()->useDatabasePath($directory);
    config([
        'tenancy.tenant_model' => NotificationRecoveryTestTenant::class,
        'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
        'tenancy.database.central_connection' => 'sqlite',
        'tenancy.database.template_tenant_connection' => 'sqlite',
        'tenancy.database.managers.sqlite' => SQLiteDatabaseManager::class,
    ]);
    Event::listen(TenancyInitialized::class, fn (TenancyInitialized $event) => app(DatabaseTenancyBootstrapper::class)->bootstrap($event->tenancy->tenant));
    Event::listen(TenancyEnded::class, fn () => app(DatabaseTenancyBootstrapper::class)->revert());
    Queue::fake();

    $pending = static function (): string {
        return NotificationDelivery::create([
            'deduplication_key' => hash('sha256', uniqid()),
            'channel' => 'mail', 'status' => 'queued', 'payload' => [],
            'updated_at' => now()->subMinutes(16),
        ])->getKey();
    };

    $ids = [$pending()];
    try {
        foreach (['alpha', 'beta'] as $name) {
            $tenant = new NotificationRecoveryTestTenant;
            $tenant->forceFill(['id' => $name]);
            $tenant->setInternal('db_name', $name.'.sqlite');
            $tenant->saveQuietly();
            touch($directory.'/'.$name.'.sqlite');
            tenancy()->initialize($tenant);
            (require __DIR__.'/../../../core-panel/database/migrations/2026_11_09_000001_create_core_panel_notification_deliveries_table.php')->up();
            $ids[] = $pending();
            NotificationDelivery::create(['deduplication_key' => hash('sha256', uniqid()), 'channel' => 'mail', 'status' => 'failed', 'payload' => [], 'updated_at' => now()->subMinutes(16)]);
            tenancy()->end();
            app(DatabaseTenancyBootstrapper::class)->revert();
        }
        $this->artisan('core-panel:notifications:dispatch')->assertSuccessful();
        Queue::assertPushed(SendOperationalNotification::class, 3);
        foreach ($ids as $id) {
            Queue::assertPushed(SendOperationalNotification::class, fn ($job) => $job->deliveryId === $id);
        }
        expect(tenancy()->initialized)->toBeFalse()
            ->and(config('database.default'))->toBe('sqlite');
    } finally {
        tenancy()->end();
        app()->useDatabasePath($originalPath);
    }
});
