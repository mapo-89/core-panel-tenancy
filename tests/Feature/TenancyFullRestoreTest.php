<?php

declare(strict_types=1);

use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupRestoreService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupTenancySupport;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper;
use Stancl\Tenancy\Contracts\TenantDatabaseManager;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant;
use Stancl\Tenancy\Events\TenancyEnded;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Tenancy;
use Stancl\Tenancy\UUIDGenerator;

final class FullRestoreTestTenant extends Tenant implements TenantWithDatabase
{
    use HasDatabase;

    public function getConnectionName(): ?string
    {
        return 'sqlite';
    }
}

final class FullRestoreTestDatabaseManager implements TenantDatabaseManager
{
    public array $databases = ['tenant_beta'];

    public array $created = [];

    public function createDatabase(TenantWithDatabase $tenant): bool
    {
        $this->created[] = $tenant->database()->getName();
        $this->databases[] = $tenant->database()->getName();

        return true;
    }

    public function deleteDatabase(TenantWithDatabase $tenant): bool
    {
        throw new RuntimeException('Restore must not delete tenant databases.');
    }

    public function databaseExists(string $name): bool
    {
        return in_array($name, $this->databases, true);
    }

    public function makeConnectionConfig(array $baseConfig, string $databaseName): array
    {
        return [...$baseConfig, 'database' => $databaseName];
    }

    public function setConnection(string $connection): void {}
}

function fullRestoreFixture(string $path, bool $includeTenantDump = true, bool $withMetadata = false): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('central.dump', 'central backup fixture');
    $zip->addFromString('manifest.json', json_encode([
        'kind' => 'set', 'created_at' => now()->toIso8601String(), 'failed_tenants' => [],
        'tenants' => [
            ['id' => 'alpha', 'file' => 'tenants/alpha.dump', ...($withMetadata ? ['database' => ['name' => 'tenant_alpha', 'connection' => 'pgsql', 'driver' => 'pgsql']] : [])],
            ['id' => 'beta', 'file' => 'tenants/beta.dump', ...($withMetadata ? ['database' => ['name' => 'tenant_beta', 'connection' => 'pgsql', 'driver' => 'pgsql']] : [])],
        ],
    ], JSON_THROW_ON_ERROR));
    if ($includeTenantDump) {
        $zip->addFromString('tenants/alpha.dump', 'alpha backup fixture');
    }
    $zip->addFromString('tenants/beta.dump', 'beta backup fixture');
    $zip->close();
}

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('SQLite unavailable.');
    }
    $this->migrateScaffoldDatabase();
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_tenants_table.php')->up();
    $this->restoreDirectory = corePanelTestTemporaryPath('full-restore');
    mkdir($this->restoreDirectory);
    app()->bind(UniqueIdentifierGenerator::class, UUIDGenerator::class);
    app()->singleton(Tenancy::class);
    $this->databaseManager = new FullRestoreTestDatabaseManager;
    app()->instance(FullRestoreTestDatabaseManager::class, $this->databaseManager);
    config([
        'core-panel.administration.database_backups.path' => $this->restoreDirectory,
        'tenancy.tenant_model' => FullRestoreTestTenant::class,
        'tenancy.bootstrappers' => [DatabaseTenancyBootstrapper::class],
        'tenancy.database.central_connection' => 'pgsql',
        'tenancy.database.template_tenant_connection' => 'pgsql',
        'tenancy.database.managers.pgsql' => FullRestoreTestDatabaseManager::class,
        'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'central_test', 'host' => 'localhost', 'username' => 'test'],
    ]);
    Event::listen(TenancyInitialized::class, fn (TenancyInitialized $event) => app(DatabaseTenancyBootstrapper::class)->bootstrap($event->tenancy->tenant));
    Event::listen(TenancyEnded::class, fn () => app(DatabaseTenancyBootstrapper::class)->revert());
    foreach (['alpha', 'beta'] as $id) {
        $tenant = new FullRestoreTestTenant(['id' => $id]);
        $tenant->setInternal('db_name', 'tenant_'.$id);
        $tenant->saveQuietly();
    }
    Process::fake(['*' => Process::result()]);
});

afterEach(function (): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }
    config(['database.default' => 'sqlite']);
});

it('creates only missing tenant databases for a full restore and restores every archived database', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/complete.zip');
    app(TenancyDatabaseBackupRestoreService::class)->restore('complete.zip', 'full_set');

    expect($this->databaseManager->created)->toBe(['tenant_alpha'])
        ->and(tenancy()->initialized)->toBeFalse()
        ->and(config('database.default'))->toBe('pgsql');
    foreach (['central_test', 'tenant_alpha', 'tenant_beta'] as $database) {
        Process::assertRan(fn ($process): bool => in_array('--dbname='.$database, $process->command, true));
    }
});

it('validates all tenant payloads before restoring the central database', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/incomplete.zip', false);

    expect(fn () => app(TenancyDatabaseBackupRestoreService::class)->restore('incomplete.zip', 'full_set'))
        ->toThrow(RuntimeException::class, 'Database backup payload is missing or invalid.');
    Process::assertNothingRan();
    expect($this->databaseManager->created)->toBe([]);
});

it('returns to the central context even when a tenant callback fails', function (): void {
    $tenant = FullRestoreTestTenant::query()->findOrFail('beta');
    $support = app(TenancyDatabaseBackupTenancySupport::class);

    expect(fn () => $support->runForTenant($tenant, static function (): void {
        expect(tenancy()->initialized)->toBeTrue();
        throw new RuntimeException('Restore callback failed.');
    }))->toThrow(RuntimeException::class, 'Restore callback failed.');
    expect(tenancy()->initialized)->toBeFalse()
        ->and(config('database.default'))->toBe('pgsql');
});

