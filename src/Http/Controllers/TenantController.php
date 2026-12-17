<?php

declare(strict_types=1);

namespace CorePanelTenancy\Http\Controllers;

use CorePanel\Support\Users\UserModelManager;
use CorePanelTenancy\Domain\Tenancy\Actions\DeleteTenantAction;
use CorePanelTenancy\Domain\Tenancy\Actions\ProvisionTenantAction;
use CorePanelTenancy\Domain\Tenancy\Actions\UpdateTenantAction;
use CorePanelTenancy\Domain\Tenancy\Actions\UpsertTenantSuperAdminAction;
use CorePanelTenancy\Http\Requests\StoreTenantRequest;
use CorePanelTenancy\Http\Requests\UpdateTenantRequest;
use CorePanelTenancy\Http\Resources\TenantResource;
use CorePanelTenancy\Support\TenantModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class TenantController extends Controller
{
    public function __construct(
        private TenantModelResolver $models,
        private UserModelManager $users,
    ) {}

    public function index(): RedirectResponse|Response
    {
        Gate::authorize('viewAny', $this->models->tenantModelClass());

        if ($this->canViewUserDirectory()) {
            return redirect()->route('core-panel.users.index', ['tab' => 'tenants']);
        }

        return Inertia::render('Admin/Tenants/Index', [
            'tenantRecords' => $this->tenantRecords(),
        ]);
    }

    public function dtApi(): JsonResponse
    {
        Gate::authorize('viewAny', $this->models->tenantModelClass());

        return response()->json(['tenants' => $this->tenantRecords()]);
    }

    /** @return array<int, mixed> */
    private function tenantRecords(): array
    {
        $tenantModel = $this->models->tenantModelClass();
        $tenants = $tenantModel::query()
            ->with('domains')
            ->withCount('domains')
            ->orderBy('id')
            ->get()
            ->filter(static fn (Model $tenant): bool => Gate::allows('view', $tenant))
            ->values();

        return TenantResource::collection($tenants)->resolve();
    }

    public function store(
        StoreTenantRequest $request,
        ProvisionTenantAction $action,
        UpsertTenantSuperAdminAction $upsertTenantSuperAdmin,
    ): RedirectResponse {
        $tenantModel = $this->models->tenantModelClass();
        Gate::authorize('create', $tenantModel);

        $action->execute(
            domains: $request->domains()->all(),
            tenantId: $request->resolvedTenantId(),
            databaseName: $request->databaseName(),
            data: $request->tenantData(),
            initialize: function (Model $tenant) use ($upsertTenantSuperAdmin, $request): void {
                if ($upsertTenantSuperAdmin->execute($tenant, $request->tenantSuperAdminData()) === null) {
                    throw ValidationException::withMessages([
                        'super_admin_email' => __('core-panel-tenancy::page-tenants.provisioning_failed'),
                    ]);
                }
            },
        );

        return $this->managementRedirect()
            ->with('status', __('core-panel-tenancy::page-tenants.created'));
    }

    public function edit(string $tenant): Response
    {
        $record = $this->findTenantOrFail($tenant);
        Gate::authorize('update', $record);

        return Inertia::render('Admin/Tenants/Edit', [
            'tenant' => (new TenantResource($record->load('domains')->loadCount('domains')))->resolve(),
            'returnUrl' => route($this->managementRoute(), absolute: false),
        ]);
    }

    public function data(string $tenant): JsonResponse
    {
        $record = $this->findTenantOrFail($tenant);
        Gate::authorize('view', $record);

        return response()->json([
            'tenant' => (new TenantResource($record->load('domains')->loadCount('domains')))->resolve(),
        ]);
    }

    public function update(
        string $tenant,
        UpdateTenantRequest $request,
        UpdateTenantAction $action,
        UpsertTenantSuperAdminAction $upsertTenantSuperAdmin,
    ): RedirectResponse {
        $record = $this->findTenantOrFail($tenant);
        Gate::authorize('update', $record);

        $action->execute(
            tenant: $record,
            domains: $request->domains()->all(),
            data: $request->tenantData(),
        );

        if ($request->shouldManageTenantSuperAdmin() && $upsertTenantSuperAdmin->execute($record->fresh(['domains']), $request->tenantSuperAdminData()) === null) {
            throw ValidationException::withMessages([
                'super_admin_email' => __('core-panel-tenancy::page-tenants.provisioning_failed'),
            ]);
        }

        return $this->managementRedirect()
            ->with('status', __('core-panel-tenancy::page-tenants.updated'));
    }

    public function destroy(string $tenant, DeleteTenantAction $action): RedirectResponse
    {
        $record = $this->findTenantOrFail($tenant);
        Gate::authorize('delete', $record);

        $action->execute($record);

        return $this->managementRedirect()
            ->with('status', __('core-panel-tenancy::page-tenants.deleted'));
    }

    private function managementRedirect(): RedirectResponse
    {
        return to_route($this->managementRoute());
    }

    private function managementRoute(): string
    {
        if (Gate::allows('viewAny', $this->models->tenantModelClass())) {
            return 'tenants.index';
        }

        return $this->canViewUserDirectory() ? 'core-panel.users.index' : 'core-panel.dashboard';
    }

    private function canViewUserDirectory(): bool
    {
        return Gate::allows('users.view') && Gate::allows('viewAny', $this->users->modelClass());
    }

    private function findTenantOrFail(string $tenant): object
    {
        $tenantModel = $this->models->tenantModelClass();

        return $tenantModel::query()
            ->with('domains')
            ->findOrFail($tenant);
    }
}
