<?php

declare(strict_types=1);

use CorePanel\Models\PersonalNotification;
use CorePanel\Support\Auth\KnownLoginBrowsers;
use CorePanel\Support\Notifications\PersonalNotifications;
use CorePanel\Tests\FakeUser;
use CorePanelTenancy\Http\Controllers\TenantImpersonationController;
use CorePanelTenancy\Support\Tenancy\CentralImpersonationContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;
use Stancl\Tenancy\Database\Models\ImpersonationToken;
use Stancl\Tenancy\Database\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('stores impersonation context only after a successful login and suppresses browser alerts', function (bool $validUser): void {
    $this->migrateScaffoldDatabase();

    if (! Schema::hasTable('tenant_user_impersonation_tokens')) {
        Schema::create('tenant_user_impersonation_tokens', static function (Blueprint $table): void {
            $table->string('token', 128)->primary();
            $table->string('tenant_id');
            $table->string('user_id');
            $table->string('auth_guard');
            $table->string('redirect_url');
            $table->timestamp('created_at');
        });
    }

    $currentTenantUser = FakeUser::query()->create([
        'email' => 'tenant-user@example.test',
        'first_name' => 'Tenant',
        'last_name' => 'User',
        'password' => bcrypt('password'),
    ]);
    $centralUser = FakeUser::query()->create([
        'email' => 'central-admin@example.test',
        'first_name' => 'Central',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    $tenant = new Tenant;
    $tenant->setKeyType('string');
    $tenant->forceFill([
        'id' => 'tenant-alpha',
    ]);

    tenancy()->getBootstrappersUsing = static fn (): array => [];
    tenancy()->initialize($tenant);
    app()->instance(TenantContract::class, $tenant);

    app(PersonalNotifications::class)->save($centralUser, ['login' => ['in_app' => true]]);
    $token = 'test-impersonation-token';
    ImpersonationToken::query()->insert([
        'token' => $token,
        'tenant_id' => 'tenant-alpha',
        'user_id' => $validUser ? (string) $centralUser->getAuthIdentifier() : 'missing-user-id',
        'auth_guard' => 'web',
        'redirect_url' => '/dashboard',
        'created_at' => Carbon::now(),
    ]);

    $request = Request::create('/testing/tenant-impersonation/'.$token, 'GET', [
        CentralImpersonationContext::QUERY_KEY => app(CentralImpersonationContext::class)->encryptedPayload($centralUser),
    ]);
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    $guard = Auth::guard('web');
    if (method_exists($guard, 'setRequest')) {
        $guard->setRequest($request);
    }

    $guard->login($currentTenantUser);

    try {
        $response = app(TenantImpersonationController::class)($request, $token);
        expect($validUser)->toBeTrue()
            ->and($response->getTargetUrl())->toEndWith('/dashboard');
    } catch (HttpException $exception) {
        if ($validUser) {
            throw $exception;
        }

        expect($exception->getStatusCode())->toBe(403);
    }

    expect($session->has(CentralImpersonationContext::SESSION_KEY))->toBe($validUser)
        ->and($session->has(CentralImpersonationContext::TENANT_AUTH_GUARD_SESSION_KEY))->toBe($validUser)
        ->and($session->has(CentralImpersonationContext::TENANT_USER_ID_SESSION_KEY))->toBe($validUser)
        ->and(ImpersonationToken::find($token) === null)->toBe($validUser)
        ->and($guard->id())->toBe(($validUser ? $centralUser : $currentTenantUser)->getAuthIdentifier())
        ->and(PersonalNotification::count())->toBe(0)
        ->and(Cookie::hasQueued(KnownLoginBrowsers::COOKIE_NAME))->toBeFalse();

    tenancy()->end();
})->with(['valid account' => true, 'unknown account' => false]);

it('stores and clears tenant authentication context in the impersonation session', function (): void {
    $request = Request::create('/testing/tenant-impersonation', 'GET');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);

    $context = app(CentralImpersonationContext::class);

    $context->storeTenantAuthentication($request, 'web', 'tenant-user-id');

    expect($session->get(CentralImpersonationContext::TENANT_AUTH_GUARD_SESSION_KEY))->toBe('web')
        ->and($session->get(CentralImpersonationContext::TENANT_USER_ID_SESSION_KEY))->toBe('tenant-user-id');

    $context->forget($request);

    expect($session->has(CentralImpersonationContext::TENANT_AUTH_GUARD_SESSION_KEY))->toBeFalse()
        ->and($session->has(CentralImpersonationContext::TENANT_USER_ID_SESSION_KEY))->toBeFalse();
});
