<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use ErrorException;

/**
 * A new file only an owner can read, written whole or not at all.
 *
 * The inventory artifacts name customers and, for an export, carry their
 * prices; they are server-side files for an administrator. Never written over
 * an existing file: a batch's begin export overwritten by its end export
 * would leave nothing to diff.
 */
final class InventoryFile
{
    public const WRITTEN = 'written';

    public const EXISTS = 'exists';

    public const UNWRITABLE = 'unwritable';

    public static function writeNew(string $path, string $contents): string
    {
        $directory = dirname($path);
        if (! is_dir($directory) || ! is_writable($directory)) {
            return self::UNWRITABLE;
        }

        // Created 0600 before a byte is written, then linked into place. The
        // link is the one guard against an existing file: it refuses a name
        // that is taken, even one taken a moment ago, where a rename would
        // replace it.
        $temporary = $directory.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            $handle = fopen($temporary, 'x');
        } catch (ErrorException) {
            return self::UNWRITABLE;
        }
        if ($handle === false) {
            return self::UNWRITABLE;
        }
        chmod($temporary, 0600);
        $written = fwrite($handle, $contents) === strlen($contents);
        fclose($handle);

        try {
            $placed = $written && link($temporary, $path);
        } catch (ErrorException) {
            // The framework turns link()'s warning into this; the name is
            // either taken or the filesystem refused, and both are answered.
            $placed = false;
        } finally {
            unlink($temporary);
        }
        if ($placed) {
            return self::WRITTEN;
        }

        return file_exists($path) ? self::EXISTS : self::UNWRITABLE;
    }
}
