<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * A line Starlink holds suspended without being paused — the read LEVANT
 * writes NO service status for (`ProviderEvidenceInterpreter`).
 *
 * Starlink suspends a line on its own: an unpaid bill, identity checks, an
 * unsigned letter of authority, its own staff. None is a stop anybody at the
 * company made — employees stop a line through the Extension, which Starlink
 * reports as paused or ended (owner, 2026-11-15) — so none is «إيقاف مؤقت»,
 * and none is service either. Two kinds:
 *
 *     billing      Starlink's billing category (1) read in the same snapshot:
 *                  a hold over an unpaid bill (team lead, 2026-11-14)
 *     unconfirmed  anything less — another category, none, a failed read, an
 *                  Extension before 0.22.0 that never reads the categories, or
 *                  a stopped line whose suspension flag could not be read
 *
 * `evidence` says which, for the record and for the team's review:
 * `billing_category`, `other_category`, `no_category`, `read_failed`,
 * `not_reported`, `flag_unreadable`.
 */
final readonly class ProviderSuspension
{
    public const KIND_BILLING = 'billing';

    public const KIND_UNCONFIRMED = 'unconfirmed';

    public const EVIDENCE_BILLING_CATEGORY = 'billing_category';

    public const EVIDENCE_OTHER_CATEGORY = 'other_category';

    public const EVIDENCE_NO_CATEGORY = 'no_category';

    public const EVIDENCE_READ_FAILED = 'read_failed';

    public const EVIDENCE_NOT_REPORTED = 'not_reported';

    public const EVIDENCE_FLAG_UNREADABLE = 'flag_unreadable';

    /**
     * @param  list<int>|null  $categories  Starlink's categories as read, or null when they were not
     */
    private function __construct(
        public string $kind,
        public string $evidence,
        public ?array $categories,
    ) {}

    /**
     * @param  list<int>  $categories
     */
    public static function billing(array $categories): self
    {
        return new self(self::KIND_BILLING, self::EVIDENCE_BILLING_CATEGORY, $categories);
    }

    /**
     * @param  list<int>|null  $categories
     */
    public static function unconfirmed(string $evidence, ?array $categories): self
    {
        return new self(self::KIND_UNCONFIRMED, $evidence, $categories);
    }

    public function isBilling(): bool
    {
        return $this->kind === self::KIND_BILLING;
    }

    /** The categories as the event keeps them: `2,3`, or null. */
    public function categoryList(): ?string
    {
        return $this->categories === null || $this->categories === [] ? null : implode(',', $this->categories);
    }
}
