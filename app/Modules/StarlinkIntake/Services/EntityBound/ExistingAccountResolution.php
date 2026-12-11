<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

/**
 * Why an existing-account request could or could not be filed.
 *
 * The Telegram caller gets one sentence for every failure here, deliberately:
 * unknown number, another branch's account, an account with no Entity and a
 * revoked grant must be indistinguishable, or the account-number space can be walked
 * from one valid account. That property is not negotiable and this object does
 * not weaken it — `reason` never crosses the channel.
 *
 * It exists because *we* could not tell them apart either. A production report
 * of "the bot refused account 500" left four possible causes and no way to pick
 * one without database access, which cost a full round trip. The reason is
 * written to the server log and the audit trail, where the people who can fix
 * an estate can read it.
 *
 * ## The reason never grants anything
 *
 * `target` is populated only from `RequestDestinationService::authorizeFinalDestination()`
 * — the same single authority as before. The reason codes are derived
 * afterwards, for reporting. A bug in the reason logic can therefore make a
 * refusal *harder* to explain; it cannot make an unauthorised request succeed.
 */
final readonly class ExistingAccountResolution
{
    /** The actor may file against this account. */
    public const AUTHORIZED = 'authorized';

    /** Nothing was typed. */
    public const NUMBER_BLANK = 'account_number_blank';

    /** No account carries this exact number. */
    public const NOT_FOUND = 'account_not_found';

    /**
     * More than one row shares the number.
     *
     * `account_number` is unique, so this is unreachable while the index holds.
     * It is reported rather than assumed away: if the index is ever relaxed,
     * this must refuse rather than pick a row.
     */
    public const AMBIGUOUS = 'account_number_ambiguous';

    /**
     * The account has no Entity, or no Classification, on its row.
     *
     * Legal state — Smart Import accepts spare stock with a classification and
     * nothing below it, because stock has no destination until a request
     * reserves it. It simply cannot be filed against: the Entity is the
     * authority a request is judged by.
     *
     * A missing Distribution Place is NOT this (owner, 2026-10-20). An account
     * with an Entity and no Place is a destination like any other.
     */
    public const WITHOUT_DESTINATION = 'account_without_destination';

    /** The account points at an entity row that is gone. */
    public const HIERARCHY_ROW_MISSING = 'account_hierarchy_row_missing';

    /** The account's stored classification disagrees with its entity's. */
    public const CLASSIFICATION_INCONSISTENT = 'account_classification_inconsistent';

    /** The actor's role holds no submission authority at all. */
    public const ACTOR_MAY_NOT_SUBMIT = 'actor_may_not_submit';

    /**
     * The account's entity is not one this actor may file for.
     *
     * The genuine scope refusal — a revoked grant, another branch's account, a
     * supervisor holding zero or several classifications, or an entity or
     * classification that has been deactivated. The only reason the customer
     * sentence "not among the branches you may use" stands for, apart from the
     * estate faults above: a Place never produces it.
     */
    public const ENTITY_OUTSIDE_SCOPE = 'entity_outside_actor_scope';

    /**
     * A NOTE on an authorised resolution, never a refusal: the account names a
     * Place that is not actively assigned to its own Entity — the Place is
     * deactivated, or the `entity_distribution_place_assignments` row for the
     * pair is inactive or absent.
     *
     * This used to refuse the request, and from the outside that refusal was
     * indistinguishable from "this device is not yours" — a Sender holding the
     * account's Entity was told the device was outside their scope because of
     * a fact about a Place (owner ruling, 2026-10-20: the Entity is the lowest
     * mandatory boundary). Now the request is filed against the Entity, without
     * the Place: an invalid pair is left off the request rather than copied
     * onto it, the account row keeps whatever it holds, and this note goes to
     * the log and the audit trail so the estate can still be repaired.
     */
    public const PLACE_NOT_SELECTABLE = 'place_not_selectable_for_entity';

    private function __construct(
        public ?AccountRequestTarget $target,
        public string $reason,
        /**
         * Which identifier column resolved the account — additive reporting
         * for the wizard's teaching line. Null on refusals and for callers
         * that predate the widening; it grants nothing and routes nothing.
         */
        public ?string $matchedBy = null,
        /**
         * `PLACE_NOT_SELECTABLE` when the account's own Place was left off an
         * authorised request, else null. Reporting only — it neither grants
         * nor refuses anything.
         */
        public ?string $placeNote = null,
    ) {}

    public static function authorized(AccountRequestTarget $target, ?string $matchedBy = null, ?string $placeNote = null): self
    {
        return new self($target, self::AUTHORIZED, $matchedBy, $placeNote);
    }

    public static function refused(string $reason): self
    {
        return new self(null, $reason);
    }

    public function isAuthorized(): bool
    {
        return $this->target !== null;
    }
}
