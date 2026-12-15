<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Tenancy;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cache only public branding metadata, never tenant URLs or authorization decisions.
 */
final class CentralBrandingCache
{
    /**
     * @param  Closure(): array{disk:string,logo_path:?string,name:string,subtitle:?string}  $load
     * @return array{disk:string,logo_path:?string,name:string,subtitle:?string}
     */
    public function remember(Closure $load): array
    {
        // Never publish uncommitted central values to a shared cache.
        if (DB::connection($this->centralConnection())->transactionLevel() > 0) {
            return $load();
        }

        // Explicit store access avoids the tenant tags of the tenancy CacheManager.
        $cache = $this->repository();
        $key = $this->key();
        $generation = $cache->get($key.':generation', 'initial');
        $locale = app()->currentLocale();

        /** @var array{disk:string,logo_path:?string,name:string,subtitle:?string} $branding */
        $branding = $cache->remember($key.':'.$locale.':'.(is_string($generation) ? $generation : 'initial'), now()->addMinute(), $load);

        return $branding;
    }

    public function invalidate(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            return;
        }

        $repository = $this->repository();
        $key = $this->key().':generation';
        $invalidate = static fn () => $repository->forever($key, (string) Str::uuid());
        $connection = DB::connection($this->centralConnection());

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($invalidate);

            return;
        }

        $invalidate();
    }

    private function repository(): Repository
    {
        $name = (string) config('cache.default');
        $configuration = config('cache.stores.'.$name);

        if (is_array($configuration) && ($configuration['driver'] ?? null) === 'database') {
            // A database store resolved while a tenant is active may retain a
            // connection instance that disappears during the central callback.
            $central = $this->centralConnection();
            $connection = $configuration['connection'] ?? null;
            $configuration['connection'] = $connection === null || $connection === 'tenant' ? $central : $connection;
            $lockConnection = $configuration['lock_connection'] ?? null;
            if ($lockConnection === null || $lockConnection === 'tenant') {
                $configuration['lock_connection'] = $configuration['connection'];
            }

            return Cache::build($configuration);
        }

        return Cache::store();
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    private function key(): string
    {
        $connection = $this->centralConnection();
        $identity = [
            config('app.key'),
            config('app.url'),
            $connection,
            config('database.connections.'.$connection.'.database'),
            config('database.connections.'.$connection.'.host'),
            config('database.connections.'.$connection.'.port'),
        ];

        return 'core-panel:central-branding:'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }
}
