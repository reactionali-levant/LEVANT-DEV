<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Stable structural signature of a workbook.
 *
 * Two workbooks produce the same fingerprint when they share:
 *   - the same set of sheet names (sorted),
 *   - the same sheet visibility (hidden vs visible),
 *   - the same header row + header cell texts,
 *   - the same dimension bucket (max_row rounded into a coarse band).
 *
 * Cell values are NOT in the fingerprint — adding a row of data must
 * not change the signature, only changing the SHAPE should.
 *
 * Algorithm is versioned (`v1-sha256`). A future v2 can change the
 * canonical structure or the hash function; the algorithm string
 * tags every fingerprint so a stored fingerprint from an older
 * algorithm can be detected and regenerated.
 *
 * `components` is the canonical structure (JSON-serializable) the
 * hash was computed over — preserved for debugging only. NEVER write
 * this to audit_events; the inspection report's allow-listed counts
 * are the audit-safe view.
 */
final class WorkbookFingerprint
{
    public const ALGORITHM_V1 = 'v1-sha256';

    /**
     * @param  array<string, mixed>  $components
     */
    public function __construct(
        public readonly string $algorithm,
        public readonly string $signature,
        public readonly array $components,
    ) {}

    public function matches(self $other): bool
    {
        return $this->algorithm === $other->algorithm
            && hash_equals($this->signature, $other->signature);
    }

    /**
     * Audit-safe view: just the algorithm + signature. The components
     * stay server-side.
     *
     * @return array<string, string>
     */
    public function toAuditCounts(): array
    {
        return [
            'fingerprint_algorithm' => $this->algorithm,
            'fingerprint_short'     => substr($this->signature, 0, 16),
        ];
    }
}
