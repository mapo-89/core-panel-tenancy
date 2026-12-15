<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Tenancy;

use CorePanel\Contracts\SettingsLogoUrlGenerator;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\Settings\SettingsLogoManager;
use CorePanel\Support\Settings\SettingsRepository;
use CorePanelTenancy\Support\Settings\TenantAwareSettingsLogoUrlGenerator;
use CorePanelTenancy\Support\TenantModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;

final readonly class TenantSwitcher
{
    private const CENTRAL_VALUE = '__central__';

    public function __construct(
        private CentralImpersonationContext $impersonationContext,
        private PermissionService $permissions,
        private SettingsRepository $settings,
        private SettingsLogoManager $settingsLogo,
        private TenantModelResolver $tenants,
    ) {}

    /**
     * @return array{
     *     current_value:string,
     *     options:list<array{
     *         action:'central'|'tenant',
     *         label:string,
     *         logo_url:?string,
     *         meta:?string,
     *         method:'get'|'post',
     *         url:string,
     *         value:string
     *     }>
     * }|null
     */
    public function forRequest(Request $request): ?array
    {
        $actor = $this->authorizedActor($request);

        if (! $actor instanceof Authenticatable) {
            return null;
        }

        $impersonateRoute = $this->impersonateRouteName($request);

        if ($impersonateRoute === null) {
            return null;
        }

        $tenantModel = $this->tenants->tenantModelClass();
        $tenantOptions = $tenantModel::query()
            ->with('domains')
            ->orderBy('id')
            ->get()
            ->map(fn (Model $tenant): array => $this->tenantOption($tenant, $impersonateRoute))
            ->values()
            ->all();

        if ($tenantOptions === []) {
            return null;
        }

        return [
            'current_value' => $request->routeIs('tenant.*') && tenancy()->initialized
                ? (string) tenant()->getTenantKey()
                : self::CENTRAL_VALUE,
            'options' => [
                $this->centralOption($request),
                ...$tenantOptions,
            ],
        ];
    }

    private function authorizedActor(Request $request): ?Authenticatable
    {
        if ($request->routeIs('tenant.*')) {
            return $this->impersonationContext->authorizedCentralUser($request);
        }

        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        return $this->permissions->userHas($user, 'tenants.update')
            ? $user
            : null;
    }

    /**
     * @return array{
     *     action:'central',
     *     label:string,
     *     logo_url:?string,
     *     meta:?string,
     *     method:'get',
     *     url:string,
     *     value:string
     * }
     */
    private function centralOption(Request $request): array
    {
        $branding = $this->centralBranding($request);
        $centralDomain = (string) (config('tenancy.central_domains')[0] ?? parse_url((string) config('app.url'), PHP_URL_HOST) ?? '');
        $leaveUrl = $this->routeExists('tenant.leave-impersonation')
            ? route('tenant.leave-impersonation')
            : $this->impersonationContext->centralAppUrl($request);

        return [
            'action' => 'central',
            'label' => $branding['name'],
            'logo_url' => $branding['logo_url'],
            'meta' => $branding['subtitle'] !== null && $branding['subtitle'] !== ''
                ? $branding['subtitle']
                : $centralDomain,
            'method' => 'get',
            'url' => $request->routeIs('tenant.*')
                ? $leaveUrl
                : $this->impersonationContext->centralAppUrl($request),
            'value' => self::CENTRAL_VALUE,
        ];
    }

    /**
     * @return array{
     *     action:'tenant',
     *     label:string,
     *     logo_url:null,
     *     meta:?string,
     *     method:'post',
     *     url:string,
     *     value:string
     * }
     */
    private function tenantOption(Model $tenant, string $routeName): array
    {
        $primaryDomain = $this->primaryDomain($tenant);
        $label = trim((string) $tenant->getAttribute('name'));

        return [
            'action' => 'tenant',
            'label' => $label !== '' ? $label : ($primaryDomain !== '' ? $primaryDomain : (string) $tenant->getKey()),
            'logo_url' => null,
            'meta' => $primaryDomain !== '' ? $primaryDomain : null,
            'method' => 'post',
            'url' => route($routeName, ['tenant' => $tenant->getKey()]),
            'value' => (string) $tenant->getKey(),
        ];
    }

    /**
     * @return array{logo_url:?string,name:string,subtitle:?string}
     */
    private function centralBranding(Request $request): array
    {
        $branding = app(CentralBrandingCache::class)->remember(function (): array {
            return $this->inCentralContext(function (): array {
                $settings = $this->settings->publicUncached();
                $name = data_get($settings, 'general.app_name');
                $subtitle = data_get($settings, 'general.app_subtitle');

                return [
                    'disk' => (string) config('core-panel.files.logo.disk', config('core-panel.files.disk', 'public')),
                    'logo_path' => $this->settingsLogo->currentPath(),
                    'name' => is_string($name) && trim($name) !== '' ? trim($name) : (string) config('app.name'),
                    'subtitle' => is_string($subtitle) && trim($subtitle) !== '' ? trim($subtitle) : null,
                ];
            });
        });

        $path = $branding['logo_path'];
        $logoUrl = null;
        if ($path !== null) {
            if (! in_array($branding['disk'], ['local', 'public'], true)) {
                $logoUrl = $this->inCentralContext(fn (): string => Storage::disk($branding['disk'])->url($path));
            } elseif (tenancy()->initialized && $this->usesDefaultCentralOrigin(app(SettingsLogoUrlGenerator::class))) {
                $origin = parse_url($this->impersonationContext->centralAppUrl($request));
                if (is_array($origin) && isset($origin['scheme'], $origin['host'])) {
                    $logoUrl = $origin['scheme'].'://'.$origin['host']
                        .(isset($origin['port']) ? ':'.$origin['port'] : '').'/storage/'.ltrim($path, '/');
                }
            } else {
                $logoUrl = $this->inCentralContext(fn (): string => app(SettingsLogoUrlGenerator::class)->generate($path));
            }
        }

        return ['logo_url' => $logoUrl, 'name' => $branding['name'], 'subtitle' => $branding['subtitle']];
    }

    private function usesDefaultCentralOrigin(SettingsLogoUrlGenerator $generator): bool
    {
        return $generator instanceof TenantAwareSettingsLogoUrlGenerator && ! config('app.asset_url');
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function inCentralContext(\Closure $callback): mixed
    {
        $tenant = tenancy()->initialized ? tenancy()->tenant : null;
        if ($tenant instanceof TenantContract) {
            tenancy()->end();
        }

        try {
            return $callback();
        } finally {
            if ($tenant instanceof TenantContract) {
                tenancy()->initialize($tenant);
            }
        }
    }

    private function impersonateRouteName(Request $request): ?string
    {
        $routeName = $request->routeIs('tenant.*')
            ? 'tenant.tenants.impersonate'
            : 'tenants.impersonate';

        return $this->routeExists($routeName)
            ? $routeName
            : null;
    }

    private function routeExists(string $name): bool
    {
        return app('router')->getRoutes()->getByName($name) !== null;
    }

    private function primaryDomain(Model $tenant): string
    {
        if ($tenant->relationLoaded('domains')) {
            $domains = $tenant->getRelation('domains');

            if ($domains instanceof EloquentCollection) {
                $domain = $domains
                    ->sortBy('id')
                    ->first()?->getAttribute('domain');

                return is_string($domain) ? trim($domain) : '';
            }
        }

        if (method_exists($tenant, 'domains')) {
            $domain = $tenant->domains()
                ->orderBy('id')
                ->value('domain');

            return is_string($domain) ? trim($domain) : '';
        }

        return '';
    }
}
