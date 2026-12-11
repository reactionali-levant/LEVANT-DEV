<?php

declare(strict_types=1);

namespace App\Platform\Modules;

/**
 * Contract every internal-tools module exposes to the Platform layer.
 *
 * A module declares its identity, the permissions it owns, and the file
 * paths the Platform should auto-discover (routes, migrations, views).
 * The Platform never reaches into a module's internals — it only reads
 * what the manifest exposes.
 */
interface ModuleManifest
{
    /**
     * Stable machine name. Used as a permission prefix and audit `module`
     * column. Lower-case, dot-free, ASCII.
     */
    public function key(): string;

    /**
     * Display name. Wrapped in __() at the call-site so callers can
     * translate it.
     */
    public function name(): string;

    /**
     * Permission identifiers this module owns, e.g.:
     *   ['starlink.code.request', 'starlink.aliases.manage', …]
     *
     * Returned as a list — no descriptions yet (added in Phase 4 RBAC).
     *
     * @return array<int, string>
     */
    public function permissions(): array;

    /**
     * Absolute path to the module's web routes file, or null if none.
     */
    public function webRoutesPath(): ?string;

    /**
     * Absolute path to the module's API routes file, or null if none.
     */
    public function apiRoutesPath(): ?string;

    /**
     * Absolute path to the module's migrations directory, or null.
     */
    public function migrationsPath(): ?string;

    /**
     * Absolute path to the module's Blade views directory, or null.
     * Views are namespaced under the module key (e.g. `starlink::dashboard`).
     */
    public function viewsPath(): ?string;
}
