<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use RuntimeException;

/**
 * The account has history or an operational identity that must outlive it.
 *
 * Carries the counted reasons so the controller can answer with them: a refusal
 * an admin cannot act on is only marginally better than the Server Error it
 * replaced.
 */
final class UserDeletionBlocked extends RuntimeException
{
    /** @param list<array{type:string,count:int}> $blockers */
    public function __construct(public readonly array $blockers)
    {
        parent::__construct('user_delete_blocked');
    }
}
