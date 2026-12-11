<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Audit\ExcelAuditMetadata;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two-layer defence proof:
 *
 *   1. Module-side ExcelAuditMetadata drops Excel-Lab-specific identifiers
 *      (account / serial / sn / kit / email / phone / customer / name /
 *      row / cell / filename) before audit metadata leaves the module.
 *   2. The platform AuditLogger then drops generic-secret keys (token /
 *      secret / password / code / api_key) on top.
 *
 * Both layers must hold. Removing either is a regression that this test
 * catches.
 */
class MetadataRedactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_module_redactor_drops_excel_specific_keys(): void
    {
        $clean = ExcelAuditMetadata::sanitize([
            'account_id'      => 'ACC-12345',
            'serial_number'   => 'S/N-XYZ',
            'sn'              => 'XYZ',
            'kit'             => 'KIT-001',
            'customer_name'   => 'Some Person',
            'name'            => 'Some Person',
            'email'           => 'leak@example.test',
            'phone'           => '+15551234567',
            'row'             => 17,
            'cell_value'      => 'sensitive',
            'filename'        => 'real_filename.xlsx',
            // Allow-listed counterparts must survive.
            'job_uuid'        => '550e8400-e29b-41d4-a716-446655440000',
            'duration_ms'     => 123,
            'output_size'     => 2048,
            'input_size_bytes'=> 4096,
        ]);

        foreach (['account_id', 'serial_number', 'sn', 'kit', 'customer_name', 'name',
                  'email', 'phone', 'row', 'cell_value', 'filename'] as $sensitive) {
            $this->assertSame('[redacted]', $clean[$sensitive], "$sensitive must be redacted by ExcelAuditMetadata::sanitize()");
        }

        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $clean['job_uuid']);
        $this->assertSame(123, $clean['duration_ms']);
        $this->assertSame(2048, $clean['output_size']);
        $this->assertSame(4096, $clean['input_size_bytes']);
    }

    public function test_platform_audit_logger_still_redacts_on_top(): void
    {
        // Even if the module accidentally lets a generic-secret key through,
        // the platform layer must still scrub it before persistence.
        /** @var AuditLogger $logger */
        $logger = app(AuditLogger::class);
        $logger->success('excel-lab', 'excel-lab.test.redaction_proof', null, [
            'safe_key' => 'fine',
            'password' => 'should-never-land',
            'api_key'  => 'should-never-land',
        ]);

        /** @var AuditEvent $row */
        $row = AuditEvent::query()
            ->where('action', 'excel-lab.test.redaction_proof')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($row);

        $metadata = $row->metadata ?? [];
        $this->assertSame('fine', $metadata['safe_key'] ?? null);
        $this->assertSame('[redacted]', $metadata['password'] ?? null);
        $this->assertSame('[redacted]', $metadata['api_key'] ?? null);
    }

    public function test_redaction_recurses_into_nested_arrays(): void
    {
        $clean = ExcelAuditMetadata::sanitize([
            'top' => [
                'account_id' => 'ACC-1',
                'safe'       => 'ok',
                'inner'      => [
                    'kit' => 'KIT-2',
                    'k'   => 'v',
                ],
            ],
        ]);

        $this->assertSame('[redacted]', $clean['top']['account_id']);
        $this->assertSame('ok', $clean['top']['safe']);
        $this->assertSame('[redacted]', $clean['top']['inner']['kit']);
        $this->assertSame('v', $clean['top']['inner']['k']);
    }
}
