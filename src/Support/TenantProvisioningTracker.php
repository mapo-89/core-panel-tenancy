<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support;

use RuntimeException;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Events\DatabaseCreated;

final class TenantProvisioningTracker
{
    private ?string $tenantId = null;

    private ?TenantWithDatabase $createdDatabase = null;

    public function begin(string $tenantId): void
    {
        $this->tenantId = $tenantId;
        $this->createdDatabase = null;
    }

    public function record(DatabaseCreated $event): void
    {
        if ($event->tenant instanceof TenantWithDatabase && (string) $event->tenant->getTenantKey() === $this->tenantId) {
            $this->createdDatabase = $event->tenant;
        }
    }

    public function removeCreatedDatabase(): void
    {
        $tenant = $this->createdDatabase;

        if ($tenant === null) {
            return;
        }

        $database = $tenant->database();
        $name = $database->getName();
        $manager = $database->manager();

        if (is_string($name) && $name !== '' && $manager->databaseExists($name) && ! $manager->deleteDatabase($tenant)) {
            throw new RuntimeException('Unable to remove newly created tenant database.');
        }
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->createdDatabase = null;
    }
}
