<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Administration\DatabaseBackups;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RuntimeException;
use Stancl\Tenancy\Contracts\Tenant;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Throwable;

final class TenancyDatabaseBackupTenancySupport
{
    public function centralConnectionName(): string
    {
        $connection = config('tenancy.database.central_connection');

        return is_string($connection) && $connection !== ''
            ? $connection
            : (string) config('database.default');
    }

    public function enabledForBackups(): bool
    {
        return function_exists('tenancy') && $this->tenantModelClass() !== null;
    }

    public function findTenant(string $tenantId): ?object
    {
        $tenantModel = $this->tenantModelClass();

        if ($tenantModel === null) {
            return null;
        }

        $tenant = $tenantModel::query()->find($tenantId);

        return is_object($tenant) ? $tenant : null;
    }

    /**
     * @return Collection<int, object>
     */
    public function tenants(): Collection
    {
        $tenantModel = $this->tenantModelClass();

        if ($tenantModel === null) {
            return collect();
        }

        $query = $tenantModel::query();

        try {
            return $query->with('domains')->orderBy($query->getModel()->getKeyName())->get();
        } catch (Throwable) {
            return $tenantModel::query()->orderBy($query->getModel()->getKeyName())->get();
        }
    }

    public function tenantId(object $tenant): string
    {
        if ($tenant instanceof Model) {
            return (string) $tenant->getKey();
        }

        return (string) data_get($tenant, 'id', '');
    }

    public function tenantLabel(object $tenant): string
    {
        $primaryDomain = data_get($tenant, 'primary_domain');

        if (is_string($primaryDomain) && trim($primaryDomain) !== '') {
            return trim($primaryDomain);
        }

        $domains = data_get($tenant, 'domains');

        if ($domains instanceof Collection) {
            $domain = $domains->sortBy('id')->first();
            $value = data_get($domain, 'domain');

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return $this->tenantId($tenant);
    }

    /** @return array{name:string|null,connection:string,driver:mixed}|null */
    public function describeTenantDatabase(object $tenant): ?array
    {
        if (! $tenant instanceof TenantWithDatabase) {
            return null;
        }

        $database = $tenant->database();
        $connection = $database->getTemplateConnectionName();

        return ['name' => $database->getName(), 'connection' => $connection, 'driver' => config('database.connections.'.$connection.'.driver')];
    }

    /** @param array<string, mixed> $database */
    public function validateRestoreDatabase(array $database): string
    {
        $name = $database['name'] ?? null;
        $connection = $database['connection'] ?? null;
        $driver = $database['driver'] ?? null;
        $centralDatabase = config('database.connections.'.$this->centralConnectionName().'.database');
        if (! is_string($connection) || ! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true) || config('database.connections.'.$connection.'.driver') !== $driver) {
            throw new RuntimeException('Tenant full restore requires a configured, supported database driver.');
        }

        $managerClass = config('tenancy.database.managers.'.$driver);
        if (! is_string($managerClass) || ! is_a($managerClass, TenantDatabaseManager::class, true)) {
            throw new RuntimeException('Tenant restore database manager is not configured.');
        }

        $maximumNameLength = $driver === 'pgsql' ? 63 : 64;
        if (! is_string($name) || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $name) !== 1 || strlen($name) > $maximumNameLength || ($name === $centralDatabase && $this->sameDatabaseServer($connection))) {
            throw new RuntimeException('Tenant database name must be validated before restore.');
        }

        return $driver;
    }

    private function sameDatabaseServer(string $connection): bool
    {
        if ($connection === $this->centralConnectionName()) {
            return true;
        }

        $central = config('database.connections.'.$this->centralConnectionName());
        $tenant = config('database.connections.'.$connection);
        if (! is_array($central) || ! is_array($tenant)) {
            return true;
        }

        $centralDriver = ($central['driver'] ?? null) === 'mariadb' ? 'mysql' : ($central['driver'] ?? null);
        $tenantDriver = ($tenant['driver'] ?? null) === 'mariadb' ? 'mysql' : ($tenant['driver'] ?? null);
        if ($centralDriver !== $tenantDriver) {
            return false;
        }

        $centralHost = $central['host'] ?? '127.0.0.1';
        $tenantHost = $tenant['host'] ?? '127.0.0.1';
        if (! is_string($centralHost) || ! is_string($tenantHost)) {
            return true;
        }

        $normalizeHost = static function (string $host): string {
            $host = strtolower(trim($host));

            return in_array($host, ['localhost', '::1', '[::1]'], true) ? '127.0.0.1' : $host;
        };
        $defaultPort = $centralDriver === 'pgsql' ? 5432 : 3306;

        return $normalizeHost($centralHost) === $normalizeHost($tenantHost)
            && (int) ($central['port'] ?? $defaultPort) === (int) ($tenant['port'] ?? $defaultPort);
    }

    public function ensureTenantDatabaseForRestore(object $tenant): void
    {
        $configuration = $this->describeTenantDatabase($tenant);
        if (! $tenant instanceof TenantWithDatabase || $configuration === null) {
            return;
        }
        $this->validateRestoreDatabase($configuration);
        $database = $tenant->database();
        $name = $database->getName();
        if (! is_string($name)) {
            throw new RuntimeException('Tenant database name is missing.');
        }
        $manager = $database->manager();
        if (! $manager->databaseExists($name) && ! $manager->createDatabase($tenant)) {
            throw new RuntimeException('Missing tenant database could not be created for restore.');
        }
    }

    public function runForTenant(object $tenant, Closure $callback): mixed
    {
        if (! $tenant instanceof Tenant && method_exists($tenant, 'run')) {
            return $tenant->run($callback);
        }

        if (! $tenant instanceof Tenant) {
            throw new RuntimeException('Configured tenant does not support context initialization.');
        }

        $manager = tenancy();
        $previousTenant = $manager->initialized ? $manager->tenant : null;

        try {
            $manager->initialize($tenant);

            return $callback();
        } finally {
            if ($previousTenant !== null) {
                $manager->initialize($previousTenant);
            } else {
                $manager->end();
            }
        }
    }

    private function tenantModelClass(): ?string
    {
        $model = config('tenancy.tenant_model');

        return is_string($model) && $model !== '' && class_exists($model)
            ? $model
            : null;
    }
}
