<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use BackedEnum;
use DateTimeInterface;

/**
 * One definition of "what would this row change about this account".
 *
 * Shared by the preview and the apply on purpose. They used to answer the question
 * separately and gave different answers: the preview called every matched row an
 * update, while the apply compared field by field and skipped rows where nothing
 * differed. A 10,000-row file with 400 identical rows previewed as 1,000 updates
 * and applied as 600 — and the whole point of a preview is that it describes the
 * apply.
 *
 * The columns live here too, so the writable set cannot drift between the class
 * that promises and the class that writes.
 */
final class AccountRowDiff
{
    /**
     * Account columns an import may write.
     *
     * Hierarchy ids are deliberately absent: they come from the resolver's answer,
     * never copied out of the row, so a file naming a foreign `classification_id`
     * cannot have it written. They are added by `fieldsFor()` from the resolution.
     */
    public const IMPORTABLE = [
        'account_name', 'type', 'device_type',
        'serial_number', 'kit_number', 'ut_number', 'acc_number',
        'service_status', 'ownership_type',
        'payment_due_date', 'payment_date',
        'financial_status', 'billing_account', 'ameen_code',
        'financial_value_amount',
        'notes',
    ];

    /**
     * Columns a file may carry and the importer deliberately does not write.
     *
     * `row_color` is operator-authored — `StarlinkAccount::CATEGORY_MANUAL` —
     * and somebody clicking in the table is the only writer it has. It is not
     * a fact about the account that a workbook could be authoritative for.
     *
     * `notes` was here too, and was moved into `IMPORTABLE`: the workbook's
     * ملاحظات column IS the operator's authoring surface for it, and a column
     * sitting in front of somebody that the importer then ignores is worse
     * than one that is not there. It is permissioned rather than free — see
     * `SmartImportScope::canWriteNotes`. The financial columns in `IMPORTABLE`
     * are permissioned the same way, on `SmartImportScope::canWriteSensitive`.
     *
     * @var list<string>
     */
    public const READ_NOT_WRITTEN = ['row_color'];

    /**
     * Columns whose blank cell means "clear it" rather than "say nothing".
     *
     * The rule everywhere else is that a blank cell changes nothing — which is
     * what lets an operator send a file describing only the columns they edited,
     * and what stops a partial export from wiping the estate.
     *
     * The account price is the exception that set the rule, and it is the
     * established Excel contract rather than a new idea: the workbook column IS
     * the record of what the account costs, so an emptied cell says the cost is
     * now nothing. `notes` joined it on the same reasoning when the workbook
     * gained a notes column — the cell is where the operator authors it, so
     * emptying the cell is how they erase it.
     *
     * `financial_value_currency` used to sit beside the amount here, because an
     * amount with no currency was not a value and the two had to be cleared
     * together. Currency was removed from this field, so the amount stands
     * alone.
     *
     * @var list<string>
     */
    public const CLEARED_BY_BLANK = ['financial_value_amount', 'notes'];

    /**
     * The one writable column that is a number.
     *
     * `65.00` and `65` are one price, and a file restating it must not read as
     * a change on every import. Every other writable column is text (or an id
     * or a date `comparable()` has already reduced), where `0012` is not `12`.
     */
    private const NUMERIC_COLUMNS = ['financial_value_amount'];

    /**
     * The columns this row would write, hierarchy included.
     *
     * Both permissions are required arguments. `$mayWriteNotes` once defaulted
     * to true, and a gate whose omission opens it is how the financial columns
     * came to be written for anybody: every caller now says what it decided.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function fieldsFor(
        array $row,
        HierarchyResolution $resolution,
        bool $mayWriteNotes,
        bool $mayWriteSensitive,
    ): array {
        $fields = array_intersect_key($row, array_flip(self::IMPORTABLE));

        /*
         * Status aliases canonicalise at the one point both Preview and Apply
         * read the row: the hamza-less `ايقاف مؤقت` lands as `إيقاف مؤقت`.
         * Anything the canonicaliser does not recognise passes through as the
         * plain operational text the workbook has always carried — the
         * canonical-six rule binds NEW vocabulary, not the estate's history.
         */
        if (isset($fields['service_status']) && is_string($fields['service_status'])) {
            $fields['service_status'] = ServiceStatus::canonical($fields['service_status'])
                ?? $fields['service_status'];
        }

