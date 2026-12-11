<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use Carbon\CarbonImmutable;

/**
 * What the extension read off one Starlink account, and nothing it decided.
 *
 * Raw provider evidence only: the signed-in emails, the account reference and
 * name, the service line's selected terminal and subscription flags, the
 * billing day. Every LEVANT meaning — the operational number, the device type,
 * the plan value, the service status, which account this is — is derived on
 * the server from these values; the request contract refuses the derived
 * fields outright.
 *
 * ## "Absent" and "could not read" are different facts
 *
 * `readErrors` records every read the extension ATTEMPTED and failed. A field
 * that is null with no error for its source means Starlink genuinely had no
 * such value; a null behind an error means nobody knows. The derivation treats
 * the second as a refusal to decide, never as "empty" — a failed status read
 * is not a suspended device.
 */
final readonly class ProviderSnapshot
{
    public const VERSION = 1;

    /** Where a read can fail. The request validates against this list. */
    public const SOURCES = [
        'signed_in_user',
        'account',
        'account_contact',
        'service_line',
        'billing',
        'billing_contacts',
    ];

    public const TERMINAL_SELECTED = 'selected';

    public const TERMINAL_NONE = 'none';

    public const TERMINAL_AMBIGUOUS = 'ambiguous';

    public const NAME_FROM_ACCOUNT = 'provider_account';

    public const NAME_FROM_SIGNED_IN_USER = 'signed_in_user';

    /**
     * @param  list<array{source:string,email:string}>  $aliasEvidence
     * @param  array{product_id:?string,product_description:?string,subscription_reference_id?:?string,data_pool_id?:?string,delayed_data_pool_id?:?string,consume_from_pool?:?bool,end_date?:?string,can_resume_service?:?bool,active:?bool,is_suspended:?bool,is_paused:?bool,is_standby:?bool,is_standby_pending:?bool,standby_reported:bool}|null  $subscription
     * @param  list<string>  $billingMailboxes
     * @param  list<array{source:string,reason:string}>  $readErrors
     */
    public function __construct(
        public string $clientOperationId,
        public ?string $extensionVersion,
        /** When the browser read Starlink, by its own clock. Diagnosis only; not evidence. */
        public ?CarbonImmutable $observedAt,
        public ?string $providerAccountReference,
        public ?string $accountName,
        public ?string $accountNameSource,
        public array $aliasEvidence,
        public ?string $serviceLineId,
        public ?string $serviceLineAccountReference,
        public ?string $terminalStatus,
        public ?ProviderDeviceIdentity $terminal,
        public ?array $subscription,
        public ?int $billingDay,
        public ?string $billingAccountReference,
        /** Evidence carried for the record; no sync write reads the cycle yet. */
        public ?string $previousDueDate,
        public ?string $nextDueDate,
        public ?array $billingMailboxes,
        public array $readErrors,
        /**
         * The operation this sync follows — a pause, a reactivation — so a
         * change it explains is not recorded again as unexplained. Like the
         * operation id, not evidence and not part of the digest.
         */
        public ?string $correlationId = null,
        /**
         * The line's data pool (a Priority line's blocks), read with its own
         * GET — or null. `dataPoolReported` says whether the client sent the
         * key at all: an extension before 0.16.0 never does, and its retry
         * must fingerprint exactly as it did before pools were read.
         *
         * @var array{data_pool_id:string,read_error:?string,base_product_id:?string,data_product_type:?string,usage_limit_bytes:?int,automatic_top_up:?bool,recurring:list<array{product_id:string,units:int,unit_bytes:?int}>,current_cycle:list<array{product_id:string,count:int,bytes:?int,type:?string,starts_at:?string,expires_at:?string}>}|null
         */
        public ?array $dataPool = null,
        public bool $dataPoolReported = false,
        public ?string $reviewedUpgradeConfirmation = null,
        /**
         * Starlink's account suspension categories (`active-suspension-
         * categories`), read whole — or null when the read failed or nothing
         * was asked. `suspensionsReported` says whether the client sent the
         * section at all: an extension before 0.22.0 never does, and its
         * retry must fingerprint exactly as before.
         *
         * @var list<int>|null
         */
        public ?array $suspensionCategories = null,
        public bool $suspensionsReported = false,
    ) {}

    /** Starlink's category for an account held back over an unpaid bill. */
    public const SUSPENSION_BILLING = 1;

    /**
     * From a request the contract has already validated.
     *
     * @param  array<string,mixed>  $data
     */
    public static function fromValidated(array $data): self
    {
        $text = static function (mixed $value): ?string {
            if (! is_string($value)) {
                return null;
            }
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        };
        $flag = static fn (mixed $value): ?bool => is_bool($value) ? $value
            : (in_array($value, [1, '1', 'true'], true) ? true : (in_array($value, [0, '0', 'false'], true) ? false : null));

        $account = (array) ($data['account'] ?? []);
        $line = is_array($data['service_line'] ?? null) ? $data['service_line'] : null;
        $terminal = is_array($line['terminal'] ?? null) ? $line['terminal'] : null;
        $subscription = is_array($line['subscription'] ?? null) ? $line['subscription'] : null;
        $billing = is_array($data['billing'] ?? null) ? $data['billing'] : null;
        $contacts = is_array($data['billing_contacts'] ?? null) ? $data['billing_contacts'] : null;

        $evidence = [];
        foreach ((array) ($data['alias_evidence'] ?? []) as $item) {
            $email = $text($item['email'] ?? null);
            if ($email !== null) {
                $evidence[] = ['source' => (string) $item['source'], 'email' => $email];
            }
        }

        $errors = [];
        foreach ((array) ($data['read_errors'] ?? []) as $item) {
            $errors[] = ['source' => (string) $item['source'], 'reason' => (string) $item['reason']];
        }

        return new self(
            // Absent from a snapshot that only asks (account-context): it is
            // compared there, never recorded as an operation.
            clientOperationId: strtolower((string) ($data['client_operation_id'] ?? '')),
            extensionVersion: $text($data['extension_version'] ?? null),
            observedAt: $text($data['observed_at'] ?? null) === null ? null : CarbonImmutable::parse((string) $data['observed_at']),
            providerAccountReference: $text($account['provider_account_reference'] ?? null),
            accountName: $text($account['account_name'] ?? null),
            accountNameSource: $text($account['account_name_source'] ?? null),
            aliasEvidence: $evidence,
            serviceLineId: $text($line['service_line_id'] ?? null),
            serviceLineAccountReference: $text($line['account_reference_id'] ?? null),
            terminalStatus: $text($line['terminal_status'] ?? null),
            terminal: $terminal === null ? null : new ProviderDeviceIdentity(
                dishSerialNumber: $text($terminal['dish_serial_number'] ?? null),
                kitNumber: $text($terminal['kit_number'] ?? null),
                userTerminalId: $text($terminal['user_terminal_id'] ?? null),
                accountReferenceId: $text($line['account_reference_id'] ?? null),
            ),
            subscription: $subscription === null ? null : [
                'product_id' => $text($subscription['product_id'] ?? null),
                'product_description' => $text($subscription['product_description'] ?? null),
                ...(array_key_exists('subscription_reference_id', $subscription)
                    ? ['subscription_reference_id' => $text($subscription['subscription_reference_id'])]
                    : []),
                ...(array_key_exists('delayed_product_id', $subscription)
                    ? ['delayed_product_id' => $text($subscription['delayed_product_id'])]
                    : []),
                // Only when sent, like the reference: an older extension's
                // snapshot keeps its old shape, and its old fingerprint.
                ...(array_key_exists('data_pool_id', $subscription)
                    ? ['data_pool_id' => $text($subscription['data_pool_id'])]
                    : []),
                ...(array_key_exists('delayed_data_pool_id', $subscription)
                    ? ['delayed_data_pool_id' => $text($subscription['delayed_data_pool_id'])]
                    : []),
                ...(array_key_exists('consume_from_pool', $subscription)
                    ? ['consume_from_pool' => $flag($subscription['consume_from_pool'])]
                    : []),
                ...self::stopScheduleEvidence($subscription),
                'active' => $flag($subscription['active'] ?? null),
                'is_suspended' => $flag($subscription['is_suspended'] ?? null),
                'is_paused' => $flag($subscription['is_paused'] ?? null),
                'is_standby' => $flag($subscription['is_standby'] ?? null),
                'is_standby_pending' => $flag($subscription['is_standby_pending'] ?? null),
                // An extension before 0.8.0 sends neither key. That is "not
                // reported", which is not the same fact as a flag Starlink
                // sent and nobody could read.
                'standby_reported' => array_key_exists('is_standby', $subscription) || array_key_exists('is_standby_pending', $subscription),
            ],
            billingDay: is_int($billing['billing_day_of_month'] ?? null) ? $billing['billing_day_of_month']
                : (is_numeric($billing['billing_day_of_month'] ?? null) ? (int) $billing['billing_day_of_month'] : null),
            billingAccountReference: $text($billing['account_reference'] ?? null),
            previousDueDate: $text($billing['previous_due_date'] ?? null),
            nextDueDate: $text($billing['next_due_date'] ?? null),
            billingMailboxes: $contacts === null ? null : array_values(array_filter(array_map(
                static fn (mixed $m): ?string => is_string($m) && trim($m) !== '' ? strtolower(trim($m)) : null,
                (array) ($contacts['mailboxes'] ?? []),
            ))),
            readErrors: $errors,
            correlationId: $text($data['correlation_id'] ?? null) === null ? null : strtolower((string) $data['correlation_id']),
            dataPool: self::dataPoolFrom($data['data_pool'] ?? null, $text),
            dataPoolReported: array_key_exists('data_pool', $data),
            reviewedUpgradeConfirmation: $text($data['reviewed_upgrade_confirmation'] ?? null),
            suspensionCategories: self::suspensionCategoriesFrom($data['suspensions'] ?? null),
            suspensionsReported: array_key_exists('suspensions', $data),
        );
    }

    /**
     * The categories as read, sorted and without the enum's "none" — or null
     * when the read failed or carried none.
     *
     * @return list<int>|null
     */
    private static function suspensionCategoriesFrom(mixed $section): ?array
    {
        if (! is_array($section) || ($section['read_error'] ?? null) !== null || ! is_array($section['categories'] ?? null)) {
            return null;
        }
        $categories = array_values(array_unique(array_filter(
            array_map('intval', $section['categories']),
            static fn (int $category): bool => $category !== 0,
        )));
        sort($categories);

        return $categories;
    }

    /**
     * Starlink states, by its own number, that it holds the account over an
     * unpaid bill — the test its «disabled due to a billing issue» banner
     * makes. Read, and read whole; anything less is not that evidence.
     */
    public function reportsBillingSuspension(): bool
    {
        return $this->suspensionCategories !== null && in_array(self::SUSPENSION_BILLING, $this->suspensionCategories, true);
    }

    /**
     * The pool as the contract validated it, every entry typed. Integers stay
     * integers: Starlink counts bytes, and 411 290 322 581 is not a float.
     *
     * @param  callable(mixed):?string  $text
     * @return array<string,mixed>|null
     */
    private static function dataPoolFrom(mixed $pool, callable $text): ?array
    {
        if (! is_array($pool) || $text($pool['data_pool_id'] ?? null) === null) {
            return null;
        }
        $int = static fn (mixed $value): ?int => is_int($value) ? $value : (is_numeric($value) && (string) (int) $value === (string) $value ? (int) $value : null);

        // A pool said to be read states both lists, even empty. One missing
        // is a read nobody can vouch for — unread, never "no blocks".
        $readError = $text($pool['read_error'] ?? null)
            ?? (is_array($pool['recurring'] ?? null) && is_array($pool['current_cycle'] ?? null) ? null : 'incomplete');

        return [
            'data_pool_id' => (string) $text($pool['data_pool_id']),
            'read_error' => $readError,
            'base_product_id' => $text($pool['base_product_id'] ?? null),
            'data_product_type' => $text($pool['data_product_type'] ?? null),
            'usage_limit_bytes' => $int($pool['usage_limit_bytes'] ?? null),
            'automatic_top_up' => is_bool($pool['automatic_top_up'] ?? null) ? $pool['automatic_top_up'] : null,
            'recurring' => array_values(array_map(static fn (array $block): array => [
                'product_id' => (string) $block['product_id'],
                'units' => (int) $int($block['units'] ?? 0),
                'unit_bytes' => $int($block['unit_bytes'] ?? null),
            ], array_filter((array) ($pool['recurring'] ?? []), 'is_array'))),
            'current_cycle' => array_values(array_map(static fn (array $block): array => [
                'product_id' => (string) $block['product_id'],
                'count' => (int) $int($block['count'] ?? 0),
                'bytes' => $int($block['bytes'] ?? null),
                'type' => $text($block['type'] ?? null),
                'starts_at' => $text($block['starts_at'] ?? null),
                'expires_at' => $text($block['expires_at'] ?? null),
            ], array_filter((array) ($pool['current_cycle'] ?? []), 'is_array'))),
        ];
    }

    /** The pool was read, and read whole: a failed read is not "no blocks". */
    public function dataPoolReadable(): bool
    {
        return $this->dataPool !== null && $this->dataPool['read_error'] === null;
    }

    /**
     * The billing day as THIS line's evidence, raw as Starlink states it, or
     * null. The refusals are `ProviderEvidenceInterpreter::billingDay()`'s,
     * which writes the due date from it: a billing read that failed, and a
     * billing document about another account (a login holding several) —
     * judged against the line's reference, or the account's when the line
     * gave none, and not at all when the two disagree.
     */
    public function billingDayForLine(): ?int
    {
        if ($this->readFailed('billing') || $this->billingDay === null) {
            return null;
        }
        $line = $this->serviceLineAccountReference;
        $account = $this->providerAccountReference;
        $reference = $line !== null && $account !== null && strcasecmp($line, $account) !== 0 ? null : ($line ?? $account);
        if ($this->billingAccountReference !== null && $reference !== null
            && strcasecmp($this->billingAccountReference, $reference) !== 0) {
            return null;
        }

        return $this->billingDay;
    }

    /** Did the extension try to read this source and fail? */
    public function readFailed(string $source): bool
    {
        foreach ($this->readErrors as $error) {
            if ($error['source'] === $source) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function aliasEmails(): array
    {
        return array_map(static fn (array $e): string => $e['email'], $this->aliasEvidence);
    }

    /** Optional keys retain old-client fingerprints and never turn unread into absence. */
    private static function stopScheduleEvidence(array $subscription): array
    {
        $out = [];
        if (array_key_exists('end_date', $subscription)) {
            $value = $subscription['end_date'];
            if ($value === null) {
                $out['end_date'] = null;
            } elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/', $value)) {
                try {
                    $date = CarbonImmutable::parse($value);
                    $errors = CarbonImmutable::getLastErrors();
                    if (! is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                        $out['end_date'] = $date->utc()->toISOString();
                    }
                } catch (\Throwable) {
                    // Invalid direct callers remain unread, never a cancellation.
                }
            }
        }
        if (array_key_exists('can_resume_service', $subscription)
            && (is_bool($subscription['can_resume_service']) || $subscription['can_resume_service'] === null)) {
            $out['can_resume_service'] = $subscription['can_resume_service'];
        }

        return $out;
    }

    /**
     * A fingerprint of the evidence, for recognising a retry.
     *
     * The operation id, the correlation id, the client's version and the
     * observation time are left out: a retry carries the same id by definition, and the question this
     * answers is whether the EVIDENCE is the same — a retry that re-read an
     * unchanged account is the same evidence at a later minute. Keys are sorted at every level so key order in the
     * JSON cannot make one snapshot look like two.
     */
    public function digest(): string
    {
        $evidence = $this->evidenceDigest();

        return $this->reviewedUpgradeConfirmation === null ? $evidence
            : hash('sha256', $evidence.':review:'.$this->reviewedUpgradeConfirmation);
    }

    public function evidenceDigest(): string
    {
        $canonical = [
            'account' => [$this->providerAccountReference, $this->accountName, $this->accountNameSource],
            'alias' => $this->aliasEvidence,
            'line' => [
                $this->serviceLineId,
                $this->serviceLineAccountReference,
                $this->terminalStatus,
                $this->terminal === null ? null : [
                    $this->terminal->dishSerialNumber,
                    $this->terminal->kitNumber,
                    $this->terminal->userTerminalId,
                ],
                $this->digestedSubscription(),
            ],
            'billing' => [
                $this->billingDay,
                $this->billingAccountReference,
                $this->previousDueDate,
                $this->nextDueDate,
                $this->billingMailboxes,
            ],
            'errors' => $this->readErrors,
        ];
        if ($this->dataPoolReported) {
            $canonical['data_pool'] = $this->dataPool;
        }
        if ($this->suspensionsReported) {
            $canonical['suspensions'] = $this->suspensionCategories;
        }

        return hash('sha256', (string) json_encode(self::sorted($canonical), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The subscription as the digest reads it. The Standby flags are left out
     * when the client did not report them, so a retry from an older extension
     * fingerprints exactly as it did before the flags existed.
     *
     * @return array<string,mixed>|null
     */
    private function digestedSubscription(): ?array
    {
        if ($this->subscription === null) {
            return null;
        }

        $subscription = $this->subscription;
        if (! $subscription['standby_reported']) {
            unset($subscription['is_standby'], $subscription['is_standby_pending']);
        }
        unset($subscription['standby_reported']);

        return $subscription;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sorted($item);
            }
        }

        return $value;
    }
}
