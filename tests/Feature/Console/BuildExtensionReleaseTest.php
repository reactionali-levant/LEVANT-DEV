<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class BuildExtensionReleaseTest extends TestCase
{
    use RefreshDatabase;

    private string $tmpOut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpOut = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'st-helper-release-' . bin2hex(random_bytes(4)) . '.zip';
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpOut);
        @unlink($this->tmpOut . '.tmp');

        // Clean any planted secrets left in extension/ from a failing run.
        foreach ($this->plantedSecrets() as $rel) {
            @unlink(base_path('extension/' . $rel));
        }
        @rmdir(base_path('extension/leftover_secret_dir'));
        parent::tearDown();
    }

    public function test_command_produces_a_valid_zip_with_required_files(): void
    {
        $this->artisan('platform:build-extension-release', [
                '--out'   => $this->tmpOut,
                '--force' => true,
            ])
            ->expectsOutputToContain('Built ' . $this->tmpOut)
            ->assertSuccessful();

        $this->assertFileExists($this->tmpOut);
        $this->assertGreaterThan(1000, filesize($this->tmpOut), 'ZIP looks suspiciously small');

        $names = $this->zipEntryNames($this->tmpOut);

        // Every required file must be present.
        foreach ([
            'manifest.json', 'background.js', 'content.js',
            'popup.html', 'popup.js', 'popup.css',
            'options.html', 'options.js', 'options.css',
            'styles.css', 'README.md',
        ] as $required) {
            $this->assertContains($required, $names, "ZIP missing required file: {$required}");
        }
    }

    public function test_zip_must_not_contain_secrets_or_dev_artifacts(): void
    {
        // Plant a few "secret" files inside extension/ to prove the
        // command's deny-list refuses them. We don't rely on them being
        // absent in the developer's checkout.
        foreach ($this->plantedSecrets() as $rel => $contents) {
            $path = base_path('extension/' . $rel);
            File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, $contents);
        }

        $this->artisan('platform:build-extension-release', [
                '--out'   => $this->tmpOut,
                '--force' => true,
            ])
            ->assertSuccessful();

        $names = $this->zipEntryNames($this->tmpOut);

        // None of the planted files may be inside the ZIP.
        foreach (array_keys($this->plantedSecrets()) as $rel) {
            $this->assertNotContains($rel, $names, "ZIP must not contain: {$rel}");
        }

        // None of the well-known forbidden names may be in the ZIP either.
        foreach ($names as $name) {
            $lower = strtolower($name);
            $this->assertStringNotContainsString('.pem',         $lower);
            $this->assertStringNotContainsString('.env',         $lower);
            $this->assertStringNotContainsString('.key',         $lower);
            $this->assertStringNotContainsString('node_modules', $lower);
            $this->assertStringNotContainsString('.git',         $lower);
            $this->assertStringNotContainsString('auth.json',    $lower);
            $this->assertStringNotContainsString('.log',         $lower);
        }
    }

    public function test_zip_pinned_manifest_key_is_preserved(): void
    {
        $this->artisan('platform:build-extension-release', [
                '--out'   => $this->tmpOut,
                '--force' => true,
            ])
            ->assertSuccessful();

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->tmpOut) === true);
        $manifestRaw = $zip->getFromName('manifest.json');
        $zip->close();

        $this->assertIsString($manifestRaw);
        $manifest = json_decode($manifestRaw, true);

        // The "key" field defines the stable extension ID. If a build ever
        // strips it the ID changes for every install — catastrophic for
        // already-paired employees.
        $this->assertArrayHasKey('key', $manifest, 'manifest.json must keep the pinned "key" field');
        $this->assertGreaterThan(100, strlen((string) $manifest['key']));
    }

    public function test_command_can_build_levant_report_helper(): void
    {
        $this->artisan('platform:build-extension-release', [
                '--key'   => 'levant-report-helper',
                '--out'   => $this->tmpOut,
                '--force' => true,
            ])
            ->expectsOutputToContain('key=levant-report-helper')
            ->assertSuccessful();

        $this->assertFileExists($this->tmpOut);

        $names = $this->zipEntryNames($this->tmpOut);

        // Required files for the report extension.
        foreach (['manifest.json', 'content.js', 'styles.css'] as $required) {
            $this->assertContains($required, $names, "report ZIP missing: {$required}");
        }

        // Manifest must declare MV3 and the Arabic display name we registered.
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->tmpOut) === true);
        $manifest = json_decode($zip->getFromName('manifest.json') ?: '', true);
        $zip->close();

        $this->assertIsArray($manifest);
        $this->assertSame(3, (int) ($manifest['manifest_version'] ?? 0));
        $this->assertSame('اكستنشن التقارير', $manifest['name'] ?? null);
    }

    public function test_unknown_key_is_rejected(): void
    {
        $this->artisan('platform:build-extension-release', [
                '--key'   => 'no-such-extension',
                '--out'   => $this->tmpOut,
                '--force' => true,
            ])
            ->expectsOutputToContain('Unknown --key=no-such-extension')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->tmpOut);
    }

    public function test_command_is_atomic_no_partial_zip_left_on_failure(): void
    {
        // Sanity: invoking the command at a path whose parent doesn't
        // exist creates the parent then writes the ZIP. The .tmp file
        // must be cleaned up either way.
        $deepOut = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'release-' . bin2hex(random_bytes(4)) . DIRECTORY_SEPARATOR
            . 'sub' . DIRECTORY_SEPARATOR
            . 'st-helper.zip';

        $this->artisan('platform:build-extension-release', [
                '--out'   => $deepOut,
                '--force' => true,
            ])
            ->assertSuccessful();

        $this->assertFileExists($deepOut);
        $this->assertFileDoesNotExist($deepOut . '.tmp');

        @unlink($deepOut);
        @rmdir(dirname($deepOut));
        @rmdir(dirname(dirname($deepOut)));
    }

    /**
     * @return array<string, string>
     */
    private function zipEntryNames(string $zipPath): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true, "Could not open ZIP at {$zipPath}");
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat !== false) {
                $names[] = $stat['name'];
            }
        }
        $zip->close();
        return $names;
    }

    /**
     * Files the test plants inside extension/ to verify the deny-list
     * keeps them out of the published ZIP. Each entry is removed in
     * tearDown() regardless of test outcome.
     *
     * @return array<string, string>
     */
    private function plantedSecrets(): array
    {
        return [
            'st-helper.pem'                        => "-----FAKE PEM-----\nshould-never-ship\n",
            '.env'                                 => "TEST_SECRET=should-never-ship\n",
            'leftover_secret_dir/auth.json'        => '{"token":"should-never-ship"}',
            'options.js.swp'                       => 'editor swap file',
            'debug.log'                            => 'noisy logs',
        ];
    }
}