        /*
         * Serials land in the lookup form every V2 reader compares on, and an
         * emptied cell lands as NULL — '' is a value to the unique index and
         * two of them would collide. The strict activation grammar is NOT
         * applied here: historic estate serials predate it, and a sync must
         * not refuse rows it has always carried.
         */
        if (array_key_exists('serial_number', $fields) && is_string($fields['serial_number'])) {
            $normalized = SerialNumber::normalize($fields['serial_number']);
            $fields['serial_number'] = $normalized === '' ? null : $normalized;
        }

        // KIT, UT and ACC follow the serial: whitespace trimmed and an emptied
        // cell stored as NULL, because each carries a UNIQUE index and two
        // empty strings collide where two NULLs do not.
        $fields = AccountIdentifier::normalizeFields($fields);

        // Notes are written through the same permission the account page
        // demands (`starlink-accounts.notes.update`). An importer that wrote
        // them regardless would be a way to edit a column you may not edit,
        // in bulk, by uploading a file.
        if (! $mayWriteNotes) {
            unset($fields['notes']);
        }

        // The financial columns, on the permission that reads them and that
        // the account page demands to write them. Removed before anything
        // compares or journals them, so a refused importer's row neither
        // writes a price nor carries the stored one into the rollback journal
        // — and a blank price cell, which otherwise CLEARS the price, is not
        // a write either.
        if (! $mayWriteSensitive) {
            $fields = array_diff_key($fields, array_flip(StarlinkAccount::sensitiveColumns()));
        }

        $fields['classification_id'] = $resolution->classificationId;
        $fields['entity_id'] = $resolution->entityId;
        $fields['distribution_place_id'] = $resolution->placeId;

        return $fields;
    }

    /**
     * The subset of `$fields` that actually differs from the account, with the
     * account's current values — empty when the row would change nothing.
     *
     * Returning the *previous* values rather than a boolean is what lets the apply
     * journal exactly the columns it touched, so a rollback restores precisely
     * those and does not clobber a concurrent edit to a neighbouring column.
     *
     * Text compares as text and the price as a number (`differs()`). This
     * used to be one loose `!=` for every column, with a note that strict
     * comparison "would behave identically". It would not: PHP compares two
     * numeric STRINGS as numbers, so `'00012345' != '12345'` is false and a
     * correction to رمز الأمين that changed only its leading zeros was
     * previewed as unchanged, skipped on apply and answered `unchanged` by the
     * row sync — with every surface reporting success.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    public static function changes(array $fields, StarlinkAccount $account): array
    {
        $before = [];

        foreach ($fields as $column => $value) {
            $existing = $account->getAttribute($column);

            if (self::differs($column, self::comparable($existing), $value)) {
                // The *raw* attribute is journalled, not the comparable form, so
                // a rollback restores what was actually there.
                $before[$column] = $existing instanceof BackedEnum ? $existing->value : $existing;
            }
        }

        return $before;
    }

    private static function differs(string $column, mixed $existing, mixed $value): bool
    {
        if (in_array($column, self::NUMERIC_COLUMNS, true)) {
            return $existing != $value;
        }

        return self::text($existing) !== self::text($value);
    }

    /**
     * A value as the text it says — an empty cell and an empty column being
     * the same nothing, as they were under the loose comparison.
     */
    private static function text(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * Reduces a model attribute to the shape a CSV cell would carry.
     *
     * Needed because the model casts: `device_type` comes back as an enum and
     * `payment_due_date` as a date object. Comparing either against a string cell
     * without this reports a difference that is not one — and for the date it does
     * so *always*, because the object stringifies with a time component
     * ("2026-01-01 00:00:00") that a `Y-m-d` cell can never match. Left alone, no
     * row carrying a due date could ever be reported as unchanged.
     */
    private static function comparable(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        // Matches AccountCsvReader::parseDate(), which normalises every accepted
        // date format to Y-m-d. One format on both sides or the comparison is
        // guesswork.
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return $value;
    }
}
