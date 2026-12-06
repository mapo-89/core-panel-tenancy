<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Administration\DatabaseBackups;

use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupRestoreService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

final readonly class TenancyDatabaseBackupRestoreService
{
    public function __construct(
        private DatabaseBackupRestoreService $coreRestoreService,
        private TenancyDatabaseBackupService $backups,
        private TenancyDatabaseBackupTenancySupport $tenancy,
    ) {}

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    public function expandTablesWithDependencies(array $tables): array
    {
        return $this->coreRestoreService->expandTablesWithDependencies($tables);
    }

    /**
     * @return list<string>
     */
    public function supportedModes(): array
    {
        return $this->coreRestoreService->supportedModes();
    }

    public function supportsRestore(): bool
    {
        return $this->coreRestoreService->supportsRestore();
    }

    public function supportsSelectiveRestore(): bool
    {
        return $this->coreRestoreService->supportsSelectiveRestore();
    }

    /**
     * @return list<array{dependencies: list<string>, label: string, value: string}>
     */
    public function tableOptions(): array
    {
        return $this->coreRestoreService->tableOptions();
    }

    /**
     * @return list<array{dependencies: list<string>, label: string, value: string}>
     */
    public function tenantTableOptions(): array
    {
        if (! $this->supportsSelectiveRestore()) {
            return [];
        }

        $tenant = $this->tenancy->tenants()->first();

        if (! is_object($tenant)) {
            return [];
        }

        return $this->tenancy->runForTenant(
            $tenant,
            fn (): array => $this->coreRestoreService->tableOptions(),
        );
    }

    /**
     * @param  list<string>  $tables
     */
    public function restore(string $backup, string $mode, array $tables = []): void
    {
        $descriptor = $this->backups->find($backup);

        if ($descriptor instanceof TenancyDatabaseBackupFile && $descriptor->kind === 'set' && $mode === 'full_set' && $descriptor->failedTenantsCount > 0) {
            throw new RuntimeException('An incomplete backup set cannot be restored as a full set.');
        }

        if (! $descriptor instanceof TenancyDatabaseBackupFile || $descriptor->kind !== 'set') {
            $this->coreRestoreService->restore($backup, $mode, $tables);

            return;
        }

        $archive = $this->backups->extractArchive($backup, forRestore: true);

        try {
            if ($mode === 'central_only') {
                $this->restoreConnection($archive->payloadPath('central.dump'), $this->tenancy->centralConnectionName());

                return;
            }

            if ($mode === 'central_tables') {
                $this->restoreCentralTablesFromArchive($archive, $tables);

                return;
            }

            if ($mode === 'single_tenant') {
                $tenantId = $tables[0] ?? null;

                if (! is_string($tenantId) || $tenantId === '') {
                    throw new RuntimeException('A tenant must be selected for tenant restore.');
                }

                $this->restoreTenantFromArchive($archive, $tenantId);

                return;
            }

            if ($mode === 'tenant_tables') {
                $tenantId = $tables[0] ?? null;

                if (! is_string($tenantId) || $tenantId === '') {
                    throw new RuntimeException('A tenant must be selected for partial tenant restore.');
                }

                $this->restoreTenantTablesFromArchive($archive, $tenantId, array_slice($tables, 1));

                return;
            }

            if ($mode === 'full_set') {
                $tenantIds = $archive->validateTenantPayloads();
                $this->preflightFullSet($archive, $tenantIds);
                $this->restoreConnection($archive->payloadPath('central.dump'), $this->tenancy->centralConnectionName());

                foreach ($tenantIds as $tenantId) {
                    $this->restoreTenantFromArchive($archive, $tenantId);
                }

                return;
            }

            throw new RuntimeException('Unsupported restore mode.');
        } finally {
            $this->backups->cleanupExtractedArchive($archive);
        }
    }

    /** @param list<string> $tenantIds */
    private function preflightFullSet(TenancyDatabaseBackupArchive $archive, array $tenantIds): void
    {
        $centralDriver = config('database.connections.'.$this->tenancy->centralConnectionName().'.driver');
        if (! is_string($centralDriver)) {
            throw new RuntimeException('Central database driver is not configured.');
        }
        $this->preflightDump($archive->payloadPath('central.dump'), $centralDriver, data_get($archive->manifest, 'central.sha256'));

        foreach ($tenantIds as $tenantId) {
            $entry = collect((array) ($archive->manifest['tenants'] ?? []))
                ->first(fn (array $entry): bool => ($entry['id'] ?? null) === $tenantId);
            if (! is_array($entry) || ! is_string($entry['file'] ?? null)) {
                throw new RuntimeException('Tenant backup metadata is missing.');
            }
            $database = $entry['database'] ?? null;
            if (! is_array($database)) {
                $tenant = $this->tenancy->findTenant($tenantId);
                $database = $tenant !== null ? $this->tenancy->describeTenantDatabase($tenant) : null;
            }
            if (! is_array($database)) {
                throw new RuntimeException('Tenant restore configuration cannot be preflighted. Restore the central database separately before restoring legacy tenant backups.');
            }
            $driver = $this->tenancy->validateRestoreDatabase($database);
            $this->preflightDump($archive->payloadPath($entry['file']), $driver, $entry['sha256'] ?? null);
        }
    }

    private function preflightDump(string $path, string $driver, mixed $expectedChecksum): void
    {
        if (File::size($path) <= 0) {
            throw new RuntimeException('Database backup payload is empty.');
        }
        if ($expectedChecksum !== null) {
            $actualChecksum = hash_file('sha256', $path);
            if (! is_string($expectedChecksum) || $actualChecksum === false || ! hash_equals($expectedChecksum, $actualChecksum)) {
                throw new RuntimeException('Database backup payload checksum verification failed.');
            }
        }
        if ($driver === 'pgsql') {
            $this->runCommand([
                'pg_restore',
                '--no-owner',
                '--no-acl',
                '--file='.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'),
                $path,
            ], []);

            return;
        }
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Database backup payload uses an unsupported restore driver.');
        }
        if ($expectedChecksum === null) {
            throw new RuntimeException('Legacy SQL backup integrity cannot be preflighted. Restore the central database and tenants separately.');
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Database backup SQL payload cannot be opened.');
        }
        try {
            $hasContent = false;
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Database backup SQL payload cannot be read.');
                }
                $hasContent = $hasContent || trim($chunk) !== '';
            }
        } finally {
            fclose($stream);
        }
        if (! $hasContent) {
            throw new RuntimeException('Database backup SQL payload is empty.');
        }
    }

    private function restoreTenantFromArchive(TenancyDatabaseBackupArchive $archive, string $tenantId): void
    {
        $tenant = $this->tenancy->findTenant($tenantId);

        if (! is_object($tenant)) {
            throw new RuntimeException("Tenant [{$tenantId}] could not be found for restore.");
        }

        $tenantEntry = collect((array) ($archive->manifest['tenants'] ?? []))
            ->first(fn (array $entry): bool => (string) ($entry['id'] ?? '') === $tenantId);

        if (! is_array($tenantEntry) || ! is_string($tenantEntry['file'] ?? null)) {
            throw new RuntimeException("Tenant backup payload for [{$tenantId}] is missing.");
        }

        $payload = $archive->payloadPath($tenantEntry['file']);
        $this->tenancy->ensureTenantDatabaseForRestore($tenant);

        $this->tenancy->runForTenant($tenant, function () use ($payload): void {
            $this->restoreConnection($payload, 'tenant');
        });
    }

    /**
     * @param  list<string>  $tables
     */
    private function restoreTenantTablesFromArchive(TenancyDatabaseBackupArchive $archive, string $tenantId, array $tables): void
    {
        if (! $this->supportsSelectiveRestore()) {
            throw new RuntimeException('Partial restore is currently only available for PostgreSQL backups.');
        }

        if ($tables === []) {
            throw new RuntimeException('At least one table must be selected for partial tenant restore.');
        }

        $tenant = $this->tenancy->findTenant($tenantId);

        if (! is_object($tenant)) {
            throw new RuntimeException("Tenant [{$tenantId}] could not be found for restore.");
        }

        $tenantEntry = collect((array) ($archive->manifest['tenants'] ?? []))
            ->first(fn (array $entry): bool => (string) ($entry['id'] ?? '') === $tenantId);

        if (! is_array($tenantEntry) || ! is_string($tenantEntry['file'] ?? null)) {
            throw new RuntimeException("Tenant backup payload for [{$tenantId}] is missing.");
        }

        $temporaryBackupName = 'core-panel-tenant-set-'.bin2hex(random_bytes(8)).'.dump';
        $temporaryBackupPath = $this->backups->ensureDirectoryExists().DIRECTORY_SEPARATOR.$temporaryBackupName;

        if (! File::copy($archive->payloadPath($tenantEntry['file']), $temporaryBackupPath)) {
            throw new RuntimeException('Tenant backup payload could not be staged.');
        }

        try {
            $this->tenancy->runForTenant($tenant, function () use ($temporaryBackupName, $tables): void {
                $this->coreRestoreService->restore($temporaryBackupName, 'tables', $tables);
            });
        } finally {
            File::delete($temporaryBackupPath);
        }
    }

    /**
     * @param  list<string>  $tables
     */
    private function restoreCentralTablesFromArchive(TenancyDatabaseBackupArchive $archive, array $tables): void
    {
        if (! $this->supportsSelectiveRestore()) {
            throw new RuntimeException('Partial restore is currently only available for PostgreSQL backups.');
        }

        if ($tables === []) {
            throw new RuntimeException('At least one table must be selected for partial restore.');
        }

        $temporaryBackupName = 'core-panel-central-set-'.bin2hex(random_bytes(8)).'.dump';
        $temporaryBackupPath = $this->backups->ensureDirectoryExists().DIRECTORY_SEPARATOR.$temporaryBackupName;

        File::copy($archive->payloadPath('central.dump'), $temporaryBackupPath);

        try {
            $this->coreRestoreService->restore($temporaryBackupName, 'tables', $tables);
        } finally {
            File::delete($temporaryBackupPath);
        }
    }

    private function restoreConnection(string $path, string $connectionName): void
    {
        $connection = config('database.connections.'.$connectionName);

        if (! is_array($connection)) {
            throw new RuntimeException('Database connection is not configured.');
        }

        $driver = (string) ($connection['driver'] ?? '');

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->runCommand([
                'mysql',
                '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
                '--port='.(string) ($connection['port'] ?? '3306'),
                '--user='.(string) ($connection['username'] ?? ''),
                '--database='.(string) ($connection['database'] ?? ''),
                '--execute=source '.$path,
            ], ['MYSQL_PWD' => (string) ($connection['password'] ?? '')]);

            return;
        }

        if ($driver !== 'pgsql') {
            throw new RuntimeException('Tenant backup restore currently supports pgsql and mysql connections only.');
        }

        $this->runCommand([
            'pg_restore',
            '--clean',
            '--if-exists',
            '--exit-on-error',
            '--no-owner',
            '--no-acl',
            '--single-transaction',
            '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
            '--port='.(string) ($connection['port'] ?? '5432'),
            '--username='.(string) ($connection['username'] ?? ''),
            '--dbname='.(string) ($connection['database'] ?? ''),
            $path,
        ], ['PGPASSWORD' => (string) ($connection['password'] ?? '')]);
    }

    /**
     * @param  array<string, string>  $env
     * @param  list<string>  $command
     */
    private function runCommand(array $command, array $env): void
    {
        $result = Process::timeout((int) config('core-panel.administration.database_backups.restore_timeout', 900))
            ->env($env)
            ->run($command);

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'Database restore failed.');
        }
    }
}
