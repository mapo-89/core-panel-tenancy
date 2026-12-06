<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Notifications;

use CorePanel\Support\Notifications\PendingNotificationRecovery;
use CorePanelTenancy\Support\TenantModelResolver;
use Stancl\Tenancy\Database\DatabaseManager;
use Stancl\Tenancy\Tenancy;
use Throwable;

final class TenantPendingNotificationRecovery extends PendingNotificationRecovery
{
    public function __construct(private readonly TenantModelResolver $models, private readonly Tenancy $tenancy) {}

    public function recover(): bool
    {
        if ($this->tenancy->initialized) {
            return parent::recover();
        }

        try {
            $successful = parent::recover();
        } catch (Throwable $exception) {
            report($exception);
            $successful = false;
        }

        $model = $this->models->tenantModelClass();
        $instance = new $model;
        if (! $instance->getConnection()->getSchemaBuilder()->hasTable($instance->getTable())) {
            return $successful;
        }

        foreach ($model::query()->lazyById(100) as $tenant) {
            try {
                $this->tenancy->initialize($tenant);
                if (! parent::recover()) {
                    $successful = false;
                }
            } catch (Throwable $exception) {
                report($exception);
                $successful = false;
            } finally {
                $this->tenancy->end();
                if (config('database.default') !== config('tenancy.database.central_connection')) {
                    app(DatabaseManager::class)->reconnectToCentral();
                }
            }
        }

        return $successful;
    }
}
