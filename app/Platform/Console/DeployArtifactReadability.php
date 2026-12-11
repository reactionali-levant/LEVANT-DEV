<?php

declare(strict_types=1);

namespace App\Platform\Console;

/**
 * Are the files a release generates readable by a web server that is not
 * their owner?
 *
 * The deploy shell creates them — `config:cache`, `route:cache`, `view:cache`
 * and `npm run build` — and PHP-FPM and nginx read them as `www-data`. A shell
 * left on `umask 077` (after taking a private backup, 2026-11) makes every one
 * of them owner-only: the deploy user reads them fine, every check it runs
 * passes, and the web server answers 500/403. This class reports what it can
 * see from the mode bits, nothing more: it does not know which user the web
 * server runs as, so an owner-only file owned by that user is reported too.
 * The caller reports it as a warning, never as a verdict.
 *
 * Read-only: `stat` only, never a chmod.
 */
final class DeployArtifactReadability
{
    /** At most this many entries per directory are inspected; enough to see a pattern, bounded on a large view cache. */
    public const MAX_ENTRIES_PER_DIRECTORY = 200;

    /**
     * A process umask that masks read for group AND other: files this
     * process creates are readable by their owner alone.
     */
    public static function umaskHidesFromOthers(int $umask): bool
    {
        return ($umask & 0o044) === 0o044;
    }

    /**
     * The paths among these that no group or other user can read (files) or
     * enter (directories). Missing paths are skipped: an uncached config is
     * not a fault. Directories are inspected one level deep, bounded.
     *
     * @param  list<string>  $paths
     * @return list<string> the owner-only paths, in the order found
     */
    public static function ownerOnly(array $paths): array
    {
        $found = [];
        foreach ($paths as $path) {
            if (is_link($path) || ! file_exists($path)) {
                continue;
            }
            if (self::isOwnerOnly($path)) {
                $found[] = $path;
            }
            if (! is_dir($path)) {
                continue;
            }
            $entries = @scandir($path);
            if ($entries === false) {
                continue;
            }
            $seen = 0;
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.gitignore') {
                    continue;
                }
                if (++$seen > self::MAX_ENTRIES_PER_DIRECTORY) {
                    break;
                }
                $child = $path.DIRECTORY_SEPARATOR.$entry;
                if (! is_link($child) && self::isOwnerOnly($child)) {
                    $found[] = $child;
                }
            }
        }

        return $found;
    }

    private static function isOwnerOnly(string $path): bool
    {
        clearstatcache(true, $path);
        $perms = @fileperms($path);
        if ($perms === false) {
            return false;
        }

        // A directory needs search (x) for group or other; a file needs read.
        return is_dir($path) ? ($perms & 0o011) === 0 : ($perms & 0o044) === 0;
    }
}
