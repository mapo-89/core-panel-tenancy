<?php

declare(strict_types=1);

namespace CorePanelTenancy\Support\Administration\DatabaseBackups;

use RuntimeException;

final readonly class TenancyDatabaseBackupArchive
{
    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public string $directory,
        public array $manifest,
    ) {}

    public function payloadPath(string $name): string
    {
        $directory = realpath($this->directory);
        $path = realpath($this->directory.DIRECTORY_SEPARATOR.$name);

        if ($directory === false || $path === false || ! str_starts_with($path, $directory.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw new RuntimeException('Database backup payload is missing or invalid.');
        }

        return $path;
    }

    /** @return list<string> */
    public function validateTenantPayloads(): array
    {
        if ((array) ($this->manifest['failed_tenants'] ?? []) !== []) {
            throw new RuntimeException('An incomplete backup set cannot be restored as a full set.');
        }

        $ids = [];
        foreach ((array) ($this->manifest['tenants'] ?? []) as $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null) || $entry['id'] === '' || ! is_string($entry['file'] ?? null) || in_array($entry['id'], $ids, true)) {
                throw new RuntimeException('Database backup contains invalid tenant metadata.');
            }

            $this->payloadPath($entry['file']);
            $ids[] = $entry['id'];
        }

        return $ids;
    }
}
