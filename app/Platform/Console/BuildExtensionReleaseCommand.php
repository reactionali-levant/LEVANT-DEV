<?php

declare(strict_types=1);

namespace App\Platform\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * php artisan platform:build-extension-release [--key=<extension-key>]
 *
 * Packages one of the Chrome extensions in this repo into a sideload
 * ZIP. The recipe (source dir, output path, allow-listed files) lives
 * in config/extensions_packaging.php — keyed by the extension's
 * canonical key. The default key is the legacy mail/code helper, so
 * pre-existing invocations of the command keep working unchanged.
 *
 * Available recipes today:
 *
 *   starlink-mail-helper  →  storage/app/private/extensions/starlink-mail-helper.zip
 *                            (the sideload mail helper; keeps manifest "key")
 *
 *   levant-report-helper  →  storage/app/private/extensions/levant-report-helper.zip
 *                            (Starlink portal report helper)
 *
 * Security model — allow-list, not deny-list:
 *
 *   The recipe lists every file that goes into the ZIP. Anything else
 *   is excluded by default. The deny-list runs as a second-line guard:
 *   even if a file is in the allow-list by name, it gets refused if it
 *   matches a pattern like .env / .pem / node_modules. Belt and braces.
 */
class BuildExtensionReleaseCommand extends Command
{
    protected $signature = 'platform:build-extension-release
                              {--key= : Extension key from config/extensions_packaging.php (defaults to the configured "default")}
                              {--out= : Override the output ZIP path}
                              {--force : Overwrite the existing ZIP without asking}';

    protected $description = 'Package a Chrome extension into a distributable ZIP (no secrets, no .pem, no .env).';

    /**
     * Hard deny-list — any file matching one of these is refused even if
     * it appears in the recipe's allow-list. Patterns are simple
     * substrings checked against the relative path (case-insensitive).
     */
    private const DENIED_PATTERNS = [
        '.env',
        '.pem',
        '.key',
        '.p12',
        '.pfx',
        'node_modules',
        '.git',
        'auth.json',
        'secret',
        'password',
        '/dist/',
        '/build/',
        '.log',
        '.swp',
        '.DS_Store',
    ];

    public function handle(): int
    {
        $recipes = (array) config('extensions_packaging.extensions', []);
        $defaultKey = (string) config('extensions_packaging.default', '');
        $key = (string) ($this->option('key') ?: $defaultKey);

        if ($key === '' || ! isset($recipes[$key]) || ! is_array($recipes[$key])) {
            $this->error("Unknown --key={$key}. Configured: ".implode(', ', array_keys($recipes)));

            return self::FAILURE;
        }

        $recipe = $recipes[$key];
        $sourceDir = base_path((string) $recipe['source']);
        if (! is_dir($sourceDir)) {
            $this->error("Source directory not found at {$sourceDir} for key={$key}");

            return self::FAILURE;
        }

        $outPath = (string) ($this->option('out')
            ?: storage_path((string) $recipe['output']));
        $outDir = dirname($outPath);
        if (! is_dir($outDir)) {
            File::makeDirectory($outDir, 0755, recursive: true);
        }

        if (file_exists($outPath) && ! $this->option('force')) {
            if (! $this->confirm("Overwrite existing {$outPath}?", default: false)) {
                $this->warn('Aborted; ZIP not modified.');

                return self::SUCCESS;
            }
        }

        $candidates = $this->collectCandidates(
            $sourceDir,
            (array) ($recipe['allowed_files'] ?? []),
            (array) ($recipe['allowed_dirs'] ?? []),
        );

        $included = [];
        $skipped = [];
        foreach ($candidates as $relPath => $absPath) {
            if ($this->isDenied($relPath)) {
                $skipped[] = $relPath;

                continue;
            }
            $included[$relPath] = $absPath;
        }

        if (empty($included)) {
            $this->error('Nothing to ship — every candidate file was denied. Check the recipe.');

            return self::FAILURE;
        }

        /*
         * Content scan, and a HARD failure.
         *
         * The deny-list above is filename-based, and a live Telegram bot token
         * sat inside `levant-ops-report/content.js` and passed it without
         * comment — a secret does not announce itself in its filename. Every
         * employee who installed that package had the credential in plaintext
         * on disk.
         *
         * Refusing the build rather than warning, because a warning printed by
         * a command somebody runs once a month is a warning nobody reads, and
         * the cost of shipping is that the value is then on every install and
         * unrecallable.
         */
        $secrets = ExtensionSecretScanner::scan(array_map(
            static fn (string $abs): string => (string) file_get_contents($abs),
            $included,
        ));

        if ($secrets !== []) {
            $this->error('Refusing to build: a credential is present in the source.');
            foreach ($secrets as $finding) {
                // The shape and the file. Never the value — a build log is
                // somewhere secrets get copied out of.
                $this->error("  {$finding['file']} — {$finding['kind']}");
            }
            $this->line('A sideloaded extension cannot hold a shared secret. Keep the credential');
            $this->line('on the server and have the extension call LEVANT instead.');

            return self::FAILURE;
        }

        $tmpPath = $outPath.'.tmp';
        @unlink($tmpPath);

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not open ZIP at {$tmpPath}");
        }

        ksort($included);
        foreach ($included as $relPath => $absPath) {
            // Forward-slash paths so Chrome on every OS reads them identically.
            $zipPath = str_replace(DIRECTORY_SEPARATOR, '/', $relPath);
            $zip->addFile($absPath, $zipPath);
        }
        $zip->close();

        if (! rename($tmpPath, $outPath)) {
            @unlink($tmpPath);
            throw new RuntimeException("Could not move temporary ZIP to {$outPath}");
        }

        $size = number_format(filesize($outPath));
        $this->info("Built {$outPath}  (key={$key}, ".count($included)." files, {$size} bytes)");
        if (! empty($skipped)) {
            $this->line('');
            $this->comment('Skipped (matched deny-list):');
            foreach ($skipped as $s) {
                $this->line('  - '.$s);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Collect every file from the recipe's allow-list (and allow-listed
     * dirs) into a [relativePath => absolutePath] map. Throws on missing
     * required files so a broken bundle never ships.
     *
     * @param  array<int, string>  $allowedFiles
     * @param  array<int, string>  $allowedDirs
     * @return array<string, string>
     */
    private function collectCandidates(string $sourceDir, array $allowedFiles, array $allowedDirs): array
    {
        $out = [];

        foreach ($allowedFiles as $rel) {
            $rel = (string) $rel;
            $abs = $sourceDir.DIRECTORY_SEPARATOR.$rel;
            if (! is_file($abs)) {
                throw new RuntimeException("Required file missing from {$sourceDir}: {$rel}");
            }
            $out[$rel] = $abs;
        }

        foreach ($allowedDirs as $dir) {
            $dir = (string) $dir;
            $abs = $sourceDir.DIRECTORY_SEPARATOR.$dir;
            if (! is_dir($abs)) {
                continue;   // optional dirs (e.g. icons) — skip silently
            }
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iter as $file) {
                if (! $file->isFile()) {
                    continue;
                }
                $rel = $dir.'/'.str_replace(
                    DIRECTORY_SEPARATOR, '/',
                    substr($file->getPathname(), strlen($abs) + 1),
                );
                $out[$rel] = $file->getPathname();
            }
        }

        return $out;
    }

    private function isDenied(string $relPath): bool
    {
        $haystack = strtolower(str_replace(DIRECTORY_SEPARATOR, '/', $relPath));
        foreach (self::DENIED_PATTERNS as $needle) {
            if ($needle === '') {
                continue;
            }
            if (str_contains($haystack, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }
}
