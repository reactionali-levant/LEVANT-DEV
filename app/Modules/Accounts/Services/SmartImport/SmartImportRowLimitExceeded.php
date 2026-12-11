<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use InvalidArgumentException;

/**
 * A batch is too large to apply inside a request.
 *
 * Carries the two numbers the caller needs to act — how many rows the file has and
 * how many an apply supports — because "too large" without them tells an operator
 * to guess, and they will guess by uploading again.
 *
 * Both are integers derived from the file and from configuration. Neither is an
 * imported value, so neither can leak an account number, a hierarchy name or a
 * path into a response or an audit row.
 */
final class SmartImportRowLimitExceeded extends InvalidArgumentException
{
    public function __construct(
        public readonly int $rows,
        public readonly int $limit,
    ) {
        parent::__construct(SmartImportApplyService::ERR_TOO_MANY_ROWS);
    }

    /** @return array{code:string,rows:int,apply_limit:int} */
    public function context(): array
    {
        return [
            'code' => SmartImportApplyService::ERR_TOO_MANY_ROWS,
            'rows' => $this->rows,
            'apply_limit' => $this->limit,
        ];
    }
}
