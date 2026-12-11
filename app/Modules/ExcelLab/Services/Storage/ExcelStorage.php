<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Storage;

/**
 * Single, audited path-resolution gateway for every file operation in
 * Excel Lab. Mirrors the shape of
 * App\Platform\Extensions\ExtensionRegistry::resolveRelativeDownloadPath()
 * so reviewers see the same defence pattern in both places.
 *
 * Defences applied to every relative path before it is returned:
 *   1. Absolute paths and Windows drive letters refused.
 *   2. Any segment containing `..` refused.
 *   3. Extension validated against a per-kind allow-list.
 *   4. realpath() must resolve to an existing file (when expectExists)
 *      AND must sit under storage/app/private/excel-lab/.
 *
 * The job UUID is regex-checked before being composed into a path so a
 * caller cannot smuggle traversal through the only user-influenced
 * segment.
 *
 * Pure callers should use:
 *   - rootRealpath()                      → the allow-listed base directory
 *   - jobDirectoryRelative($uuid, $kind)  → "excel-lab/<uuid>/<kind>"
 *   - resolveExisting($relative, $kind)   → absolute path or null
 *   - validateUuid($uuid)                 → bool
 */
final class ExcelStorage
{
    public const KIND_INPUT     = 'input';
    public const KIND_REFERENCE = 'reference';
    public const KIND_OUTPUT    = 'output';
    public const KIND_PREVIEW   = 'preview';
    public const KIND_REPORT    = 'report';

    private const UUID_REGEX = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function rootRelative(): string
    {
        return (string) config('excel_lab.storage.root_relative', 'excel-lab');
    }

    /**
     * Absolute path of the allow-listed root, or null if the directory
     * does not yet exist (caller should create it via ensureRoot()).
     */
    public function rootRealpath(): ?string
    {
        $root = realpath(storage_path('app/private/' . $this->rootRelative()));
        return $root === false ? null : $root;
    }

    /**
     * Create the allow-listed root directory if it does not already
     * exist. Permissions match the platform's `storage/app/private/*`
     * convention (0700).
     */
    public function ensureRoot(): string
    {
        $absolute = storage_path('app/private/' . $this->rootRelative());
        if (!is_dir($absolute)) {
            mkdir($absolute, 0700, true);
        }
        return realpath($absolute) ?: $absolute;
    }

    public function validateUuid(string $uuid): bool
    {
        return (bool) preg_match(self::UUID_REGEX, $uuid);
    }

    /**
     * Allow-list of file extensions per kind, sourced from config.
     *
     * @return array<int, string>
     */
    public function allowedExtensions(string $kind): array
    {
        $map = (array) config('excel_lab.extensions', []);
        $list = $map[$kind] ?? [];
        return array_values(array_filter(array_map(
            static fn ($e) => is_string($e) ? strtolower($e) : null,
            $list,
        )));
    }

    /**
     * Build the relative directory string for a given (uuid, kind) pair.
     * Returns null if the uuid fails validation or the kind is unknown.
     */
    public function jobDirectoryRelative(string $uuid, string $kind): ?string
    {
        if (!$this->validateUuid($uuid)) {
            return null;
        }
        if (!in_array($kind, [self::KIND_INPUT, self::KIND_REFERENCE, self::KIND_OUTPUT, self::KIND_PREVIEW, self::KIND_REPORT], true)) {
            return null;
        }
        return $this->rootRelative() . '/' . $uuid . '/' . $kind;
    }

    /**
     * Resolve a relative path under the allow-listed root and return the
     * absolute path on disk if every defence passes AND the file exists.
     * Returns null on any failure — callers MUST treat null as "do not
     * touch this path".
     */
    public function resolveExisting(string $relative, string $kind): ?string
    {
        return $this->resolve($relative, $kind, expectExists: true);
    }

    /**
     * Same shape as resolveExisting() but does not require the file to
     * exist yet — used when planning a write target. The directory
     * containing the file must still be inside the allow-listed root.
     */
    public function resolveForWrite(string $relative, string $kind): ?string
    {
        return $this->resolve($relative, $kind, expectExists: false);
    }

    private function resolve(string $relative, string $kind, bool $expectExists): ?string
    {
        $relative = ltrim($relative, '/\\');
        if ($relative === '') {
            return null;
        }
        if (preg_match('#(^[a-zA-Z]:|^[\\\\/])#', $relative)) {
            return null;
        }
        if (str_contains($relative, '..')) {
            return null;
        }
        $extension = strtolower((string) pathinfo($relative, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, $this->allowedExtensions($kind), true)) {
            return null;
        }

        $root = $this->rootRealpath();
        if ($root === null) {
            return null;
        }

        $candidatePath = storage_path('app/private/' . $relative);

        if ($expectExists) {
            $resolved = realpath($candidatePath);
            if ($resolved === false || !is_file($resolved)) {
                return null;
            }
            if (!str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)) {
                return null;
            }
            return $resolved;
        }

        // Write target: validate the parent directory's realpath is
        // inside the root. The file itself need not exist yet.
        $parent = dirname($candidatePath);
        $resolvedParent = realpath($parent);
        if ($resolvedParent === false) {
            return null;
        }
        if (!str_starts_with($resolvedParent, $root . DIRECTORY_SEPARATOR) && $resolvedParent !== $root) {
            return null;
        }
        return $resolvedParent . DIRECTORY_SEPARATOR . basename($candidatePath);
    }
}
