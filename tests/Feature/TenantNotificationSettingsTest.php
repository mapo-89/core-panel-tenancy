<?php

declare(strict_types=1);

use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanel\Tests\FakeUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\ServiceProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

it('opens and saves tenant settings with the edit permission alone', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Route::middleware(['web', 'auth'])->name('tenant.core-panel.')->prefix('tenant-admin')->group(function (): void {
        require __DIR__.'/../../routes/web/admin/settings.php';
    });
    app('router')->getRoutes()->refreshNameLookups();
    app(PermissionRegistrar::class)->registerPermissions(Gate::getFacadeRoot());
    Permission::findOrCreate('settings.view', 'web');
    $update = Permission::findOrCreate('settings.update', 'web');
    $user = FakeUser::query()->create(['email' => 'tenant-admin@example.test', 'first_name' => 'Tenant', 'last_name' => 'Admin', 'password' => 'secret']);
    $user->givePermissionTo($update);
    app(SettingsRepository::class)->set('auth', 'github_client_secret', 'existing-tenant-test-secret', 'text', false);

    $this->actingAs($user)->get(route('tenant.core-panel.settings.index'), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.mailTestRecipient', $user->email)
        ->assertDontSee('existing-tenant-test-secret')
        ->assertJsonStructure(['props' => ['mailServerSettings', 'notificationSettings', 'notificationDeliveries']]);
    $this->put(route('tenant.core-panel.settings.mail-server.update'), [
        'host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'starttls', 'username' => '',
        'from_address' => 'sender@example.test', 'from_name' => 'Tenant',
    ])->assertRedirect(route('tenant.core-panel.settings.index', ['tab' => 'mail']));
    expect(app(MailServerSettings::class)->values()['configured'])->toBeTrue();
    $this->put(route('tenant.core-panel.settings.notifications.update'), [
        'gotify_enabled' => false, 'mail_enabled' => true, 'mail_recipients' => ['tenant-admin@example.test'],
    ])->assertRedirect(route('tenant.core-panel.settings.index', ['tab' => 'notifications']));
    expect(app(NotificationSettings::class)->values()['mail_recipients'])->toBe(['tenant-admin@example.test']);
});

it('reloads the tenant settings page when the web app install button changes', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    app()->register(ServiceProvider::class);
    config()->set('pwa.install-button', true);
    Route::middleware(['web', 'auth'])->name('tenant.core-panel.')->prefix('tenant-admin')->group(function (): void {
        require __DIR__.'/../../routes/web/admin/settings.php';
    });
    app('router')->getRoutes()->refreshNameLookups();
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'tenant-pwa@example.test', 'first_name' => 'Tenant', 'last_name' => 'Admin', 'password' => 'secret']);

    $this->actingAs($user)->put(route('tenant.core-panel.settings.update', ['group' => 'general']), [
        'values' => [
            'app_name' => ['value' => 'Tenant'],
            'app_subtitle' => ['value' => 'Test'],
            'timezone' => ['value' => 'UTC'],
            'pwa_install_button' => ['value' => false],
        ],
    ], ['X-Inertia' => 'true'])->assertStatus(409)
        ->assertHeader('X-Inertia-Location', route('tenant.core-panel.settings.index', ['tab' => 'general']));
});
