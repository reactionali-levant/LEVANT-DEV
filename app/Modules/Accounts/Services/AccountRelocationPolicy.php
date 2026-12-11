<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * May this account's classification/entity/place be moved right now?
 *
 * ## Why this is not inside changeLocation()
 *
 * `UnifiedAccountService::changeLocation()` is the canonical writer and has
 * other legitimate callers — an administrator correcting a mis-filed account is
 * *supposed* to be able to move a row that a workflow is holding, because that
 * is often exactly the repair being made. Baking these refusals into the writer
 * would take that away from the admin UI in order to constrain Excel.
 *
 * So the rule lives here, beside the writer rather than inside it, and callers
 * opt in. Excel opts in; the admin path deliberately does not.
 *
 * ## What actually makes a move unsafe
 *
 * The allocation queue is ordered per `(classification_id, device_type)`. Moving
 * an account to another classification moves it to a different bucket, so
 * anything already pointing at its current position becomes wrong:
 *
 * - an **active activation job** is mid-workflow against this exact row, and its
 *   destination was authorised against the hierarchy the row had when the
 *   request was filed;
 * - a **reservation** is the allocator's promise that this specific row will
 *   serve a specific request in a specific branch;
 * - a row **queued as available** carries an `allocation_order` that is a
 *   position in its current bucket's sequence. Carrying that number into another
 *   bucket collides with whatever already holds it there, and the unique index
 *   on `(classification_id, device_type, allocation_order)` is what would notice
 *   — at write time, as a constraint violation, rather than here as an answer.
 *
 * Completed history is deliberately NOT a blocker. An account that finished an
 * activation last month is idle stock now, and refusing to ever re-file it would
 * make the guard useless on exactly the rows operators most need to correct.
 */
final readonly class AccountRelocationPolicy
{
    public const BLOCKED_ACTIVE_JOB = 'relocation_blocked_active_job';

    public const BLOCKED_RESERVED = 'relocation_blocked_reserved';

    /**
     * Why this account may not be relocated — empty when it may.
     *
     * @return list<string>
     */
    public function blockers(StarlinkAccount $account): array
    {
        $blockers = [];

        if ($account->allocation_status === AllocationStatus::Reserved || $account->reserved_at !== null) {
            $blockers[] = self::BLOCKED_RESERVED;
        }
        if ($account->activeActivationJob()->exists()) {
            $blockers[] = self::BLOCKED_ACTIVE_JOB;
        }
        // V2 note: pool membership (`جاهز للتفعيل`) is no longer a blocker.
        // The pool is global, so moving a ready account between branches
        // changes nothing about what a request may draw — there is no
        // per-classification position left to strand.

        return $blockers;
    }

    /**
     * Only meaningful when the hierarchy actually changes. Re-sending the values
     * an account already has is not a relocation, and refusing it would block a
     * batch for rows nobody is moving.
     *
     * @param  array{classification_id:?int,entity_id:?int,distribution_place_id:?int}  $target
     * @return list<string>
     */
    public function blockersForTarget(StarlinkAccount $account, array $target): array
    {
        $unchanged = (int) $account->classification_id === (int) $target['classification_id']
            && (int) $account->entity_id === (int) $target['entity_id']
            && (int) $account->distribution_place_id === (int) $target['distribution_place_id'];

        return $unchanged ? [] : $this->blockers($account);
    }

    public function message(string $blocker): string
    {
        return match ($blocker) {
            self::BLOCKED_ACTIVE_JOB => 'لا يمكن تغيير وجهة الحساب أثناء وجود طلب تفعيل نشط عليه.',
            self::BLOCKED_RESERVED => 'لا يمكن تغيير وجهة الحساب وهو محجوز لطلب.',
            default => 'لا يمكن تغيير وجهة هذا الحساب حالياً.',
        };
    }
}
