<?php

declare(strict_types=1);

namespace App\Platform\SystemLogs;

use Illuminate\Support\Carbon;

/**
 * Which log files the viewer is allowed to open — decided here, never by the
 * client.
 *
 * ## The client never names a file
 *
 * A viewer that takes a path from the browser is a file-read primitive with a
 * login page in front of it. `../`, an absolute path, a symlink and a
 * well-chosen relative path all end at `.env`, and no amount of string
 * filtering makes that safe to attempt.
 *
 * So the browser sends an OPAQUE ID. This class enumerates the log directory
 * itself, keeps only files matching the two shapes Laravel's own channels
 * write, and derives each id from the basename. `pathFor()` resolves an id by
 * looking it up in that enumeration — the id is never turned into a path, and a
 * file that is not in the listing cannot be opened whatever the client sends.
 *
 * ## Only Laravel's own log files
 *
 * `single` writes `laravel.log`; `daily` writes `laravel-YYYY-MM-DD.log`. Those
 * two shapes are the whole allow-list. `.env` is not in the log directory, but
 * a viewer that would open `anything.txt` if somebody dropped it there is one
 * misplaced backup away from being a data leak — so the rule is what we write,
 * not what happens to be present.
 */
final class LogFileCatalog
{
    /** `laravel.log` (single) and `laravel-2026-09-03.log` (daily). Nothing else. */
    private const NAME_PATTERN = '/^laravel(-\d{4}-\d{2}-\d{2})?\.log$/';

    public function __construct(private readonly string $directory) {}

    /**
     * Every readable log file, newest first.
     *
     * Dated files sort by their date and `laravel.log` sorts first: on a
     * `single` installation it is the only file, and on a `daily` one it is
     * whatever the previous configuration left behind, which is still the most
     * likely thing an administrator wants to look at.
     *
     * @return list<array{id:string,name:string,date:string|null,size:int,modified_at:string}>
     */
    public function all(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $files = [];
        foreach ((array) scandir($this->directory) as $name) {
            if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }

            $path = $this->directory.DIRECTORY_SEPARATOR.$name;
            // `is_file` refuses a directory; the realpath check refuses a
            // symlink pointing outside the log directory, which is the one way
            // a correctly-named entry could still reach somewhere else.
            if (! is_file($path) || ! is_readable($path) || ! $this->insideDirectory($path)) {
                continue;
            }

            $files[] = [
                'id' => $this->idFor($name),
                'name' => $name,
                'date' => $this->dateOf($name),
                'size' => (int) filesize($path),
                'modified_at' => Carbon::createFromTimestamp((int) filemtime($path))->toIso8601String(),
            ];
        }

        usort($files, static function (array $a, array $b): int {
            if ($a['date'] === null) {
                return -1;
            }
            if ($b['date'] === null) {
                return 1;
            }

            return strcmp($b['date'], $a['date']);
        });

        return $files;
    }

    /**
     * The path behind an id, or null.
     *
     * Resolved by enumerating and comparing, never by building a path from the
     * input. An id that is not in the listing has nowhere to point.
     */
    public function pathFor(string $id): ?string
    {
        foreach ($this->all() as $file) {
            if (hash_equals($file['id'], $id)) {
                return $this->directory.DIRECTORY_SEPARATOR.$file['name'];
            }
        }

        return null;
    }

    /** @return array{id:string,name:string,date:string|null,size:int,modified_at:string}|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $file) {
            if (hash_equals($file['id'], $id)) {
                return $file;
            }
        }

        return null;
    }

    /** The newest file, for a first page load with no selection. */
    public function newest(): ?string
    {
        return $this->all()[0]['id'] ?? null;
    }

    /**
     * Stable, opaque, and derived from the basename alone.
     *
     * Deliberately not the name itself: an id that is a filename invites the
     * next maintainer to concatenate it onto a directory, which is the defect
     * this whole class exists to prevent.
     */
    private function idFor(string $name): string
    {
        return substr(hash('sha256', 'levent-system-log:'.$name), 0, 32);
    }

    private function dateOf(string $name): ?string
    {
        return preg_match('/^laravel-(\d{4}-\d{2}-\d{2})\.log$/', $name, $m) === 1 ? $m[1] : null;
    }

    private function insideDirectory(string $path): bool
    {
        $real = realpath($path);
        $root = realpath($this->directory);

        return $real !== false
            && $root !== false
            && str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
