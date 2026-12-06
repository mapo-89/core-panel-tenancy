<?php

declare(strict_types=1);

namespace CorePanelTenancy\Domain\Tenancy\Actions;

use CorePanelTenancy\Support\TenantModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Stancl\Tenancy\Contracts\Tenant as TenantContract;

final class UpsertTenantSuperAdminAction
{
    public function __construct(private readonly TenantModelResolver $models) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Model $tenant, array $data): ?Authenticatable
    {
        if (! $tenant instanceof TenantContract) {
            return null;
        }

        $userModel = $this->models->userModelClass();

        try {
            tenancy()->initialize($tenant);

            if (! Schema::hasTable('users')
                || ! Schema::hasTable((string) config('permission.table_names.roles', 'roles'))
                || ! Schema::hasTable((string) config('permission.table_names.model_has_roles', 'model_has_roles'))) {
                return null;
            }

            $userColumns = Schema::getColumnListing('users');

            /** @var Model&Authenticatable $tenantUser */
            $tenantUser = $this->resolveExistingTenantSuperAdmin($tenant, $data, $userModel)
                ?? new $userModel;

            if (! method_exists($tenantUser, 'syncRoles') || ! method_exists($tenantUser, 'hasRole')) {
                return null;
            }

            $attributes = [
                'first_name' => (string) $data['first_name'],
                'last_name' => (string) $data['last_name'],
                'email' => (string) $data['email'],
                'status' => 'active',
                'email_verified_at' => $tenantUser->getAttribute('email_verified_at') ?? now(),
            ];

            if (in_array('mobile', $userColumns, true)) {
                $attributes['mobile'] = Arr::get($data, 'mobile');
            }

            if (in_array('requires_password_setup', $userColumns, true)) {
                $attributes['requires_password_setup'] = false;
            }

            $tenantUser->forceFill($attributes);

            if (filled($data['password'] ?? null)) {
                $tenantUser->setAttribute('password', Hash::make((string) $data['password']));
            } elseif (! $tenantUser->exists) {
                $tenantUser->setAttribute('password', Hash::make(Str::password(32)));
            }

            $tenantUser->getConnection()->transaction(function () use ($tenantUser): void {
                if (! $tenantUser->save()) {
                    throw new RuntimeException('Unable to persist tenant administrator.');
                }

                Role::findOrCreate('super-admin', 'web');
                $tenantUser->syncRoles(['super-admin']);

                if (! $tenantUser->refresh()->hasRole('super-admin', 'web')) {
                    throw new RuntimeException('Unable to assign the tenant administrator role.');
                }
            });

            if (! $tenant->update([
                'super_admin_user_id' => (string) $tenantUser->getAuthIdentifier(),
                'super_admin_first_name' => $tenantUser->getAttribute('first_name'),
                'super_admin_last_name' => $tenantUser->getAttribute('last_name'),
                'super_admin_email' => $tenantUser->getAttribute('email'),
                'super_admin_mobile' => $tenantUser->getAttribute('mobile'),
            ])) {
                throw new RuntimeException('Unable to persist tenant administrator metadata.');
            }

            return $tenantUser;
        } catch (QueryException|RuntimeException $exception) {
            report($exception);

            return null;
        } finally {
            tenancy()->end();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  class-string<Model&Authenticatable>  $userModel
     * @return (Model&Authenticatable)|null
     */
    private function resolveExistingTenantSuperAdmin(Model $tenant, array $data, string $userModel): ?Model
    {
        $superAdminUserId = $tenant->getAttribute('super_admin_user_id');

        if (is_string($superAdminUserId) && $superAdminUserId !== '') {
            $existingUser = $userModel::query()->find($superAdminUserId);

            if ($existingUser !== null) {
                return $existingUser;
            }
        }

        $email = Arr::get($data, 'email', $tenant->getAttribute('super_admin_email'));

        if (is_string($email) && $email !== '') {
            $existingUser = $userModel::query()->where('email', $email)->first();

            if ($existingUser !== null) {
                return $existingUser;
            }
        }

        if (method_exists($userModel, 'role')) {
            $fallbackUser = $userModel::role('super-admin')->orderBy('created_at')->first();

            if ($fallbackUser instanceof Model && $fallbackUser instanceof Authenticatable) {
                return $fallbackUser;
            }
        }

        return null;
    }
}
