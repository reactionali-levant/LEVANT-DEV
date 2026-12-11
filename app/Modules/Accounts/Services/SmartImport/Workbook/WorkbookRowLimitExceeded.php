<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport\Workbook;

use RuntimeException;

/**
 * The workbook has more account rows than one import may carry.
 *
 * Its own type rather than a generic runtime error, because the preview turns it
 * into a named refusal the operator can act on — split the file — instead of the
 * unexplained failure a bare exception would produce.
 */
final class WorkbookRowLimitExceeded extends RuntimeException
{
    public function __construct(public readonly string $limit)
    {
        parent::__construct('row_limit_exceeded');
    }
}
