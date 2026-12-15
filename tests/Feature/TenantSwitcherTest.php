<?php

declare(strict_types=1);

use CorePanel\Contracts\SettingsLogoUrlGenerator;
use CorePanel\Support\Settings\SettingsLogoManager;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanelTenancy\Http\Middleware\RedirectImpersonatingTenantGuest;
use CorePanelTenancy\Support\Tenancy\CentralBrandingCache;
use CorePanelTenancy\Support\Tenancy\CentralImpersonationContext;
use CorePanelTenancy\Support\Tenancy\TenantSwitcher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\Events\TenancyEnded;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Listeners\BootstrapTenancy;
use Stancl\Tenancy\Listeners\RevertToCentralContext;
use Stancl\Tenancy\Tenancy;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;

final class ConfiguredCorePanelUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

it('uses the eager loaded domains relation when resolving the primary domain', function (): void {
    $switcher = app(TenantSwitcher::class);
    $tenant = new class extends Model
    {
        protected $guarded = [];

        public function domains(): never
        {
            throw new RuntimeException('domains() should not be queried when the relation is already loaded.');
        }
    };

    $firstDomain = new class extends Model
    {
        protected $guarded = [];
    };
    $firstDomain->forceFill([
        'id' => 10,
        'domain' => 'beta.example.test',
    ]);

    $secondDomain = new class extends Model
    {
        protected $guarded = [];
    };
    $secondDomain->forceFill([
        'id' => 5,
        'domain' => 'alpha.example.test',
    ]);

    $tenant->setRelation('domains', new EloquentCollection([
        $firstDomain,
        $secondDomain,
    ]));

    $method = new ReflectionMethod($switcher, 'primaryDomain');
    $method->setAccessible(true);

    expect($method->invoke($switcher, $tenant))
        ->toBe('alpha.example.test');
});

it('runs central impersonation callbacks outside the tenant context and restores the tenant afterwards', function (): void {
    $tenant = new Tenant;
    $tenant->forceFill([
        'id' => 'tenant-alpha',
    ]);

    tenancy()->getBootstrappersUsing = static fn (): array => [];
    tenancy()->initialize($tenant);

    $method = new ReflectionMethod(CentralImpersonationContext::class, 'runInCentralContext');
    $method->setAccessible(true);
    $initializedInsideCallback = $method->invoke(
        app(CentralImpersonationContext::class),
        static fn (): bool => tenancy()->initialized,
    );

    expect($initializedInsideCallback)->toBeFalse();
});

