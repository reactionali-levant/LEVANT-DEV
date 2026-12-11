<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Exceptions;

use RuntimeException;

/**
 * The uploaded file is not the account workbook.
 *
 * Structural only: a missing sheet, a header row that is not the contract, more
 * rows than the ceiling. A *row* that cannot be read is never this — it is a
 * blocked row, reported with its neighbours, because one bad cell is not a
 * reason to refuse a file.
 *
 * `errors` carries the same shape the API's error envelope publishes, so the
 * controller maps rather than rewrites.
 */
final class WorkbookStructureException extends RuntimeException
{
    /**
     * @param  array<string,list<array{code:string,message:string}>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        public readonly array $errors = [],
    ) {
        parent::__construct($errorCode);
    }
}
