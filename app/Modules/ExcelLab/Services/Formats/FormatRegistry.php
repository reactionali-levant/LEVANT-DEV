<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats;

use InvalidArgumentException;

/**
 * Maps versioned format keys (e.g. "inventory-update-v1") to FormatContract
 * instances. Bound as a singleton in ModuleServiceProvider so registrations
 * persist across the request lifecycle.
 *
 * Phase 0: no concrete formats. Phase 1: register InventoryUpdateV1.
 *
 * Tests register a NoopFormat via register() to exercise the pipeline
 * without depending on any real Excel logic.
 */
final class FormatRegistry
{
    /** @var array<string, FormatContract> */
    private array $formats = [];

    public function register(FormatContract $format): void
    {
        $this->formats[$format->key()] = $format;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->formats);
    }

    public function get(string $key): FormatContract
    {
        if (!$this->has($key)) {
            throw new InvalidArgumentException('format_unknown:' . $key);
        }
        return $this->formats[$key];
    }

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys($this->formats);
    }
}
