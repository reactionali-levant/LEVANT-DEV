<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One change applied to several accounts: which field, and the value.
 *
 * A closed list, each tied to the permissions the SAME change asks on one row
 * — so a bulk edit is never a way round the per-field authority of
 * `UnifiedAccountService`, and there is no "set any field on these ids".
 *
 * Account type («النوع», the `type` column — not the device type), the
 * financial status and the notes joined the list on the owner's request
 * (2026-11-15). Notes come with a mode — append a line, replace, or clear —
 * because a single text column shared by many rows has no one right answer.
 *
 * The due date, the billing account and the plan joined on the owner's
 * decisions of 2026-11-15:
 *
 * - The due date is set whole, and the billing day (`payment_date`) with it,
 *   as that date's day — the two must agree. The billing account is not
 *   touched; the preview says to review it.
 * - The billing account is set to the mailbox named, even past the
 *   75-account ceiling `BillingAccountAllocator` keeps for its own
 *   allocations: the preview says so, with the count, and staff correct it
 *   later. Never cleared in bulk.
 * - The plan LEVANT bills from is set through the one-row plan change
 *   (`AccountCommercialPlanChange`), whatever Starlink last read: employees
 *   check Starlink themselves, and the preview shows what was read.
 *
 * Still absent: identifiers (account number, name, serial, KIT, UT, ACC),
 * device type, `ameen_code`, activation data, archive and delete. Adding a
 * field here is a decision, not a convenience.
 */
