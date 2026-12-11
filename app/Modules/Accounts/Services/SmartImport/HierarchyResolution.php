<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

/**
 * Where one row's account belongs once the file and the estate are both read.
 *
 * Immutable and total: either the three effective ids are known, or
 * `blockedReason` says why the row cannot be placed at all, or a `proposed*`
 * name says what has to be created first.
 *
 * ## The ids are effective, not literal
 *
 * They are what the account should end up with, which is not the same as what
 * the file said. A blank cell keeps whatever the account already has — that is
 * the single change that turned thousands of "التصنيف مفقود" refusals into
 * ordinary rows — so a resolution for an existing account routinely carries ids
 * the file never mentioned. The writer sets all three unconditionally and the
 * diff decides whether anything moved; a value that was merely preserved is
 * identical to what is stored and reads as no change.
 *
 * ## Incompleteness is a state, not a fault
 *
 * A Classification with no Entity, an Entity with no Place, an account with
 * none of the three: all of these are things the estate actually holds and the
 * schema actually permits, so none of them is refused. What IS refused is a
 * hierarchy that cannot be represented or cannot be told apart — an ambiguous
 * name, a place in another branch, a creation this actor may not make.
 */
final readonly class HierarchyResolution
{
    // ---- blocked reasons ---------------------------------------------------
    //
    // Machine-readable, stable, and safe to show a caller — none of them names
    // a record the actor may not see.

    /**
     * A public code nobody holds, with no name to propose a place from.
     *
     * The one remaining "not found": a code is an exact reference, so a code
     * that resolves to nothing is a fault in the file rather than a gap in the
     * estate.
     */
    public const PLACE_NOT_FOUND = 'distribution_place_not_found';

    public const REQUIRES_ADMIN = 'requires_admin_hierarchy_creation';

    public const CLASSIFICATION_SCOPE = 'classification_scope_violation';

    public const PLACE_SCOPE = 'distribution_place_scope_violation';

    public const CODE_NAME_CONFLICT = 'distribution_place_code_name_conflict';

    public const INACTIVE_HIERARCHY = 'inactive_hierarchy';

    public const AMBIGUOUS = 'ambiguous_exact_match';

    public const INVALID_PUBLIC_CODE = 'invalid_public_code';

    /**
     * The row states a blank parent and a named child in the same breath.
     *
     * `Classification = blank, Entity = "الفرع الثاني"` asserts both "this
     * account belongs to no company" and "this account is in that branch". No
     * row can be both, so there is no write that honours the file.
     *
     * Refused rather than reconciled, and the two reconciliations are worth
     * naming because each was the behaviour at some point:
     *
     *  * taking the parent from the child would infer an access-control
     *    boundary from a name — forbidden here from the beginning;
     *  * clearing the parent and dropping the child discards an explicit
     *    instruction silently, which is what made this a bug rather than a
     *    preference.
     *
     * Only for an **instructed** blank. A file with no Classification column is
     * silent about classifications, not asserting the account has none, so a
     * named Entity there still resolves under what the account holds. That
     * distinction is the whole reason the readers report column presence.
     */
    public const CONTRADICTORY_HIERARCHY = 'contradictory_hierarchy';

    public const MALFORMED_ROW = 'malformed_row';

    // ---- warnings ----------------------------------------------------------
    //
    // A warning never stops an apply. It records a decision the operator would
    // otherwise have to infer from the result.

    /**
     * The file has no column for this level at all, so the account kept what it had.
     *
     * Preservation is now the **narrow** case rather than the common one. It
     * means the file was silent about a level — a CSV with no `التصنيف` column
     * says nothing about classifications and must not be read as clearing them.
     *
     * The account workbook is never silent: it carries all three columns by
     * contract, so a blank cell there is an instruction and produces
     * `WARN_CLEARED_BY_BLANK` instead.
     */
    public const WARN_PRESERVED = 'hierarchy_preserved_from_account';

    /**
     * The column was there, the cell was blank, and the account's value was cleared.
     *
     * The workbook is the source of truth for the data it carries. A blank cell
     * in a column the file HAS is the operator saying "this account has no
     * branch", and preserving the old value would make the estate disagree with
     * the sheet it is supposed to mirror — silently, and in the direction
     * nobody can see.
     *
     * Distinguished from `WARN_PRESERVED` by column presence and nothing else,
     * because those are genuinely different statements: an absent column is an
     * omission, an empty cell is an instruction.
     */
    public const WARN_CLEARED_BY_BLANK = 'hierarchy_cleared_by_blank';

    /**
     * A Place was named with no Entity to resolve it against, so the Place was
     * not written.
     *
     * Not a block. A Place is resolved and created *inside* an Entity — that is
     * what stops a shared Place from implying one — and an account with no
     * Entity has nothing to hang it from. Inventing an Entity from a Place name
     * is the one repair that must never happen, so the rest of the row is
     * applied and this is reported.
     */
    public const WARN_PLACE_NEEDS_ENTITY = 'distribution_place_needs_entity';

    /**
     * An Entity was named with no Classification to resolve it under.
     *
     * The same Entity name may exist in several Classifications, so there is
     * nothing to match it against and nothing safe to create it beneath. The
     * account is still written; the branch is not guessed.
     */
    public const WARN_ENTITY_NEEDS_CLASSIFICATION = 'entity_needs_classification';

    /**
     * The row moved the account to a different branch, and the part of its old
     * hierarchy that the file did not restate could not come with it.
     *
     * An Entity belongs to one Classification and a Place is reached through one
     * Entity, so carrying either across a move would leave the account pointing
     * at a branch it is no longer in. Cleared rather than kept, and said.
     */
    public const WARN_RESET_BY_MOVE = 'hierarchy_reset_by_move';

    private function __construct(
        public ?int $classificationId,
        public ?int $entityId,
        public ?int $placeId,
        public ?string $blockedReason,
        public ?string $proposedClassification,
        public ?string $proposedEntity,
        public ?string $proposedPlace,
        /**
         * The Place resolved, and this Entity is not linked to it yet.
         *
         * A Place may serve many Entities (`entity_distribution_place_assignments`),
         * so reaching one that exists is not the same as being allowed to use it.
         * The apply adds the link; the preview reports it as a hierarchy action.
         */
        public bool $needsPlaceAssignment,
        /** @var list<string> */
        public array $warnings,
    ) {}

    /**
     * Everything the row needs already exists and the actor may use it.
     *
     * @param  list<string>  $warnings
     */
    public static function resolved(
        ?int $classificationId,
        ?int $entityId,
        ?int $placeId,
        bool $needsPlaceAssignment = false,
        array $warnings = [],
    ): self {
        return new self(
            $classificationId, $entityId, $placeId, null, null, null, null,
            $needsPlaceAssignment, $warnings,
        );
    }

    /**
     * Something named in the file does not exist yet, and creating it is a
     * proposal rather than a decision.
     *
     * The ids that DID resolve are carried through, because a plan to create a
     * place needs to know which entity it goes under.
     *
     * @param  list<string>  $warnings
     */
    public static function proposes(
        ?int $classificationId,
        ?int $entityId,
        ?string $proposedClassification,
        ?string $proposedEntity,
        ?string $proposedPlace,
        array $warnings = [],
    ): self {
        return new self(
            $classificationId, $entityId, null, null,
            $proposedClassification, $proposedEntity, $proposedPlace,
            false, $warnings,
        );
    }

    public static function blocked(string $reason): self
    {
        return new self(null, null, null, $reason, null, null, null, false, []);
    }

    public function isBlocked(): bool
    {
        return $this->blockedReason !== null;
    }

    /** True when applying this row would first have to create or link something. */
    public function needsCreation(): bool
    {
        return $this->proposedClassification !== null
            || $this->proposedEntity !== null
            || $this->proposedPlace !== null
            || $this->needsPlaceAssignment;
    }

    /** True when the row can be written exactly as it stands. */
    public function isFullyResolved(): bool
    {
        return ! $this->isBlocked() && ! $this->needsCreation();
    }
}
