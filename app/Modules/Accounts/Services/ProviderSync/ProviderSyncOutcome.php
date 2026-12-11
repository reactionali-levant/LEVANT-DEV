<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

/**
 * The stable machine codes a direct sync can end in.
 *
 * These are for the API, the audit trail and the review queue. They are never
 * the employee's message — the extension turns them into sentences.
 */
final class ProviderSyncOutcome
{
    /** The account already matches what Starlink reports. Nothing to write. */
    public const EXACT_MATCH = 'exact_match';

    /** The account was (or in shadow, would be) updated from Starlink. */
    public const SAFE_PROVIDER_UPDATE = 'safe_provider_update';

    /** The alias names an account LEVANT does not have, and the device is registered under another number. */
    public const NUMBER_MISMATCH = 'number_mismatch';

    /** The alias names account A, and the device is registered on account B. */
    public const NUMBER_COLLISION = 'number_collision';

    /** The device's own identifiers name different LEVANT accounts. */
    public const DEVICE_IDENTITY_CONFLICT = 'device_identity_conflict';

    /** An identifier the write would set is held by another account. */
    public const IDENTIFIER_CONFLICT = 'identifier_conflict';

    /** The dish serial says one device type and the account stores the other. */
    public const DEVICE_TYPE_CONFLICT = 'device_type_conflict';

    /**
     * The account already carries a physical device, and Starlink shows one
     * that matches it on no identifier at all — serial, KIT and UT all
     * different or unknown to the account. A device is never replaced
     * automatically; a person decides whether the dish was swapped.
     */
    public const PHYSICAL_DEVICE_MISMATCH = 'physical_device_mismatch';

    /** No LEVANT account carries the alias's number, and no identifier matches any account. */
    public const ACCOUNT_NOT_FOUND = 'account_not_found';

    /** The signed-in logins name more than one operational number. */
    public const ALIAS_AMBIGUOUS = 'alias_ambiguous';

    /** No company login among the signed-in emails. */
    public const ALIAS_MISSING = 'alias_missing';

    /** A read the decision depends on failed in the browser. Not the same as "empty". */
    public const PROVIDER_READ_FAILED = 'provider_read_failed';

    /** The service line has several active terminals and nothing to choose between them. */
    public const TERMINAL_AMBIGUOUS = 'terminal_ambiguous';

    /** An activation job owns the account right now; the write would race it. */
    public const ACTIVATION_IN_PROGRESS = 'activation_in_progress';

    /** The accounts involved changed while the decision was being taken. Safe to retry. */
    public const CONCURRENT_CHANGE = 'concurrent_change';

    /**
     * Internal only: the alias names an account the person may not operate.
     *
     * Recorded on the run and in the audit row; the person is told
     * ACCOUNT_NOT_FOUND, the same answer as an account that does not exist.
     */
    public const ACCOUNT_OUTSIDE_ACCESS = 'account_outside_access';

    /** Outcomes that leave a durable case for somebody to reconcile. */
    public const REVIEWABLE = [
        self::NUMBER_MISMATCH,
        self::NUMBER_COLLISION,
        self::DEVICE_IDENTITY_CONFLICT,
        self::IDENTIFIER_CONFLICT,
        self::DEVICE_TYPE_CONFLICT,
        self::PHYSICAL_DEVICE_MISMATCH,
        self::ACCOUNT_NOT_FOUND,
        self::ALIAS_AMBIGUOUS,
    ];

    /** The two outcomes in which Starlink and LEVANT describe one account. */
    public const CLEAN = [self::EXACT_MATCH, self::SAFE_PROVIDER_UPDATE];

    public static function isClean(string $outcome): bool
    {
        return in_array($outcome, self::CLEAN, true);
    }

    public static function isReviewable(string $outcome): bool
    {
        return in_array($outcome, self::REVIEWABLE, true);
    }
}
