<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Install;

use CorePanel\Support\Migrations\HostMigrationRunner;
use Illuminate\Console\Command;

final readonly class TenancyUpdateMigrationRunner
{
    public function __construct(private HostMigrationRunner $hostMigrations) {}

    public function run(Command $command): int
    {
        $this->hostMigrations->run($command);

        return $command->call('tenants:migrate', [
            '--force' => true,
            '--no-interaction' => true,
        ]);
    }
}