final readonly class AccountBulkOperation
{
    public const SERVICE_STATUS = 'service_status';

    public const LOCATION = 'location';

    public const OWNERSHIP_TYPE = 'ownership_type';

    /** The `type` column, «النوع» on the table and in the workbook. */
    public const ACCOUNT_TYPE = 'account_type';

    public const FINANCIAL_STATUS = 'financial_status';

    public const NOTES = 'notes';

    /** `payment_due_date`, with `payment_date` set to its day. */
    public const DUE_DATE = 'due_date';

    public const BILLING_ACCOUNT = 'billing_account';

    /** The commercial plan LEVANT bills from — never a Starlink change. */
    public const PLAN = 'plan';

    public const NOTES_APPEND = 'append';

    public const NOTES_REPLACE = 'replace';

    public const NOTES_CLEAR = 'clear';

    public const NOTES_MODES = [self::NOTES_APPEND, self::NOTES_REPLACE, self::NOTES_CLEAR];

    /** The one-row notes endpoint's own ceiling, which an append may not cross. */
    public const NOTES_MAX = 5000;

    /*
     * No row colour: nobody sets a row's colour by hand any more (owner,
     * 2026-11-14). The colours already stored stay, and the table still draws
     * them; only the ways to change one are gone.
     */
    public const KINDS = [
        self::SERVICE_STATUS, self::LOCATION, self::OWNERSHIP_TYPE,
        self::ACCOUNT_TYPE, self::FINANCIAL_STATUS, self::NOTES,
        self::DUE_DATE, self::BILLING_ACCOUNT, self::PLAN,
    ];

    /**
     * The permissions the same change asks on a single row, and no others. A
     * financial status needs the sensitive-field key beside the edit key, as
     * `UnifiedAccountService::update()` asks for every financial column.
     */
    public const PERMISSIONS = [
        self::SERVICE_STATUS => [P::ACCOUNTS_SERVICE_STATUS_UPDATE],
        self::LOCATION => [P::ACCOUNTS_UPDATE_LOCATION],
        self::OWNERSHIP_TYPE => [P::ACCOUNTS_UPDATE],
        self::ACCOUNT_TYPE => [P::ACCOUNTS_UPDATE],
        self::FINANCIAL_STATUS => [P::ACCOUNTS_UPDATE, P::ACCOUNTS_SENSITIVE_VIEW],
        self::NOTES => [P::ACCOUNTS_NOTES_UPDATE],
        self::DUE_DATE => [P::ACCOUNTS_UPDATE],
        self::BILLING_ACCOUNT => [P::ACCOUNTS_UPDATE, P::ACCOUNTS_SENSITIVE_VIEW],
        // AccountCapabilities::canChangeCommercialPlan(), which apply asks again per row.
        self::PLAN => [P::ACCOUNTS_UPDATE, P::ACCOUNTS_SENSITIVE_VIEW, P::PLANS_MANAGE],
    ];

    /**
     * One operation, one page of the table: the list endpoint's own ceiling.
     * Selecting every filtered row is a later decision, not this one.
     */
    public const MAX_ROWS = 100;

    /**
     * @param  array{classification_id:int,entity_id:int,distribution_place_id:?int}|null  $location
     */
    private function __construct(
        public string $kind,
        public ?string $value,
        public ?array $location,
        /** For notes only: append, replace or clear. */
        public ?string $notesMode = null,
        /** For the plan only: the commercial plan it moves to. */
        public ?int $planId = null,
    ) {}

    /**
     * From an already shape-validated request body.
     *
     * @throws InvalidArgumentException service_status_not_approved
     */
    public static function from(string $kind, mixed $value): self
    {
        return match ($kind) {
            self::SERVICE_STATUS => self::serviceStatus((string) $value),
            self::LOCATION => new self(self::LOCATION, null, [
                'classification_id' => (int) ($value['classification_id'] ?? 0),
                'entity_id' => (int) ($value['entity_id'] ?? 0),
                // Null is a real destination (the Entity with no Place), not 0.
                'distribution_place_id' => isset($value['distribution_place_id']) ? (int) $value['distribution_place_id'] : null,
            ]),
            self::OWNERSHIP_TYPE, self::ACCOUNT_TYPE, self::FINANCIAL_STATUS => new self($kind, self::text($value), null),
            self::NOTES => self::notes($value),
            self::DUE_DATE => new self(self::DUE_DATE, self::dueDate($value), null),
            // Stored as the allocator writes it: one spelling per mailbox.
            self::BILLING_ACCOUNT => new self(self::BILLING_ACCOUNT, BillingAccountKey::parse(trim((string) $value))->value, null),
            self::PLAN => new self(self::PLAN, null, null, null, (int) $value),
            default => throw new InvalidArgumentException('invalid_bulk_operation'),
        };
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return self::PERMISSIONS[$this->kind];
    }

    /** The one bulk edit that adds rather than sets, so the one bound to its preview (AccountBulkNotesBasis). */
    public function isAppend(): bool
    {
        return $this->kind === self::NOTES && $this->notesMode === self::NOTES_APPEND;
    }

    /** The due date's day, which becomes the billing day (`payment_date`). */
    public function paymentDay(): int
    {
        return (int) substr((string) $this->value, 8, 2);
    }

    /**
     * A calendar date, `Y-m-d`, that exists: `2026-02-30` is refused, never
     * rolled into March.
     *
     * @throws InvalidArgumentException invalid_due_date
     */
    private static function dueDate(mixed $value): string
    {
        $text = trim((string) $value);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $text) : false;
        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw new InvalidArgumentException('invalid_due_date');
        }

        return $text;
    }

    /**
     * Notes as they will read after this change, for one row's current notes.
     *
     * An appended line goes on a line of its own under what is there; on an
     * empty row it is the whole note. What is already written stays as it is,
     * but for trailing blank space, so the new line does not float below a gap.
     */
    public function notesAfter(?string $current): ?string
    {
        $kept = rtrim((string) $current);

        return match ($this->notesMode) {
            self::NOTES_APPEND => $kept === '' ? $this->value : $kept."\n".$this->value,
            self::NOTES_REPLACE => $this->value,
            default => null,
        };
    }

    /**
     * Append and replace carry text; clear carries none. A blank text is no
     * text — an append of nothing or a "replace with nothing" is a clear the
     * operator did not choose — so it is refused rather than read as one.
     *
     * @throws InvalidArgumentException notes_text_required
     */
    private static function notes(mixed $value): self
    {
        $mode = (string) ($value['mode'] ?? '');
        $text = self::text($value['text'] ?? null);
        if ($mode !== self::NOTES_CLEAR && $text === null) {
            throw new InvalidArgumentException('notes_text_required');
        }

        return new self(self::NOTES, $mode === self::NOTES_CLEAR ? null : $text, null, $mode);
    }

    /**
     * A status from the approved vocabulary, canonicalised. Unlike the
     * one-row editor there is no clearing and no legacy word: a mass change
     * names a status the platform defines, or it is refused.
     */
    private static function serviceStatus(string $value): self
    {
        $canonical = ServiceStatus::canonical($value);
        if ($canonical === null) {
            throw new InvalidArgumentException(ServiceStatusTransitionService::ERR_NOT_APPROVED);
        }

        return new self(self::SERVICE_STATUS, $canonical, null);
    }

    /** Trimmed, and an empty value is no value — what the one-row form stores for a cleared field. */
    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
