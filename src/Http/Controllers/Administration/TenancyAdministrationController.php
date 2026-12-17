<?php

declare(strict_types=1);

namespace CorePanelTenancy\Http\Controllers\Administration;

use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupCloudBackupService;
use CorePanel\Support\Administration\DatabaseBackups\DatabaseBackupFile;
use CorePanel\Support\Administration\SystemUpdates\ApplicationHealthUrl;
use CorePanel\Support\Administration\SystemUpdates\SystemUpdaterClient;
use CorePanel\Support\Administration\SystemUpdates\SystemUpdateSettingsPayload;
use CorePanel\Support\Permissions\PermissionService;
use CorePanel\Support\TableBuilder\PageSize;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupFile;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupRestoreService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupService;
use CorePanelTenancy\Support\Administration\DatabaseBackups\TenancyDatabaseBackupSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

final class TenancyAdministrationController extends Controller
{
    public function __construct(
        private readonly DatabaseBackupCloudBackupService $cloudBackups,
        private readonly TenancyDatabaseBackupRestoreService $backupRestoreService,
        private readonly TenancyDatabaseBackupSettings $backupSettings,
        private readonly TenancyDatabaseBackupService $backups,
        private readonly ApplicationHealthUrl $healthUrl,
        private readonly PermissionService $permissions,
        private readonly SystemUpdaterClient $systemUpdater,
        private readonly SystemUpdateSettingsPayload $systemUpdateSettingsPayload,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $databaseBackupsTab = $this->databaseBackupsTab($request);
        $horizonTab = $this->horizonTab($request);
        $systemUpdatesTab = $this->systemUpdatesTab($request);
        abort_unless($databaseBackupsTab !== null || $horizonTab !== null || $systemUpdatesTab !== null, 403);

        $availableTabs = collect([
            'database-backups' => $databaseBackupsTab,
            'horizon' => $horizonTab,
            'system-updates' => $systemUpdatesTab,
        ])->filter();

        $requestedTab = (string) $request->query('tab', '');
        $activeTab = $availableTabs->has($requestedTab)
            ? $requestedTab
            : (string) $availableTabs->keys()->first();

        return Inertia::render('Admin/Administration/Index', [
            'activeTab' => $activeTab,
            'databaseBackupsTab' => $databaseBackupsTab,
            'horizonTab' => $horizonTab,
            'systemUpdatesTab' => $systemUpdatesTab,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function databaseBackupsTab(Request $request): ?array
    {
        $user = $request->user();

        if (tenancy()->initialized || $request->routeIs('tenant.core-panel.*') || $user === null || ! $this->backups->enabled() || ! $this->permissions->canAccessDatabaseBackups($user)) {
            return null;
        }

        $canDownload = $this->permissions->userHas($user, 'database-backups.view');
        $canRestore = $this->permissions->userHas($user, 'database-backups.restore')
            && $this->backupRestoreService->supportsRestore();
        $canUpdateBackupSettings = $this->canManageDatabaseBackupSettings($user);

        return [
            ...$this->buildBackupsTable($request, $this->backups->list(), $canDownload || $canRestore),
            'backupScopes' => $this->backups->availableBackupScopes(),
            ...($canDownload || $canUpdateBackupSettings ? ['cloudBackup' => $this->cloudBackups->status()] : []),
            'routes' => [
                'destroy' => route('core-panel.database-backups.destroy', ['backup' => '__BACKUP__'], absolute: false),
                'download' => $canDownload
                    ? route('core-panel.database-backups.download', ['backup' => '__BACKUP__'], absolute: false)
                    : null,
                'downloadSql' => $canDownload
                    ? route('core-panel.database-backups.download-sql', ['backup' => '__BACKUP__'], absolute: false)
                    : null,
                'emergencyKit' => $canUpdateBackupSettings
                    ? route('core-panel.database-backups.emergency-kit', absolute: false)
                    : null,
                'import' => route('core-panel.database-backups.import', absolute: false),
                'restore' => $canRestore
                    ? route('core-panel.database-backups.restore', ['backup' => '__BACKUP__'], absolute: false)
                    : null,
                'restoreStatus' => $canRestore
                    ? route('core-panel.database-backups.restore.status', ['restoreId' => '__RESTORE__'], absolute: false)
                    : null,
                'settings' => $canUpdateBackupSettings
                    ? route('core-panel.database-backups.settings.update', absolute: false)
                    : null,
                'store' => route('core-panel.database-backups.store', absolute: false),
            ],
            'settings' => $this->databaseBackupSettingsPayload($canUpdateBackupSettings),
            'tableOptions' => [
                'central' => $canRestore ? $this->backupRestoreService->tableOptions() : [],
                'tenant' => $canRestore ? $this->backupRestoreService->tenantTableOptions() : [],
            ],
        ];
    }

    /**
     * @param  Collection<int, DatabaseBackupFile|TenancyDatabaseBackupFile>  $backups
     * @return array{backups: array<int, array<string, mixed>>, backupsTable: array<string, mixed>, summary: array<string, mixed>}
     */
    private function buildBackupsTable(Request $request, Collection $backups, bool $includeRestoreDetails): array
    {
        $defaultColumns = ['name', 'content_scope', 'storage_locations', 'encrypted', 'source', 'created_at', 'size'];
        $search = trim((string) $request->query('search', ''));
        $contentScope = $this->contentScopeFilter($request);
        $source = $this->sourceFilter($request);
        $sort = $this->sort($request);

        $filteredBackups = $backups
            ->when($search !== '', fn (Collection $items): Collection => $items->filter(
                fn (object $backup): bool => str_contains(Str::lower((string) $backup->name), Str::lower($search))
                    || str_contains(Str::lower((string) $backup->source()), Str::lower($search)),
            ))
            ->when($contentScope !== '', fn (Collection $items): Collection => $items->filter(
                fn (object $backup): bool => ($contentScope === 'full_set')
                    ? (bool) data_get($backup, 'containsTenants', false)
                    : ! (bool) data_get($backup, 'containsTenants', false),
            ))
            ->when($source !== '', fn (Collection $items): Collection => $items->filter(
                fn (object $backup): bool => $backup->source() === $source,
            ));

        $sortedBackups = $filteredBackups
            ->sortBy(
                fn (object $backup): int|string => $this->sortValue($backup, $sort),
                SORT_REGULAR,
                str_starts_with($sort, '-'),
            )
            ->values();

        $total = $sortedBackups->count();
        $perPage = PageSize::resolve($request->query('per_page'), 10, total: $total);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($lastPage, $request->integer('page', 1)));
        $pageBackups = $sortedBackups->forPage($page, $perPage)->values();
        $formatBackup = static function (DatabaseBackupFile|TenancyDatabaseBackupFile $backup) use ($includeRestoreDetails): array {
            $data = $backup->toArray();
            if (! $includeRestoreDetails) {
                unset($data['restore_scopes'], $data['tenant_options']);
            }

            return $data;
        };
        $latest = $backups->first();

        return [
            'backups' => $pageBackups->map($formatBackup)->all(),
            'backupsTable' => [
                'pagination' => [
                    'from' => $total === 0 ? null : (($page - 1) * $perPage) + 1,
                    'lastPage' => $lastPage,
                    'page' => $page,
                    'perPage' => $perPage,
                    ...PageSize::state($request->query('per_page'), $total),
                    'to' => $total === 0 ? null : min($page * $perPage, $total),
                    'total' => $total,
                ],
                'state' => [
                    'filters' => [
                        'content_scope' => $contentScope,
                        'source' => $source,
                    ],
                    'search' => $search,
                    'sort' => $sort,
                    'visibleColumns' => $this->visibleColumns($request, $defaultColumns),
                ],
            ],
            'summary' => [
                'count' => $backups->count(),
                'latest' => $latest === null ? null : $formatBackup($latest),
                'total_size' => $backups->sum(fn (object $backup): int => (int) $backup->size),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseBackupSettingsPayload(bool $includeEncryptionCode): array
    {
        $settings = $this->backupSettings->toArray();

        if (! $includeEncryptionCode) {
            $settings['encryption_code'] = '';
        }

        return $settings;
    }

    private function canManageDatabaseBackupSettings(Authenticatable $user): bool
    {
        return $user->can('database-backups.update')
            && $this->permissions->userHasAssignedPermission($user, 'database-backups.update');
    }

    private function sourceFilter(Request $request): string
    {
        $source = (string) $request->input('filter.source', '');

        return in_array($source, ['automatic', 'custom', 'imported', 'manual'], true)
            ? $source
            : '';
    }

    private function contentScopeFilter(Request $request): string
    {
        $scope = (string) $request->input('filter.content_scope', '');

        return in_array($scope, ['central_only', 'full_set'], true)
            ? $scope
            : '';
    }

    private function sort(Request $request): string
    {
        $sort = (string) $request->query('sort', '-created_at');
        $field = ltrim($sort, '-');

        if (! in_array($field, ['created_at', 'encrypted', 'name', 'size', 'source'], true)) {
            return '-created_at';
        }

        return str_starts_with($sort, '-') ? "-{$field}" : $field;
    }

    private function sortValue(object $backup, string $sort): int|string
    {
        return match (ltrim($sort, '-')) {
            'name' => Str::lower((string) $backup->name),
            'encrypted' => (int) $backup->encrypted,
            'size' => (int) $backup->size,
            'source' => (string) $backup->source(),
            default => $backup->createdAt->getTimestamp(),
        };
    }

    /**
     * @param  array<int, string>  $fallback
     * @return array<int, string>
     */
    private function visibleColumns(Request $request, array $fallback): array
    {
        $columns = (string) $request->query('columns', '');

        if ($columns === '') {
            return $fallback;
        }

        $visibleColumns = collect(explode(',', $columns))
            ->filter(fn (string $column): bool => in_array($column, $fallback, true))
            ->values()
            ->all();

        return $visibleColumns === [] ? $fallback : $visibleColumns;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function systemUpdatesTab(Request $request): ?array
    {
        $user = $request->user();

        if (tenancy()->initialized || $request->routeIs('tenant.core-panel.*') || $user === null || ! $this->systemUpdater->enabled() || ! $this->permissions->userHas($user, 'system-updates.view')) {
            return null;
        }

        return [
            'automatic' => $this->systemUpdateSettingsPayload->forUser($user),
            'forceUpdateEnabled' => $this->systemUpdater->forceUpdateEnabled(),
            'logs' => $this->systemUpdater->safeLogs(),
            'routes' => [
                'check' => route('core-panel.system-updates.check'),
                'health' => $this->healthUrl->resolve(),
                'status' => route('core-panel.system-updates.status'),
                'update' => route('core-panel.system-updates.update'),
            ],
            'status' => $this->systemUpdater->safeStatus(),
        ];
    }

    /**
     * @return array{url: string}|null
     */
    private function horizonTab(Request $request): ?array
    {
        $user = $request->user();

        if (
            $user === null
            || ! (bool) config('core-panel.horizon.enabled', true)
            || ! $this->permissions->userHas($user, 'horizon.view')
            || ! Gate::forUser($user)->allows('viewHorizon')
            || ! $this->horizonIsRunning()
        ) {
            return null;
        }

        return [
            'url' => '/'.ltrim((string) config('horizon.path', 'horizon'), '/'),
        ];
    }

    private function horizonIsRunning(): bool
    {
        if (! app()->bound(MasterSupervisorRepository::class)) {
            return false;
        }

        try {
            $masters = app(MasterSupervisorRepository::class)->all();
        } catch (Throwable) {
            return false;
        }

        return collect($masters)->contains(
            static fn (mixed $master): bool => ($master->status ?? null) === 'running',
        );
    }
}
