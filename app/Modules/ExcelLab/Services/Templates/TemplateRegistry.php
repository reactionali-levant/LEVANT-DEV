<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

use InvalidArgumentException;

/**
 * In-memory TemplateDefinition registry.
 *
 * Templates are PHP classes — there is no DB-driven template store.
 * Tools that need a template instantiate it (or pull it from this
 * registry) at boot time, in code, via TemplateRegistry::register().
 *
 * Singleton-bound in ModuleServiceProvider::register(); per-tool
 * registration happens there too.
 */
final class TemplateRegistry
{
    /** @var array<string, TemplateDefinition> */
    private array $templates = [];

    public function register(TemplateDefinition $template): void
    {
        $this->templates[$template->key()] = $template;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->templates);
    }

    public function get(string $key): TemplateDefinition
    {
        if (!$this->has($key)) {
            throw new InvalidArgumentException('template_unknown:' . $key);
        }
        return $this->templates[$key];
    }

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_keys($this->templates);
    }

    /** @return array<int, TemplateDefinition> */
    public function all(): array
    {
        return array_values($this->templates);
    }
}