it('allows a valid 64 character mysql database name during restore', function (): void {
    config([
        'database.connections.mysql' => ['driver' => 'mysql', 'database' => 'central_test'],
        'tenancy.database.managers.mysql' => FullRestoreTestDatabaseManager::class,
    ]);
    $tenant = FullRestoreTestTenant::query()->findOrFail('beta');
    $name = str_repeat('a', 64);
    $tenant->setInternal('db_connection', 'mysql');
    $tenant->setInternal('db_name', $name);

    app(TenancyDatabaseBackupTenancySupport::class)->ensureTenantDatabaseForRestore($tenant);
    expect($this->databaseManager->created)->toBe([$name]);
});

it('rejects an unreadable PostgreSQL tenant dump before any database restore starts', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/unreadable.zip');
    Process::fake(function ($process) {
        if (in_array('--file=/dev/null', $process->command, true) && str_ends_with((string) collect($process->command)->last(), '/alpha.dump')) {
            return Process::result(errorOutput: 'Unreadable archive', exitCode: 1);
        }

        return Process::result();
    });
    expect(fn () => app(TenancyDatabaseBackupRestoreService::class)->restore('unreadable.zip', 'full_set'))
        ->toThrow(RuntimeException::class, 'Unreadable archive');
    Process::assertNotRan(fn ($process): bool => collect($process->command)->contains(fn ($argument): bool => is_string($argument) && str_starts_with($argument, '--dbname=')));
    expect($this->databaseManager->created)->toBe([]);
});

it('rejects unsupported tenant configuration before restoring the central database', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/unsupported.zip');
    $tenant = FullRestoreTestTenant::query()->findOrFail('alpha');
    $tenant->setInternal('db_connection', 'unsupported');
    $tenant->saveQuietly();
    expect(fn () => app(TenancyDatabaseBackupRestoreService::class)->restore('unsupported.zip', 'full_set'))
        ->toThrow(RuntimeException::class, 'Tenant full restore requires a configured, supported database driver.');
    Process::assertNotRan(fn ($process): bool => in_array('--dbname=central_test', $process->command, true));
});

it('restores local archives above the upload limit without relaxing import checks', function (): void {
    $path = $this->restoreDirectory.'/large-local.zip';
    fullRestoreFixture($path);
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('central.sql', str_repeat('x', 8192));
    $zip->close();
    config(['core-panel.administration.database_backups.import_max_size_kb' => 1]);
    expect(fn () => app(TenancyDatabaseBackupService::class)->extractArchive('large-local.zip'))
        ->toThrow(RuntimeException::class, 'Database backup archive exceeds the configured import size limit.');

    app(TenancyDatabaseBackupRestoreService::class)->restore('large-local.zip', 'full_set');
    Process::assertRan(fn ($process): bool => in_array('--dbname=central_test', $process->command, true));
});

it('rejects a legacy full set whose tenant configuration is unavailable', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/legacy.zip');
    FullRestoreTestTenant::query()->whereKey('alpha')->delete();
    expect(fn () => app(TenancyDatabaseBackupRestoreService::class)->restore('legacy.zip', 'full_set'))
        ->toThrow(RuntimeException::class, 'Tenant restore configuration cannot be preflighted.');
    Process::assertNotRan(fn ($process): bool => in_array('--dbname=central_test', $process->command, true));
});

it('preflights database metadata from a fresh full-set backup without central tenant records', function (): void {
    fullRestoreFixture($this->restoreDirectory.'/fresh.zip', withMetadata: true);
    FullRestoreTestTenant::query()->delete();
    Process::fake(function ($process) {
        if (in_array('--dbname=central_test', $process->command, true)) {
            foreach (['alpha', 'beta'] as $id) {
                $tenant = new FullRestoreTestTenant(['id' => $id]);
                $tenant->setInternal('db_name', 'tenant_'.$id);
                $tenant->saveQuietly();
            }
        }

        return Process::result();
    });

    app(TenancyDatabaseBackupRestoreService::class)->restore('fresh.zip', 'full_set');
    expect($this->databaseManager->created)->toBe(['tenant_alpha']);
});

it('rejects a checksum mismatch before applying any database restore', function (): void {
    $path = $this->restoreDirectory.'/checksum.zip';
    fullRestoreFixture($path, withMetadata: true);
    $zip = new ZipArchive;
    $zip->open($path);
    $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest['tenants'][0]['sha256'] = hash('sha256', 'original backup content');
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $zip->close();
    expect(fn () => app(TenancyDatabaseBackupRestoreService::class)->restore('checksum.zip', 'full_set'))
        ->toThrow(RuntimeException::class, 'Database backup payload checksum verification failed.');
    Process::assertNotRan(fn ($process): bool => in_array('--dbname=central_test', $process->command, true));
});

it('permits the same database name on distinct configured servers but protects the central database', function (): void {
    config([
        'database.connections.remote_tenants' => ['driver' => 'pgsql', 'database' => 'central_test', 'host' => 'tenant-db.example.test'],
        'database.connections.central_alias' => ['driver' => 'pgsql', 'database' => 'central_test', 'host' => '127.0.0.1', 'port' => 5432],
    ]);
    $support = app(TenancyDatabaseBackupTenancySupport::class);
    expect($support->validateRestoreDatabase(['name' => 'central_test', 'connection' => 'remote_tenants', 'driver' => 'pgsql']))->toBe('pgsql');
    expect(fn () => $support->validateRestoreDatabase(['name' => 'central_test', 'connection' => 'central_alias', 'driver' => 'pgsql']))
        ->toThrow(RuntimeException::class, 'Tenant database name must be validated before restore.');
});
