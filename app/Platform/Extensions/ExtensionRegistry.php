<?php

declare(strict_types=1);

namespace App\Platform\Extensions;

/**
 * Catalog of browser extensions, sourced from the `browser_extensions`
 * database table. Wraps the table behind a small typed API so callers
 * (Hub list, download controller, future admin views) don't touch the
 * model directly.
 *
 * The pre-DB iteration backed by config('platform.extensions') is gone;
 * the original config block stays in place as documentation but is no
 * longer consulted.
 */
class ExtensionRegistry
{
    /**
     * Visible extensions only — excludes 'disabled'. The Hub uses this.
     *
     * @return array<int, array{
     *     key:string, name:string, description:string, status:string,
     *     pairing_url:?string, tokens_url:?string,
     *     has_download:bool, install_instructions:?string,
     * }>
     */
    public function listForApi(): array
    {
        return BrowserExtension::query()
            ->whereIn('status', [BrowserExtension::STATUS_ACTIVE, BrowserExtension::STATUS_COMING_SOON])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (BrowserExtension $e) => [
                'key'                  => $e->key,
                'name'                 => $e->name,
                'description'          => (string) ($e->description ?? ''),
                'status'               => $e->status,
                'pairing_url'          => $e->pairing_url,
                'tokens_url'           => $e->tokens_url,
                'has_download'         => $this->resolveDownloadPathForRow($e) !== null,
                'install_instructions' => $e->install_instructions,
                'help_links'           => self::normalizeHelpLinks($e->help_links),
            ])
            ->values()
            ->all();
    }

    /**
     * Defensive normalisation. Drops entries that aren't shape
     * {title:string, url:string-https-url}. The admin write path validates
     * the same constraints, so this is belt-and-braces against legacy
     * data or hand-edited rows.
     *
     * @return array<int, array{title:string, url:string}>
     */
    public static function normalizeHelpLinks(mixed $raw): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) continue;
            $title = isset($entry['title']) ? trim((string) $entry['title']) : '';
            $url   = isset($entry['url'])   ? trim((string) $entry['url'])   : '';
            if ($title === '' || $url === '') continue;
            if (!preg_match('#^https?://#i', $url)) continue;
            if (mb_strlen($title) > 120 || mb_strlen($url) > 500) continue;
            $out[] = ['title' => $title, 'url' => $url];
        }
        return $out;
    }

    /**
     * Locate an extension by key. Disabled ones are still returned by this
     * method so the admin UI can edit them, but the download endpoint
     * adds an explicit `isVisible()` check before serving.
     */
    public function find(string $key): ?BrowserExtension
    {
        return BrowserExtension::where('key', $key)->first();
    }

    /**
     * Resolve a row's `download_path` against the allow-listed root and
     * return the absolute path on disk if the file exists, otherwise null.
     *
     * Allow-list root: storage/app/private. The stored path is relative
     * (e.g. "extensions/starlink-mail-helper.zip"); absolute or escaping
     * paths are refused, defending against path traversal even if a row
     * is somehow written with a malicious value.
     */
    public function resolveDownloadPathForRow(BrowserExtension $e): ?string
    {
        if (!$e->isVisible()) {
            return null;
        }
        $rel = (string) ($e->download_path ?? '');
        if ($rel === '') {
            return null;
        }
        return self::resolveRelativeDownloadPath($rel);
    }

    /**
     * Pure helper — resolve a *relative* download path under
     * storage/app/private/extensions. Static so admin validation can use
     * it without instantiating the registry.
     */
    public static function resolveRelativeDownloadPath(string $relative): ?string
    {
        $relative = ltrim($relative, '/\\');
        if ($relative === '') {
            return null;
        }
        // Refuse absolute paths and traversal segments outright.
        if (preg_match('#(^[a-zA-Z]:|^[\\\\/])#', $relative)) {
            return null;
        }
        if (str_contains($relative, '..')) {
            return null;
        }
        if (!str_ends_with(strtolower($relative), '.zip')) {
            return null;
        }

        $root = realpath(storage_path('app/private/extensions'));
        if ($root === false) {
            return null;
        }
        $candidate = realpath(storage_path('app/private/' . $relative));
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }
        if (!str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $candidate;
    }

    /**
     * Used by the admin save flow — a stricter form of the above that
     * validates the *shape* of the path (regardless of whether the file
     * exists yet), so an admin can pre-register a path before running
     * platform:build-extension-release.
     */
    public static function isAcceptableDownloadPath(?string $relative): bool
    {
        if ($relative === null || $relative === '') {
            return true; // nullable
        }
        $relative = ltrim($relative, '/\\');
        if (str_contains($relative, '..')) return false;
        if (preg_match('#(^[a-zA-Z]:|^[\\\\/])#', $relative)) return false;
        if (!preg_match('#^extensions/[A-Za-z0-9._\-/]+\.zip$#', $relative)) return false;
        return true;
    }
}
