<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Platform\Console\DeployArtifactReadability;
use PHPUnit\Framework\TestCase;

/**
 * The mode-bit reading behind `production:verify-runtime`'s deploy-artifact
 * warnings (the 2026-11 `umask 077` release). Synthetic files in a private
 * temporary directory only; the application's own caches are never touched.
 */
final class DeployArtifactReadabilityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'deploy-artifacts-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o755);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tree($this->root)) as $path) {
            @chmod($path, 0o700);
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        parent::tearDown();
    }

    public function test_a_077_umask_is_the_one_that_hides_new_files_from_everybody_else(): void
    {
        $this->assertTrue(DeployArtifactReadability::umaskHidesFromOthers(0o077));
        $this->assertTrue(DeployArtifactReadability::umaskHidesFromOthers(0o066));
        // The controls: the umasks a release is meant to run under.
        $this->assertFalse(DeployArtifactReadability::umaskHidesFromOthers(0o022));
        $this->assertFalse(DeployArtifactReadability::umaskHidesFromOthers(0o002));
        // Group may still read: not owner-only.
        $this->assertFalse(DeployArtifactReadability::umaskHidesFromOthers(0o027));
    }

    public function test_owner_only_files_and_directories_are_named_and_readable_ones_are_not(): void
    {
        $cache = $this->root.'/cache';
        mkdir($cache, 0o755);
        $readable = $this->file($cache.'/routes-v7.php', 0o644);
        $groupOnly = $this->file($cache.'/services.php', 0o640);
        $hidden = $this->file($cache.'/config.php', 0o600);
        $this->file($cache.'/.gitignore', 0o600);
        $build = $this->root.'/build';
        mkdir($build, 0o700);
        chmod($build, 0o700);
        $manifest = $this->file($build.'/manifest.json', 0o644);

        $found = DeployArtifactReadability::ownerOnly([$cache, $build, $this->root.'/missing']);

        $this->assertContains($hidden, $found);
        $this->assertContains($build, $found, 'an owner-only directory hides even a readable file inside it');
        $this->assertNotContains($readable, $found);
        $this->assertNotContains($groupOnly, $found, 'group-readable is readable beyond the owner');
        $this->assertNotContains($manifest, $found);
        $this->assertNotContains($cache, $found);
        $this->assertCount(2, $found, 'a .gitignore and a missing path are not findings');
    }

    public function test_an_ordinary_release_tree_reports_nothing(): void
    {
        $cache = $this->root.'/cache';
        mkdir($cache, 0o755);
        $this->file($cache.'/config.php', 0o644);
        $this->file($cache.'/packages.php', 0o664);

        $this->assertSame([], DeployArtifactReadability::ownerOnly([$cache, $this->root.'/absent']));
    }

    private function file(string $path, int $mode): string
    {
        file_put_contents($path, '<?php return [];');
        chmod($path, $mode);

        return $path;
    }

    /** @return list<string> */
    private function tree(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        @chmod($dir, 0o700);
        $paths = [$dir];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $dir.DIRECTORY_SEPARATOR.$entry;
            $paths = is_dir($child) ? [...$paths, ...$this->tree($child)] : [...$paths, $child];
        }

        return $paths;
    }
}
