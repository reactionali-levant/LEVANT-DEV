<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

/**
 * What one sync tells the extension, as structured data.
 *
 * The extension decides what to SAY from these fields and never has to parse
 * a sentence to decide what to DO. Everything here is already redacted for
 * the person asking: an account they may not operate or identify appears
 * without its number, and a field whose value they may not read appears
 * without its values.
 */
final readonly class ProviderSyncResult
{
    public const TASK_COMPLETED = 'completed';

    public const TASK_NONE = 'none';

    public const TASK_ALREADY_COMPLETED = 'already_completed';

    public const TASK_LEFT_PENDING = 'left_pending';

    /** Shadow only: a live sync of this evidence would have completed the pending item. */
    public const TASK_WOULD_COMPLETE = 'would_complete';

    /**
     * @param  array{account_number:string}|null  $account  the account synced, when the actor may operate it
     * @param  list<array{field:string,from?:mixed,to?:mixed}>  $changes
     * @param  list<string>  $warnings
     * @param  array<string,mixed>|null  $conflict  the other side of a conflict, redacted
     */
    public function __construct(
        public string $outcome,
        public string $mode,
        public bool $applied,
        public ?string $providerAccountNumber,
        public ?array $account,
        public array $changes,
        public array $warnings,
        public string $task,
        public ?array $conflict,
        public string $nextAction,
        public bool $replayed = false,
        public bool $reviewCaseOpened = false,
        /**
         * The outcome as recorded, before redaction — `account_outside_access`
         * where the person was told `account_not_found`. Never serialised; for
         * the server's own follow-up (alerts) on a fresh run only.
         */
        public ?string $recordedOutcome = null,
        public ?array $fixedPlanBinding = null,
        public ?array $serviceEndSchedule = null,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(bool $withValues = true): array
    {
        return [
            'outcome' => $this->outcome,
            'success' => ProviderSyncOutcome::isClean($this->outcome),
            'mode' => $this->mode,
            'applied' => $this->applied,
            'replayed' => $this->replayed,
            'provider_account_number' => $this->providerAccountNumber,
            'account' => $this->account,
            'changed_fields' => array_map(static fn (array $c): string => $c['field'], $this->changes),
            'changes' => $withValues
                ? $this->changes
                : array_map(static fn (array $c): array => ['field' => $c['field']], $this->changes),
            'warnings' => $this->warnings,
            'task' => $this->task,
            'conflict' => $this->conflict,
            'next_action' => $this->nextAction,
            // A replay must not present an old schedule as a fresh provider reading.
            ...(! $withValues || $this->serviceEndSchedule === null ? [] : ['service_end_schedule' => $this->serviceEndSchedule]),
            ...($this->fixedPlanBinding === null ? [] : ['fixed_plan_binding' => $withValues ? $this->fixedPlanBinding : array_diff_key($this->fixedPlanBinding, ['review_confirmation' => true])]),
        ];
    }

    /**
     * The stored answer to an operation, replayed.
     *
     * What was stored is what the caller was told, without field values, so
     * a replay repeats the outcome and the names of the changed fields and
     * never re-reads the account.
     *
     * @param  array<string,mixed>  $stored
     */
    public static function fromStored(array $stored): self
    {
        return new self(
            outcome: (string) ($stored['outcome'] ?? ''),
            mode: (string) ($stored['mode'] ?? ''),
            applied: (bool) ($stored['applied'] ?? false),
            providerAccountNumber: isset($stored['provider_account_number']) ? (string) $stored['provider_account_number'] : null,
            account: is_array($stored['account'] ?? null) ? $stored['account'] : null,
            changes: array_map(
                static fn (mixed $field): array => ['field' => (string) $field],
                (array) ($stored['changed_fields'] ?? []),
            ),
            warnings: array_values(array_map('strval', (array) ($stored['warnings'] ?? []))),
            task: (string) ($stored['task'] ?? self::TASK_NONE),
            conflict: is_array($stored['conflict'] ?? null) ? $stored['conflict'] : null,
            nextAction: (string) ($stored['next_action'] ?? ''),
            replayed: true,
            fixedPlanBinding: is_array($stored['fixed_plan_binding'] ?? null) ? $stored['fixed_plan_binding'] : null,
        );
    }

    public static function nextActionFor(string $outcome): string
    {
        return match ($outcome) {
            ProviderSyncOutcome::EXACT_MATCH, ProviderSyncOutcome::SAFE_PROVIDER_UPDATE => 'none',
            ProviderSyncOutcome::ALIAS_MISSING => 'check_login',
            ProviderSyncOutcome::PROVIDER_READ_FAILED, ProviderSyncOutcome::CONCURRENT_CHANGE => 'retry',
            ProviderSyncOutcome::TERMINAL_AMBIGUOUS => 'check_starlink',
            ProviderSyncOutcome::ACTIVATION_IN_PROGRESS => 'wait_for_activation',
            default => 'review',
        };
    }
}
