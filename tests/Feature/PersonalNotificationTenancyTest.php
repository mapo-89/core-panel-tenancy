<?php

declare(strict_types=1);

use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Auth\KnownLoginBrowsers;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Tests\FakeUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Queue;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;

final class PersonalNotificationTestTenant extends Tenant implements TenantWithDatabase
{
    use HasDatabase;
}

it('isolates personal notification preferences and inboxes across tenant database switches', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }

    $originalPath = app()->databasePath();
    $directory = corePanelTestTemporaryPath('notification-tenants');
    mkdir($directory);
    app()->useDatabasePath($directory);
    config([
        'tenancy.database.central_connection' => 'sqlite',
        'tenancy.database.template_tenant_connection' => 'sqlite',
        'tenancy.database.managers.sqlite' => SQLiteDatabaseManager::class,
    ]);
    $bootstrapper = app(DatabaseTenancyBootstrapper::class);
    $service = app(PersonalNotifications::class);
    $user = new FakeUser;
    $user->forceFill(['id' => 'shared-user-id']);
    $tenants = [];
    foreach (['alpha', 'beta'] as $name) {
        $tenant = new PersonalNotificationTestTenant;
        $tenant->forceFill(['id' => $name]);
        $tenant->setInternal('db_name', $name.'.sqlite');
        touch($directory.'/'.$name.'.sqlite');
        $tenants[$name] = $tenant;
    }

    try {
        foreach ($tenants as $tenant) {
            $bootstrapper->bootstrap($tenant);
            foreach ([
                '2026_01_01_000003_create_core_panel_settings_table.php',
                '2026_11_09_000001_create_core_panel_notification_deliveries_table.php',
                '2026_12_02_000002_create_personal_notifications_tables.php',
            ] as $migration) {
                (require __DIR__.'/../../../core-panel/database/migrations/'.$migration)->up();
            }
            $bootstrapper->revert();
        }
        $bootstrapper->bootstrap($tenants['alpha']);
        $browsers = app(KnownLoginBrowsers::class);
        $cookieName = KnownLoginBrowsers::COOKIE_NAME;
        expect($browsers->remember(Request::create('/login'), $user, 'web'))->toBeTrue();
        $alphaCookie = Cookie::queued($cookieName)->getValue();
        $gotifyServer = 'https://gotify.example.test';
        app(NotificationSettings::class)->save(['gotify_enabled' => true, 'gotify_url' => $gotifyServer]);
        $service->save(
            $user,
            ['login' => ['in_app' => true, 'mail' => false, 'gotify' => true], 'operational' => ['in_app' => true, 'mail' => false]],
            'synthetic-alpha-token',
            gotifyServer: $gotifyServer,
        );
        Queue::fake();
        $service->send($user, 'login', 'Alpha', 'Alpha message');
        expect(PersonalNotification::count())->toBe(1);
        $bootstrapper->revert();

        $bootstrapper->bootstrap($tenants['beta']);
        expect($browsers->remember(Request::create('/login', 'POST', cookies: [$cookieName => $alphaCookie]), $user, 'web'))->toBeTrue();
        app(NotificationSettings::class)->save(['gotify_enabled' => true, 'gotify_url' => $gotifyServer]);
        expect($service->preferences($user)['login']['in_app'])->toBeFalse()
            ->and($service->gotifyProfile($user)['configured'])->toBeFalse()
            ->and($service->gotifyToken($user, $gotifyServer))->toBeNull()
            ->and(PersonalNotification::count())->toBe(0);
        app(NotificationSettings::class)->save(['in_app_enabled' => false]);
        $service->send($user, 'operational', 'Beta', 'Disabled notification');
        expect(PersonalNotification::count())->toBe(0);
        $bootstrapper->revert();

        $bootstrapper->bootstrap($tenants['alpha']);
        expect($browsers->remember(Request::create('/login', 'POST', cookies: [$cookieName => $alphaCookie]), $user, 'web'))->toBeFalse();
        expect($service->channels()['in_app'])->toBeTrue()
            ->and($service->gotifyProfile($user)['configured'])->toBeTrue()
            ->and($service->gotifyToken($user, $gotifyServer))->toBe('synthetic-alpha-token')
            ->and($service->preferences($user)['login']['in_app'])->toBeTrue()
            ->and(PersonalNotification::count())->toBe(1);
    } finally {
        $bootstrapper->revert();
        app()->useDatabasePath($originalPath);
    }
});
