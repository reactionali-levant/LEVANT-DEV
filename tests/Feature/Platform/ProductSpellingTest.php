<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The product is LEVANT (owner, 2026-09-29).
 *
 * Every file that ships — the server, the SPA, the employee and supplier
 * extensions — is read for the old spelling as a WORD. Identifiers that merely
 * contain it (`LEVENT_OWNED`, `SOURCE_LEVENT`, `levent_match`, the
 * `LeventSync` VBA modules) are stable technical names and are not words, so
 * they pass; so does the Excel pack under `integrations/`, whose captions and
 * credential name are a separate, owner-installed release.
 *
 * The misspelling is assembled from parts, so a future repository-wide
 * spelling sweep cannot turn this test into its own opposite.
 */
final class ProductSpellingTest extends TestCase
{
    private const SHIPPED = ['app', 'resources/js', 'extension', 'extensions', 'routes', 'config'];

    private const EXTENSIONS = ['php', 'ts', 'tsx', 'js', 'json', 'md'];

    public function test_no_shipped_file_spells_the_product_the_old_way(): void
    {
        $misspelt = 'LEV'.'ENT';
        $offenders = [];
        $scanned = 0;
        $correct = 0;

        foreach ($this->shippedFiles() as $path) {
            $scanned++;
            $text = (string) file_get_contents($path);
            $correct += preg_match_all('/(?<![A-Za-z0-9_])LEVANT(?![A-Za-z0-9_])/', $text);
            if (preg_match_all('/(?<![A-Za-z0-9_])'.$misspelt.'(?![A-Za-z0-9_])/', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [, $offset]) {
                    $offenders[] = str_replace(base_path().'/', '', $path).':'.(substr_count($text, "\n", 0, $offset) + 1);
                }
            }
        }

        // Controls: the scan read real files, and they do name the product.
        $this->assertGreaterThan(500, $scanned, 'the scan read almost nothing');
        $this->assertGreaterThan(50, $correct, 'no shipped file names LEVANT — the scan is not reading copy');
        $this->assertSame([], $offenders, 'the old spelling is back in shipped copy');
    }

    public function test_identifiers_that_contain_the_old_spelling_are_not_words(): void
    {
        // The rule this test relies on, pinned: a stable identifier is not a
        // misspelling, and must never be "corrected" into a different key.
        $misspelt = 'LEV'.'ENT';
        $pattern = '/(?<![A-Za-z0-9_])'.$misspelt.'(?![A-Za-z0-9_])/';

        $this->assertSame(0, preg_match($pattern, $misspelt.'_OWNED'));
        $this->assertSame(0, preg_match($pattern, 'SOURCE_'.$misspelt));
        $this->assertSame(1, preg_match($pattern, 'مزامنة '.$misspelt));
    }

    /** @return list<string> */
    private function shippedFiles(): array
    {
        $files = [];
        foreach (self::SHIPPED as $directory) {
            foreach (File::allFiles(base_path($directory)) as $file) {
                if (in_array($file->getExtension(), self::EXTENSIONS, true)
                    && ! str_contains($file->getPathname(), '/node_modules/')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }
}
