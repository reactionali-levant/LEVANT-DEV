<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Apply a manually-executed commercial plan change to the LEVANT account —
 * operator-confirmed, NEVER provider-verified.
 *
 * ## Why this exists, separate from provider execution
 *
 * An operator can change a customer's plan on Starlink by hand. When they then
 * press the EXISTING «تم التغيير» button, the request's authorized target plan
 * must take effect on the LEVANT account — its `commercial_plan_id` and its one
 * frozen price — exactly as a reactivation's «تم» moves the service status.
 * Before this, a manual plan change closed the request and queued Data Entry
 * but left the account's commercial plan untouched, so LEVANT kept billing and
 * showing the OLD plan until a provider sync happened to read the new one.
 *
 * This is the COMMERCIAL half only. It does not call Starlink, invent a product
 * id, create an `intake_plan_change_executions` row, or enable any provider
 * write. The automated provider path (`PlanChangeExecutionService`) keeps every
 * one of its safety checks and its own provider-verified account write; this
 * never runs there and never claims its evidence.
 *
 * ## It writes the SAME fields as a verified execution, from the SAME frozen
 * ## selection — re-validated, never re-derived
 *
 * The target plan and the frozen price/quote come from the request's immutable
 * `commercial_selection` (frozen at filing by `CustomerPlanSelection`). They are
 * re-validated here against the catalog — the price/quote must still belong to
 * the target plan and still carry the sell price the requester was shown — so a
 * price that moved, or a tampered selection, is REFUSED (the completion rolls
 * back) rather than applied. An account is billed from ONE frozen price: a fixed
 * plan's version, or a configuration's quote, never both — the same rule the
 * provider path keeps.
 *
 * A pure legacy pair has no catalog identity or price. Per the 2026-11-08
 * owner ruling, its timing-less completion is immediate: update only package
 * and a confirmation marker, preserving provider evidence and financial values.
 * Already-linked standard legacy agreements also use the separately approved
 * USD 65/130 commercial-price bridge; other bindings never get an inferred price.
 * The marker distinguishes it from old activation snapshots for future requests.
 *
 * ## Effective date
 *
 * Only an `immediate` change is applied here: pressing «تم التغيير» on an
 * immediate request means the plan is in effect now. A `next_cycle` change is
 * not yet in effect, and scheduled commercial writes are unproven and OFF in
 * the automated path; applying one now would misstate the account's current
 * plan and its billing. Such a request still completes and still owes Data
 * Entry — the account write is deferred, not performed. (A data-block
 * configuration change is always `next_cycle`, so it defers here too.)
 *
 * ## The later-sync discrepancy is handled, not silent
 *
 * A provider sync writes an `account_provider_plan_readings` row, never
 * `commercial_plan_id`, so it cannot silently overwrite what this set. When a
 * later reading disagrees with the operator-confirmed plan, that divergence
 * surfaces as `differs` in `intake:provider-plan-mismatches`, the same way a
 * provider-verified write's would.
 *
 * Runs inside the completion's transaction, which already holds the request row
 * and the account row (now an exclusive lock, because this writes it).
 */
