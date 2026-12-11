<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * A completion whose account effect has no account to land on.
 *
 * A stop, temporary stop or reactivation finished as `done` writes the
 * account's service status and queues its data-entry work. The account is
 * found by the number the request was filed under — exactly, never by a
 * substitute — and when that number resolves to nothing the completion used
 * to go ahead anyway: the request read «تم», the device was never touched, no
 * data-entry item was queued, and the only trace was a log line. With an
 * account renumbered, the same silence would complete a request against a
 * number that no longer names the device.
 *
 * So the whole completion is refused and rolled back. The request stays
 * pending with its draft intact, the operator is told which number did not
 * resolve and that nothing changed, and `not_done` — which has no account
 * effect — remains available.
 */
final class CompletionAccountNotFound extends RuntimeException
{
    public const CODE = 'account_not_matched';

    public function __construct(
        public readonly int $submissionId,
        public readonly string $accountNumber,
    ) {
        parent::__construct(self::CODE);
    }
}