it('resolves the configured core panel user model before the auth provider model', function (): void {
    $this->migrateScaffoldDatabase();

    config()->set('core-panel.user_model', ConfiguredCorePanelUser::class);
    config()->set('auth.providers.users.model', stdClass::class);
    config()->set('tenancy.database.central_connection', 'sqlite');

    $user = ConfiguredCorePanelUser::query()->create([
        'id' => 'central-user-id',
        'email' => 'central@example.test',
        'first_name' => 'Central',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    $request = Request::create('/tenant/dashboard');
    $session = app('session.store');
    $session->start();
    $session->put(CentralImpersonationContext::SESSION_KEY, $user->getAuthIdentifier());
    $request->setLaravelSession($session);

    expect(app(CentralImpersonationContext::class)->centralUser($request))
        ->toBeInstanceOf(ConfiguredCorePanelUser::class)
        ->getAuthIdentifier()->toBe($user->getAuthIdentifier());
});

it('redirects impersonating tenant guests to leave impersonation instead of the tenant login', function (): void {
    $this->migrateScaffoldDatabase();

    config()->set('core-panel.user_model', ConfiguredCorePanelUser::class);
    config()->set('auth.providers.users.model', stdClass::class);
    config()->set('tenancy.database.central_connection', 'sqlite');

    $user = ConfiguredCorePanelUser::query()->create([
        'id' => 'central-user-id',
        'email' => 'central@example.test',
        'first_name' => 'Central',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Route::middleware(['web', RedirectImpersonatingTenantGuest::class])
        ->name('tenant.')
        ->group(function (): void {
            Route::get('/tenant/dashboard', static fn (): string => 'tenant-dashboard')->name('dashboard');
            Route::get('/tenant/leave-impersonation', static fn (): string => 'leave')->name('leave-impersonation');
        });

    $response = $this->withSession([
        CentralImpersonationContext::SESSION_KEY => $user->getAuthIdentifier(),
    ])->get('/tenant/dashboard');

    $response->assertRedirect(route('tenant.leave-impersonation'));
});

it('restores tenant authentication for impersonating central admins before redirecting them away', function (): void {
    $this->migrateScaffoldDatabase();

    config()->set('core-panel.user_model', ConfiguredCorePanelUser::class);
    config()->set('auth.providers.users.model', ConfiguredCorePanelUser::class);
    config()->set('tenancy.database.central_connection', 'sqlite');

    $centralUser = ConfiguredCorePanelUser::query()->create([
        'id' => 'central-user-id',
        'email' => 'central@example.test',
        'first_name' => 'Central',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);
    $tenantUser = ConfiguredCorePanelUser::query()->create([
        'id' => 'tenant-user-id',
        'email' => 'tenant@example.test',
        'first_name' => 'Tenant',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Route::middleware(['web', RedirectImpersonatingTenantGuest::class])
        ->name('tenant.')
        ->group(function (): void {
            Route::get('/tenant/dashboard', static fn (Request $request): string => (string) $request->user()?->getAuthIdentifier())->name('dashboard');
            Route::get('/tenant/leave-impersonation', static fn (): string => 'leave')->name('leave-impersonation');
        });

    $response = $this->withSession([
        CentralImpersonationContext::SESSION_KEY => $centralUser->getAuthIdentifier(),
        CentralImpersonationContext::TENANT_AUTH_GUARD_SESSION_KEY => 'web',
        CentralImpersonationContext::TENANT_USER_ID_SESSION_KEY => $tenantUser->getAuthIdentifier(),
    ])->get('/tenant/dashboard');

    $response->assertOk()
        ->assertSeeText((string) $tenantUser->getAuthIdentifier());
});

it('caches central branding separately by locale and invalidates it when central settings change', function (): void {
    app()->instance(Tenancy::class, new Tenancy);
    $this->migrateScaffoldDatabase();
    config(['tenancy.database.central_connection' => 'sqlite', 'tenancy.central_domains' => ['central.example.test']]);
    $settings = app(SettingsRepository::class);
    $settings->set('general', 'app_name', 'Central Brand', isPublic: true);
    $settings->set('general', 'app_logo_path', ['path' => 'branding/central.png'], 'json');

    $tenant = new Tenant;
    $tenant->forceFill(['id' => 'branding-fixture']);
    tenancy()->getBootstrappersUsing = static fn (): array => [];
    tenancy()->initialize($tenant);
    $initializations = 0;
    Event::listen(TenancyInitialized::class, function () use (&$initializations): void {
        $initializations++;
    });
    $switcher = app(TenantSwitcher::class);
    $method = new ReflectionMethod($switcher, 'centralBranding');
    $request = Request::create('https://tenant.example.test/dashboard');

    try {
        $first = $method->invoke($switcher, $request);
        $second = $method->invoke($switcher, $request);
        expect($first)->toBe($second)
            ->and($first['name'])->toBe('Central Brand')
            ->and($first['logo_url'])->toBe('https://central.example.test/storage/branding/central.png')
            ->and($initializations)->toBe(1)
            ->and(tenancy()->tenant)->toBe($tenant);

        tenancy()->end();
        $settings->set('general', 'app_name', 'Renamed Brand', isPublic: true);
        tenancy()->initialize($tenant);
        $renamed = $method->invoke($switcher, $request);
        expect($renamed['name'])->toBe('Renamed Brand')
            ->and($initializations)->toBe(3);
        $generator = Mockery::mock(SettingsLogoUrlGenerator::class);
        $generator->shouldReceive('generate')->once()->with('branding/central.png')->andReturnUsing(function (): string {
            expect(tenancy()->initialized)->toBeFalse();

            return 'https://cdn.example.test/custom/central.png';
        });
        app()->instance(SettingsLogoUrlGenerator::class, $generator);
        expect($method->invoke($switcher, $request)['logo_url'])->toBe('https://cdn.example.test/custom/central.png')
            ->and(tenancy()->tenant)->toBe($tenant)
            ->and($initializations)->toBe(4);
        tenancy()->end();
        Storage::fake('public');
        app(SettingsLogoManager::class)->delete();
        tenancy()->initialize($tenant);
        $withoutLogo = $method->invoke($switcher, $request);
        expect($withoutLogo['name'])->toBe('Renamed Brand')
            ->and($withoutLogo['logo_url'])->toBeNull()
            ->and($initializations)->toBe(6);
    } finally {
        tenancy()->end();
    }
});

it('separates branding cache snapshots by locale, expires and does not invalidate central branding on tenant writes', function (): void {
    app()->instance(Tenancy::class, new Tenancy);
    $cache = app(CentralBrandingCache::class);
    $loads = 0;
    $load = function () use (&$loads): array {
        $loads++;

        return ['disk' => 'public', 'logo_path' => null, 'name' => app()->currentLocale().'-'.$loads, 'subtitle' => null];
    };
    app()->setLocale('de');
    expect($cache->remember($load)['name'])->toBe('de-1')
        ->and($cache->remember($load)['name'])->toBe('de-1');
    app()->setLocale('en');
    expect($cache->remember($load)['name'])->toBe('en-2');
    $tenant = new Tenant;
    $tenant->forceFill(['id' => 'branding-other']);
    tenancy()->getBootstrappersUsing = static fn (): array => [];
    tenancy()->initialize($tenant);
    try {
        $cache->invalidate();
        expect($cache->remember($load)['name'])->toBe('en-2');
    } finally {
        tenancy()->end();
    }
    $this->travel(61)->seconds();
    expect($cache->remember($load)['name'])->toBe('en-3');
    $cache->invalidate();
    expect($cache->remember($load)['name'])->toBe('en-4');
});

final class BrandingDatabaseTenant extends Tenant implements TenantWithDatabase
{
    use HasDatabase;

    protected $keyType = 'string';

    public $incrementing = false;
}

it('uses the central database cache when branding is loaded from an actual separate tenant database', function (): void {
    $this->migrateScaffoldDatabase();
    app(SettingsRepository::class)->set('general', 'app_name', 'Central Fixture', isPublic: true);

    $directory = corePanelTestTemporaryPath('branding-database-cache');
    mkdir($directory);
    touch($directory.'/tenant.sqlite');
    app()->useDatabasePath($directory);
    config([
        'tenancy.database.central_connection' => 'sqlite',
        'tenancy.database.template_tenant_connection' => 'sqlite',
        'tenancy.database.managers.sqlite' => SQLiteDatabaseManager::class,
        'tenancy.central_domains' => ['central.example.test'],
        'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
        'cache.stores.database.connection' => null,
        'cache.stores.database.table' => 'cache',
    ]);
    app()->instance(Tenancy::class, new Tenancy);
    Event::listen(TenancyInitialized::class, BootstrapTenancy::class);
    Event::listen(TenancyEnded::class, RevertToCentralContext::class);
    $tenant = new BrandingDatabaseTenant;
    $tenant->forceFill(['id' => 'branding-db-fixture']);
    $tenant->setInternal('db_name', 'tenant.sqlite');

    $createCacheTables = static function (string $connection): void {
        $schema = Schema::connection($connection);
        if (! $schema->hasTable('cache')) {
            $schema->create('cache', static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }
        if (! $schema->hasTable('cache_locks')) {
            $schema->create('cache_locks', static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }
    };
    $createCacheTables('sqlite');
    config(['cache.default' => 'database']);
    $resetCache = static function (): void {
        Cache::forgetDriver('database');
        app()->forgetInstance('cache.store');
        app()->forgetInstance(SettingsRepository::class);
    };

    tenancy()->initialize($tenant);
    try {
        $createCacheTables('tenant');
        $resetCache();
        expect(app(SettingsRepository::class))->toBeInstanceOf(SettingsRepository::class);
        $switcher = app(TenantSwitcher::class);
        $method = new ReflectionMethod($switcher, 'centralBranding');
        $request = Request::create('https://tenant.example.test/dashboard');
        $first = $method->invoke($switcher, $request);
        expect($first['name'])->toBe('Central Fixture')
            ->and($method->invoke($switcher, $request))->toBe($first)
            ->and(config('database.default'))->toBe('tenant');

        tenancy()->end();
        $resetCache();
        app(SettingsRepository::class)->set('general', 'app_name', 'Renamed Central Fixture', isPublic: true);
        tenancy()->initialize($tenant);
        $resetCache();
        $switcher = app(TenantSwitcher::class);
        expect($method->invoke($switcher, $request)['name'])->toBe('Renamed Central Fixture')
            ->and(tenancy()->tenant)->toBe($tenant)
            ->and(config('database.default'))->toBe('tenant');
    } finally {
        tenancy()->end();
    }
});

it('keeps uncommitted central branding out of the cache and invalidates only after commit', function (string $store): void {
    $this->migrateScaffoldDatabase();
    app()->instance(Tenancy::class, new Tenancy);
    config(['tenancy.database.central_connection' => 'sqlite', 'cache.default' => $store,
        'cache.stores.database.connection' => null, 'cache.stores.database.table' => 'cache']);
    if ($store === 'database') {
        $schema = Schema::connection('sqlite');
        if (! $schema->hasTable('cache')) {
            $schema->create('cache', static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }
        Cache::forgetDriver('database');
        app()->forgetInstance('cache.store');
        app()->forgetInstance(SettingsRepository::class);
    }
    $settings = app(SettingsRepository::class);
    $cache = app(CentralBrandingCache::class);
    $loads = 0;
    $load = function () use ($settings, &$loads): array {
        $loads++;

        return ['name' => $settings->publicUncached()['general']['app_name'], 'subtitle' => null, 'disk' => 'public', 'logo_path' => null];
    };

    $settings->set('general', 'app_name', 'Committed Brand', isPublic: true);
    expect($cache->remember($load)['name'])->toBe('Committed Brand')->and($loads)->toBe(1);
    expect(fn () => DB::transaction(function () use ($settings, $cache, $load): void {
        $settings->set('general', 'app_name', 'Rolled-back Brand', isPublic: true);
        expect($cache->remember($load)['name'])->toBe('Rolled-back Brand');
        throw new RuntimeException('rollback fixture');
    }))->toThrow(RuntimeException::class, 'rollback fixture');

    expect($cache->remember($load)['name'])->toBe('Committed Brand')->and($loads)->toBe(2);
    DB::transaction(function () use ($settings, $cache, $load): void {
        $settings->set('general', 'app_name', 'Renamed Brand', isPublic: true);
        expect($cache->remember($load)['name'])->toBe('Renamed Brand');
    });
    expect($cache->remember($load)['name'])->toBe('Renamed Brand')
        ->and($loads)->toBe(4)
        ->and($cache->remember($load)['name'])->toBe('Renamed Brand')
        ->and($loads)->toBe(4);
})->with(['array', 'database']);
