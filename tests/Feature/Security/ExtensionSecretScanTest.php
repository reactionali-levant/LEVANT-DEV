<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Platform\Console\ExtensionSecretScanner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A sideloaded extension cannot hold a shared secret.
 *
 * `levant-ops-report/content.js` shipped a live Telegram bot token as a literal
 * and posted straight to `api.telegram.org`. That package is distributed
 * unpacked — every employee who installed it had the credential in plaintext on
 * disk, and anyone with a copy could post to the operations group as the bot.
 *
 * The build command's deny-list is FILENAME-based (`.env`, `.pem`, `secret` in
 * the path), so a credential living inside an ordinary `content.js` passed it
 * without comment. That is the gap: the rule was about what a file is called,
 * and a secret does not announce itself in its filename.
 *
 * The scan is therefore on CONTENT, and it is a hard build failure rather than
 * a warning — a warning in a build somebody runs once a month is a warning
 * nobody reads.
 */
final class ExtensionSecretScanTest extends TestCase
{
    /**
     * @param  non-empty-string  $needle
     */
    #[DataProvider('credentialShapes')]
    public function test_a_credential_shape_is_refused(string $label, string $needle): void
    {
        $findings = ExtensionSecretScanner::scan(['content.js' => "const X = \"{$needle}\";"]);

        $this->assertNotSame([], $findings, "a {$label} was not detected");
        $this->assertSame('content.js', $findings[0]['file']);

        // The finding names the SHAPE, never the value. A build log is a place
        // secrets get copied out of.
        $this->assertStringNotContainsString($needle, json_encode($findings) ?: '');
    }

    /** @return array<string,array{string,string}> */
    public static function credentialShapes(): array
    {
        return [
            // Synthetic, never a real value: the digits and letters below are
            // structure only.
            'telegram bot token' => ['telegram bot token', '1234567890:AA'.str_repeat('Zx3', 12)],
            'sanctum token' => ['sanctum personal access token', '42|'.str_repeat('a1B2', 12)],
            'bearer literal' => ['bearer literal', 'Bearer '.str_repeat('k9Q', 12)],
        ];
    }

    public function test_ordinary_extension_source_is_not_flagged(): void
    {
        /*
         * The control, and the reason the patterns are narrow shapes rather
         * than keyword matching. A scanner that fires on the word "token"
         * cannot be a hard failure — it would be switched off within a week,
         * and then it protects nothing.
         */
        $findings = ExtensionSecretScanner::scan([
            'content.js' => "const token = await chrome.storage.local.get(['levant_token']);\n"
                ."headers: { Authorization: 'Bearer ' + token }\n"
                ."// TODO(alaes): rotate the api key nightly\n"
                ."const id = '1234567890'; const chat = '-1003995424782';",
            'manifest.json' => '{"name":"x","permissions":["storage"]}',
        ]);

        $this->assertSame([], $findings);
    }

    /**
     * The shipped packages, as they actually are.
     *
     * Reading the real recipes rather than a fixture, because the property that
     * matters is "nothing we distribute carries a credential", not "the scanner
     * works on a string I wrote".
     */
    public function test_no_configured_extension_ships_a_credential(): void
    {
        $recipes = (array) config('extensions_packaging.extensions', []);
        $this->assertNotSame([], $recipes);

        foreach ($recipes as $key => $recipe) {
            $source = base_path((string) $recipe['source']);
            if (! is_dir($source)) {
                continue;
            }

            $files = [];
            foreach ((array) ($recipe['allowed_files'] ?? []) as $relative) {
                $path = $source.'/'.$relative;
                if (is_file($path)) {
                    $files[$relative] = (string) File::get($path);
                }
            }

            /*
             * The recursive directories too, which this test used to skip.
             *
             * `allowed_dirs` is not a footnote: the mail helper ships `ops/`
             * that way, and `ops/ops.js` is the very code migrated out of the
             * extension that carried the leaked token. Asserting only over
             * `allowed_files` while the docblock claims "nothing we distribute
             * carries a credential" is the claim outrunning the check — the
             * build itself scans the whole shipped set, so the gap was in the
             * evidence rather than in the control, which is exactly the kind of
             * gap that reads as safety.
             */
            foreach ((array) ($recipe['allowed_dirs'] ?? []) as $dir) {
                $base = $source.'/'.$dir;
                if (! is_dir($base)) {
                    continue;
                }

                /** @var \SplFileInfo $file */
                foreach (File::allFiles($base) as $file) {
                    $relative = $dir.'/'.str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
                    $files[$relative] = (string) File::get($file->getPathname());
                }
            }

            $this->assertNotSame([], $files, "extension \"{$key}\" contributed no files to scan");

            $findings = ExtensionSecretScanner::scan($files);

            $this->assertSame([], $findings, sprintf(
                'extension "%s" ships a credential: %s',
                $key,
                implode(', ', array_map(
                    static fn (array $f): string => $f['file'].' ('.$f['kind'].')',
                    $findings,
                )),
            ));
        }
    }
}
