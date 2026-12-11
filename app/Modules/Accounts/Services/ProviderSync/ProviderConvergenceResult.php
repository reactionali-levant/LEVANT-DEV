<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use BackedEnum;
use DateTimeInterface;

/**
 * `ProviderConvergence`'s answer, and what each reader may be shown of it.
 *
 * Every field carries its state; the VALUES behind it are the website's to
 * give. The billing mailbox is a sensitive field, shown only to a reader of
 * those; the stored provider alias is on no website projection at all, so it
 * is compared and never shown; the plan is shown as LEVANT's package, as the
 * panel already shows it, never as the amount.
 */
final readonly class ProviderConvergenceResult
{
    /** Column => the key the Extension reads. */
    public const KEYS = [
        'account_number' => 'account_number',
        'account_name' => 'account_name',
        'acc_number' => 'acc',
        'serial_number' => 'serial',
        'kit_number' => 'kit',
        'ut_number' => 'ut',
        // The legacy selling amount and the linked commercial plan are two
        // different facts and MUST serialize under two keys. They used to share
        // 'plan' because they were mutually exclusive — a linked account always
        // dropped financial_value_amount. Once `off` mode stopped dropping it
        // (a live sync still writes it there), both reached a linked account's
        // panel at once and the second silently overwrote the first, hiding the
        // money comparison. Keeping financial on 'plan' preserves every existing
        // reader; the commercial comparison gets its own key.
        'financial_value_amount' => 'plan',
        'commercial_plan_id' => 'commercial_plan',
        'service_status' => 'service_status',
        'payment_due_date' => 'payment_due_date',
        'payment_date' => 'payment_date',
        'provider_alias' => 'provider_alias',
        'device_type' => 'device_type',
        'billing_account' => 'billing_account',
        // Not a column: Starlink's scheduled end of service against LEVANT's
        // stored schedule (ProviderConvergence::serviceEnd()).
        'service_end' => 'service_end',
    ];

    /** Values for a sensitive-field reader only. */
    private const SENSITIVE = ['billing_account'];

    /** Values no website projection shows anybody. */
    private const NEVER_SHOWN = ['provider_alias'];

    /**
     * @param  array<string,array{state:string,provider:mixed,levant:mixed,reason:?string}>  $fields  by column
     */
    private function __construct(
        public string $state,
        public ?string $reason,
        public array $fields,
    ) {}

    /** Nothing could be compared: the snapshot or the account is not settled enough to say. */
    public static function undecided(string $reason): self
    {
        return new self(ProviderConvergence::UNKNOWN, $reason, []);
    }

    /**
     * @param  array<string,array{state:string,provider:mixed,levant:mixed,reason:?string}>  $fields
     */
    public static function of(array $fields, bool $activationOwnsSome): self
    {
        $states = array_column($fields, 'state');
        $state = match (true) {
            in_array(ProviderConvergence::REVIEW, $states, true) => ProviderConvergence::REVIEW,
            // A sync would be refused while the activation owns the row:
            // "needs sync" would send somebody to press a button that cannot work.
            $activationOwnsSome => ProviderConvergence::UNKNOWN,
            in_array(ProviderConvergence::DIFFERENT, $states, true) => ProviderConvergence::MISMATCH,
            in_array(ProviderConvergence::UNKNOWN, $states, true) => ProviderConvergence::UNKNOWN,
            in_array(ProviderConvergence::SAME, $states, true) => ProviderConvergence::SYNCED,
            default => ProviderConvergence::UNKNOWN,
        };

        return new self($state, $activationOwnsSome ? ProviderConvergence::REASON_ACTIVATION : null, $fields);
    }

    /** @return array{state:string,reason:?string,fields:array<string,array<string,mixed>>} */
    public function toArray(bool $sensitive): array
    {
        $fields = [];
        foreach (self::KEYS as $column => $key) {
            if (! array_key_exists($column, $this->fields)) {
                continue;
            }
            $field = $this->fields[$column];
            $shown = ! in_array($column, self::NEVER_SHOWN, true)
                && ($sensitive || ! in_array($column, self::SENSITIVE, true));
            $fields[$key] = [
                'state' => $field['state'],
                'reason' => $field['reason'],
                'values_hidden' => ! $shown,
                'provider' => $shown ? self::display($column, $field['provider']) : null,
                'levant' => $shown ? self::display($column, $field['levant']) : null,
            ];
        }

        return ['state' => $this->state, 'reason' => $this->reason, 'fields' => $fields];
    }

    private static function display(string $column, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($column === 'financial_value_amount') {
            return ProviderPlanValue::packageFor((string) $value);
        }
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) $value);

        return $text === '' ? null : ($column === 'payment_due_date' ? substr($text, 0, 10) : $text);
    }
}
