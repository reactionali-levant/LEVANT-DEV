<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Tests\TestCase;

/**
 * Path-validation defences are the most safety-critical primitive in
 * Excel Lab — every filesystem touch goes through ExcelStorage. These
 * tests cover the cases ExtensionRegistry has tightened up over time:
 * absolute paths, drive letters, traversal, extension allow-list,
 * existence-versus-not, and root prefix-checking.
 */
class ExcelStorageTest extends TestCase
{
    private ExcelStorage $storage;
    private string $rootAbsolute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = $this->app->make(ExcelStorage::class);
        $this->rootAbsolute = $this->storage->ensureRoot();
    }

    public function test_uuid_validation_accepts_canonical_v4_form_only(): void
    {
        $this->assertTrue($this->storage->validateUuid('550e8400-e29b-41d4-a716-446655440000'));
        $this->assertFalse($this->storage->validateUuid('not-a-uuid'));
        $this->assertFalse($this->storage->validateUuid('550E8400-E29B-41D4-A716-446655440000'));   // upper-case rejected
        $this->assertFalse($this->storage->validateUuid('../etc/passwd'));
    }

    public function test_absolute_paths_and_drive_letters_are_refused(): void
    {
        $this->assertNull($this->storage->resolveExisting('/etc/passwd', ExcelStorage::KIND_OUTPUT));
        $this->assertNull($this->storage->resolveExisting('C:/Windows/System32/cmd.exe', ExcelStorage::KIND_OUTPUT));
        $this->assertNull($this->storage->resolveExisting('\\\\server\\share\\file.xlsx', ExcelStorage::KIND_OUTPUT));
    }

    public function test_traversal_segments_are_refused(): void
    {
        $this->assertNull($this->storage->resolveExisting('excel-lab/../passwd.xlsx', ExcelStorage::KIND_OUTPUT));
        $this->assertNull($this->storage->resolveExisting('excel-lab/abc/../../passwd.xlsx', ExcelStorage::KIND_OUTPUT));
    }

    public function test_wrong_extension_is_refused(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $relative = "excel-lab/$uuid/output/output.exe";
        $this->assertNull($this->storage->resolveExisting($relative, ExcelStorage::KIND_OUTPUT));
    }

    public function test_missing_file_returns_null_for_resolveExisting(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $relative = "excel-lab/$uuid/output/never-existed.xlsx";
        $this->assertNull($this->storage->resolveExisting($relative, ExcelStorage::KIND_OUTPUT));
    }

    public function test_valid_existing_file_resolves_to_absolute_path_under_root(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $dir = $this->rootAbsolute . DIRECTORY_SEPARATOR . $uuid . DIRECTORY_SEPARATOR . 'output';
        @mkdir($dir, 0700, true);
        $absolute = $dir . DIRECTORY_SEPARATOR . 'output.xlsx';
        file_put_contents($absolute, "stub");

        try {
            $relative = "excel-lab/$uuid/output/output.xlsx";
            $resolved = $this->storage->resolveExisting($relative, ExcelStorage::KIND_OUTPUT);
            $this->assertSame(realpath($absolute), $resolved);
            $this->assertStringStartsWith($this->rootAbsolute . DIRECTORY_SEPARATOR, $resolved);
        } finally {
            @unlink($absolute);
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
    }

    public function test_extension_allow_list_is_kind_specific(): void
    {
        // input accepts txt + xlsx; output only xlsx; preview only json.
        $this->assertContains('txt', $this->storage->allowedExtensions(ExcelStorage::KIND_INPUT));
        $this->assertNotContains('exe', $this->storage->allowedExtensions(ExcelStorage::KIND_INPUT));

        $this->assertSame(['xlsx'], $this->storage->allowedExtensions(ExcelStorage::KIND_OUTPUT));
        $this->assertSame(['json'], $this->storage->allowedExtensions(ExcelStorage::KIND_PREVIEW));
    }

    public function test_jobDirectoryRelative_refuses_invalid_uuid(): void
    {
        $this->assertNull($this->storage->jobDirectoryRelative('../etc', ExcelStorage::KIND_INPUT));
        $this->assertNull($this->storage->jobDirectoryRelative('not-a-uuid', ExcelStorage::KIND_INPUT));
    }

    public function test_jobDirectoryRelative_refuses_unknown_kind(): void
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $this->assertNull($this->storage->jobDirectoryRelative($uuid, 'evil'));
    }
}