final readonly class ManualCommercialPlanApplication
{
    public function __construct(
        private AuditLogger $audit,
        private PlanChangeExecutionService $executions,
        private PlanChangeIntentResolver $intents,
        private LegacyManualCommercialSelection $legacyCommercial,
        private AccountCommercialPlanHistory $history,
    ) {}

    public const OUTCOME_APPLIED = 'applied';

    public const OUTCOME_DEFERRED_NEXT_CYCLE = 'deferred_next_cycle';

    public const OUTCOME_SKIPPED_LEGACY = 'skipped_legacy';

    public const OUTCOME_ALREADY_VERIFIED = 'already_applied_by_verified_execution';

    /**
     * Apply the request's frozen commercial selection to the account.
     *
     * @return array{outcome:string,fields:array<string,int|string|null>} what was done,
     *                                                                    for the completion audit
     *
     * @throws ValidationException when a present selection no longer validates —
     *                             nothing is written and the completion rolls back
     */
    public function apply(IntakeSubmission $submission, StarlinkAccount $account, User $actor): array
    {
        if (DB::transactionLevel() === 0 || $submission->command !== 'plan_change'
            || $submission->status !== IntakeSubmission::STATUS_DONE) {
            throw new LogicException('A manual commercial plan application belongs to its authorized completion transaction.');
        }

        $payload = is_array($submission->payload) ? $submission->payload : [];
        $selection = is_array($payload['commercial_selection'] ?? null) ? $payload['commercial_selection'] : null;
        $targetPlanId = filter_var($payload['target_plan_id'] ?? null, FILTER_VALIDATE_INT);

        // A legacy pair never supplies a commercial plan or frozen price.
        // Only its own explicitly immediate package snapshot can be applied.
        if ($selection === null || $targetPlanId === false) {
            // Owner ruling (2026-11-08): the original two-package workflow has
            // no scheduled changes. Its existing timing-less completion means
            // effective now. Explicit scheduled payloads still never apply early;
            // only the separately approved standard-legacy bridge may update
            // an existing commercial binding; never invent a custom price.
            if (! array_key_exists('commercial_selection', $payload) && ! array_key_exists('target_plan_id', $payload)
                && ! array_key_exists('current_plan_id', $payload)
                && ($payload['plan_change_timing'] ?? 'immediate') === 'immediate') {
                return $this->applyImmediateLegacy($submission, $account, $actor, $payload);
            }

            return ['outcome' => self::OUTCOME_SKIPPED_LEGACY, 'fields' => []];
        }

        // A provider-VERIFIED execution of THIS request, at its CURRENT revision,
        // already applied the account (PlanChangeExecutionService::apply*), and
        // that write is provider-verified, not operator-confirmed. The completion
        // that follows (e.g. the agent's verified-evidence `done`) must neither
        // re-apply it nor reject it as stale. The predicate is the canonical,
        // revision-scoped `verifiedFor()`, so a conversion that bumped the
        // revision and replaced the payload leaves an OLDER verified execution
        // with no standing here — its target would not be applied under the
        // guise of "already done". The verified execution must also match THIS
        // account, target and frozen selection — never a generic
        // account-equals-target — so an unrelated stale request is still refused.
        $verified = $this->executions->verifiedFor($submission);
        if ($verified !== null
            && (int) $verified->starlink_account_id === (int) $account->id
            && (int) $verified->target_plan_id === (int) $targetPlanId
            && $this->selectionMatches(is_array($verified->commercial_selection) ? $verified->commercial_selection : null, $selection)) {
            return ['outcome' => self::OUTCOME_ALREADY_VERIFIED, 'fields' => []];
        }

        // Not yet in effect: deferred, never applied early (see the class note).
        if (($selection['plan_change_timing'] ?? null) !== 'immediate') {
            return ['outcome' => self::OUTCOME_DEFERRED_NEXT_CYCLE, 'fields' => []];
        }

        // Stale-request guard. The request records the plan it was filed FROM
        // (`current_plan_id`). If the account's commercial plan has since moved
        // — a prior completion applied another change, so the account is no
        // longer on that plan — applying this request's target over it would
        // write a change from a state that no longer exists. Refuse, so two
        // overlapping requests cannot both land. An account with no commercial
        // plan yet (a first manual change from a legacy baseline) has nothing to
        // be stale against and is allowed to establish one.
        $filedFrom = filter_var($payload['current_plan_id'] ?? null, FILTER_VALIDATE_INT);
        if ($account->commercial_plan_id !== null && $filedFrom !== false
            && (int) $account->commercial_plan_id !== (int) $filedFrom) {
            throw ValidationException::withMessages([
                'status' => 'تغيّرت باقة الحساب الحالية منذ تقديم الطلب (طُبِّق تغيير آخر). راجع الطلب ثم أعد المحاولة؛ لم يُحفَظ أي تغيير.',
            ]);
        }

        $fields = CustomerPlanSelection::isConfiguration($selection)
            ? $this->quoteFields((int) $targetPlanId, $selection)
            : $this->priceFields((int) $targetPlanId, $selection);

        $before = [
            'previous_plan_id' => $account->commercial_plan_id,
            'previous_price_id' => $account->commercial_plan_price_id,
            'previous_quote_id' => $account->commercial_price_quote_id,
        ];

        // A lifecycle write, like the provider path's: the model's observers are
        // for domain transitions this is not making.
        $planBefore = AccountCommercialPlanHistory::stateOf($account);
        $account->forceFill($fields)->saveQuietly();
        $this->history->record($account, $planBefore, AccountCommercialPlanHistory::SOURCE_PLAN_CHANGE_COMPLETION, (string) $submission->reference, $actor);

        $this->audit->success('accounts', 'account.commercial_plan_set_manually', $actor, [
            'account_id' => $account->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'plan_id' => $fields['commercial_plan_id'],
            'price_id' => $fields['commercial_plan_price_id'],
            'quote_id' => $fields['commercial_price_quote_id'],
            // The distinction that must never blur: this is the operator's word
            // that the change was made, not a provider-verified read of it.
            'verification' => 'operator_confirmed',
            'channel' => 'manual_completion',
        ] + $before);

        return ['outcome' => self::OUTCOME_APPLIED, 'fields' => $fields];
    }

    /**
     * Apply legacy state and, for already-linked standard agreements only, the
     * explicitly approved target catalog price. Never change provider-derived money.
     * The caller holds the account-before-request locks and its authorization.
     *
     * @param  array<string,mixed>  $payload
     * @return array{outcome:string,fields:array<string,int|string|null>}
     */
    private function applyImmediateLegacy(IntakeSubmission $submission, StarlinkAccount $account, User $actor, array $payload): array
    {
        $intent = PlanChangeIntent::fromPayload($payload);
        if ($intent === null || $intent->isCommercial()) {
            throw ValidationException::withMessages([
                'status' => 'بيانات الباقة في الطلب غير مكتملة أو غير صالحة. راجع الطلب قبل إنهائه؛ لم يُحفَظ أي تغيير.',
            ]);
        }
        if ($submission->identifier_type !== 'account_number'
            || trim((string) $submission->identifier_value) !== (string) $account->account_number) {
            throw ValidationException::withMessages([
                'status' => 'تغيّرت بيانات باقة الحساب أو لم تعد تطابق الطلب. راجع الطلب قبل الإنهاء؛ لم يُحفَظ أي تغيير.',
            ]);
        }

        // Match the same state used at filing, not an old activation snapshot.
        // A verified execution of this exact revision may already have moved
        // the provider state to the target while leaving the display stale.
        $current = $this->intents->resolve($account)?->currentPackage;
        $verified = $this->executions->verifiedFor($submission);
        $ownVerified = $verified !== null
            && (int) $verified->starlink_account_id === (int) $account->id
            && $verified->current_package === $intent->currentPackage
            && $verified->target_package === $intent->targetPackage
            && $verified->target_plan_id === null;
        // Inventory can observe the operator's successful change before the
        // completion button is pressed. That observation is not a newer manual
        // decision, and needs no invented execution row. A later confirmed
        // change or activation, however, must not be overwritten by this request.
        $providerAlreadyAtTarget = $account->manual_package_confirmed_at === null
            && $current === $intent->targetPackage;
        // Only the current plan-change conversion establishes a new intent.
        // A rejected conversion away restores an older payload at a bumped
        // revision; its newer timestamp must not refresh that old request.
        // The surrounding completion gate already requires settled approval.
        $intentFiledAt = $submission->conversions()
            ->where('revision', (int) $submission->command_revision)
            ->where('to_command', 'plan_change')
            ->first()?->created_at ?? $submission->created_at;
        $reactivatedSinceFiling = $account->activated_at !== null
            && $intentFiledAt !== null
            && $account->activated_at->greaterThan($intentFiledAt);
        $confirmedSinceFiling = $account->manual_package_confirmed_at !== null
            && $intentFiledAt !== null
            && $account->manual_package_confirmed_at->greaterThan($intentFiledAt);
        if ($reactivatedSinceFiling || $confirmedSinceFiling || ($current !== $intent->currentPackage
            && ! ($ownVerified && $current === $intent->targetPackage)
            && ! $providerAlreadyAtTarget)) {
            throw ValidationException::withMessages([
                'status' => 'تغيّرت باقة الحساب الحالية منذ تقديم الطلب. راجع الطلب قبل الإنهاء؛ لم يُحفَظ أي تغيير.',
            ]);
        }

        $commercialFields = $this->legacyCommercial->fields($account, $intent);
        $previousCommercial = $account->only(['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id']);
        $previous = $account->package;
        $fields = $commercialFields + ['package' => $intent->targetPackage, 'manual_package_confirmed_at' => now()->toDateTimeString()];
        $account->forceFill($fields)->saveQuietly();
        $this->history->record($account, $previousCommercial, AccountCommercialPlanHistory::SOURCE_PLAN_CHANGE_COMPLETION, (string) $submission->reference, $actor);
        $this->audit->success('accounts', $ownVerified ? 'account.legacy_package_set_from_verified_execution' : 'account.legacy_package_set_manually', $actor, [
            'account_id' => $account->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'previous_package' => $previous,
            'previous_commercial' => $previousCommercial,
            'commercial_fields' => $commercialFields,
            'commercial_selection_policy' => $commercialFields === [] ? null : 'approved_legacy_65_130',
            'package' => $intent->targetPackage,
            'verification' => $ownVerified ? 'provider_verified' : 'operator_confirmed',
            'execution_id' => $ownVerified ? $verified->public_id : null,
            'channel' => 'manual_completion',
        ]);

        return ['outcome' => $ownVerified ? 'applied_legacy_verified' : 'applied_legacy', 'fields' => $fields];
    }

    /**
     * The account fields for a fixed-plan change: its frozen price version.
     *
     * @param  array<string,mixed>  $selection
     * @return array{commercial_plan_id:int,commercial_plan_price_id:int,commercial_price_quote_id:null}
     */
    private function priceFields(int $targetPlanId, array $selection): array
    {
        $price = CommercialPlanPrice::query()->whereKey($selection['price_id'] ?? 0)->first();
        if ($price === null
            || (int) $price->commercial_plan_id !== $targetPlanId
            || $price->currency !== ($selection['currency'] ?? null)
            || (int) $price->minor_unit_exponent !== ($selection['minor_unit_exponent'] ?? null)
            || (int) $price->sell_price_minor !== ($selection['sell_price_minor'] ?? null)) {
            throw $this->selectionChanged();
        }

        return [
            'commercial_plan_id' => $targetPlanId,
            'commercial_plan_price_id' => (int) $price->id,
            'commercial_price_quote_id' => null,
        ];
    }

    /**
     * The account fields for a data-block configuration change: its frozen
     * quote, and no fixed price version beside it.
     *
     * @param  array<string,mixed>  $selection
     * @return array{commercial_plan_id:int,commercial_plan_price_id:null,commercial_price_quote_id:int}
     */
    private function quoteFields(int $targetPlanId, array $selection): array
    {
        $quote = CommercialPriceQuote::query()->whereKey($selection['quote_id'] ?? 0)->first();
        if ($quote === null
            || (int) $quote->commercial_plan_id !== $targetPlanId
            || (int) $quote->commercial_plan_configuration_id !== ($selection['configuration_id'] ?? null)
            || $quote->currency !== ($selection['currency'] ?? null)
            || (int) $quote->final_sell_price_minor !== ($selection['sell_price_minor'] ?? null)) {
            throw $this->selectionChanged();
        }

        return [
            'commercial_plan_id' => $targetPlanId,
            'commercial_plan_price_id' => null,
            'commercial_price_quote_id' => (int) $quote->id,
        ];
    }

    /**
     * The request's frozen price no longer matches the catalog — the selection
     * is stale or was tampered with. Refuse, so the completion rolls back and
     * nothing is written; the operator refreshes the request. Caught by the
     * completion's existing ValidationException handler.
     */
    private function selectionChanged(): ValidationException
    {
        return ValidationException::withMessages([
            'status' => 'تغيّر سعر الباقة المحفوظ في الطلب منذ تقديمه. حدّث الطلب ثم أعد المحاولة؛ لم يُحفَظ أي تغيير.',
        ]);
    }

    /**
     * The verified execution's frozen selection is the request's own at this
     * revision; confirm they still name the same plan, price/quote and sell
     * price before treating the account as already applied by it. Never a
     * generic account-equals-target: the identity must match.
     *
     * @param  array<string,mixed>|null  $executed
     * @param  array<string,mixed>  $requested
     */
    private function selectionMatches(?array $executed, array $requested): bool
    {
        if ($executed === null) {
            return false;
        }
        foreach (['plan_id', 'price_id', 'configuration_id', 'quote_id', 'sell_price_minor', 'currency'] as $key) {
            if (($executed[$key] ?? null) !== ($requested[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
