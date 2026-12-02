<?php

declare(strict_types=1);

use CorePanel\Support\Mail\MailServerSettings;
use CorePanel\Support\Notifications\NotificationSettings;
use CorePanel\Tests\FakeUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

it('exposes and saves mail and notification settings through tenant route overrides', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    Route::middleware(['web', 'auth'])->name('tenant.core-panel.')->prefix('tenant-admin')->group(function (): void {
        require __DIR__.'/../../routes/web/admin/settings.php';
    });
    app('router')->getRoutes()->refreshNameLookups();
    Gate::before(fn () => true);
    $user = FakeUser::query()->create(['email' => 'tenant-admin@example.test', 'first_name' => 'Tenant', 'last_name' => 'Admin', 'password' => 'secret']);
    $this->actingAs($user)->get(route('tenant.core-panel.settings.index'), ['X-Inertia' => 'true'])
        ->assertOk()->assertJsonPath('props.mailTestRecipient', $user->email)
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
