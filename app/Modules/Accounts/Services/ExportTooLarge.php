<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use InvalidArgumentException;

/**
 * The result set is larger than the chosen format can export in one request.
 *
 * Carries the numbers rather than only a code, because "too large" on its own
 * tells an operator to guess — and the useful next step differs by format. A CSV
 * refusal means narrow the filter; an XLSX refusal usually means switch to CSV,
 * which supports far more.
 *
 * Every value here is an integer or a format name. None of them is imported data,
 * so none can leak an account number or a hierarchy name into a response.
 */
final class ExportTooLarge extends InvalidArgumentException
{
    public function __construct(
        public readonly int $rows,
        public readonly int $limit,
        public readonly string $format,
    ) {
        parent::__construct('export_too_large');
    }

    /** @return array{code:string,rows:int,limit:int,format:string} */
    public function context(): array
    {
        return [
            'code' => 'export_too_large',
            'rows' => $this->rows,
            'limit' => $this->limit,
            'format' => $this->format,
        ];
    }
}
