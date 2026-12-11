<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\DataBlockCurrentConfiguration;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Support\Facades\Log;

/**
 * «تغيير الباقة» — select a published commercial target, or the legacy toggle.
 *
 * The device, then a published commercial target and administrator-enabled
 * timing when dynamic mode is enabled, then an optional note. The legacy mode
 * retains the derived two-package direction without a picker. Final submission
 * rechecks the current identity and reviewed selection so a sync or catalog
 * change while typing cannot silently file a different change.
 *
 * Like the other existing-account types it collects no destination — the
 * account row holds its Classification, Entity and Place. Filing it changes
 * nothing about the account, and so does completing it: the change itself is
 * made at Starlink, and Provider Sync brings LEVANT's record along.
 */
final class PlanChangeCommand implements CommandHandler
{
    public const KEY = 'plan_change';

    public function __construct(
        private readonly IntakeMessageCatalog $messages,
        private readonly DeviceIdentifierStep $identifierStep,
        private readonly PlanChangeIntentResolver $intents,
        private readonly CommercialCatalogQuery $commercialPlans,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function firstPrompt(IntakeConversation $conversation): string
    {
        return $this->messages->askAccountNumberForPlanChange();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->accountNumber($c, $text),
            'ask_commercial_plan' => $this->commercialPlan($c, $text),
            'ask_plan_change_timing' => $this->timing($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function accountNumber(IntakeConversation $c, string $text): StepResult
    {
        $resolved = $this->identifierStep->attempt($c, $text);
        if ($resolved['failed'] !== null) {
            return $resolved['failed'];
        }

        // Only an account the step resolved inside the requester's scope gets
        // this far, so saying its package is unknown discloses nothing about
        // an account they could not already name.
        $dynamic = (bool) config('accounts.dynamic_plans_enabled');
        // The MANUAL wizard reads the current plan from LEVANT's own record, not
        // a provider reading (`commercialStatePlan`): an unknown provider read
        // never blocks a valid stored plan, and a stale read of a superseded
        // plan never misreports the current one. The automated execution keeps
        // its own provider-state guard elsewhere.
        $current = $dynamic && $resolved['account'] !== null ? $this->intents->commercialStatePlan($resolved['account']) : null;
        $intent = $resolved['account'] === null || $dynamic ? null : $this->intents->resolve($resolved['account']);
        if (($dynamic && $current === null) || (! $dynamic && $intent === null)) {
            // A data gap on one account, not an outage, so it stays out of
            // `request_unavailable` (no reason code) and is logged here for
            // whoever repairs the estate.
            Log::info('intake.telegram.plan_change_package_unknown', [
                'account_id' => $resolved['account']?->getKey(),
                'stage' => 'wizard_identifier_step',
            ]);

            return new StepResult(failed: true, message: $this->messages->planChangePackageUnknown());
        }

        $attributes = $resolved['patch'] + [
            'command' => self::KEY,
            'priority' => 'normal',
            'payload' => $intent?->payload() ?? [],
            // For the review alone: how old LEVANT's record of the package
            // is. Never stored on the request (`createSubmission` writes the
            // columns it knows), never a live read of Starlink.
            'plan_change_synced_at' => $this->intents->lastSyncedAt($resolved['account'])?->toIso8601String(),
        ];
        if ($dynamic) {
            $options = $this->targetOptions($current, $resolved['account']);
            if ($options === []) {
                return new StepResult(failed: true, message: 'لا توجد باقة تغيير منشورة ومناسبة لهذا الجهاز حالياً. أرسل /الغاء.');
            }

            return new StepResult(
                message: $this->planHeader(),
                nextStep: 'ask_commercial_plan',
                patch: $attributes + ['commercial_current_plan_id' => $current->id, 'commercial_plan_options' => $options, 'commercial_plan_page' => 0],
                keyboard: CommercialPlanChoice::keyboard($options, 0),
            );
        }

        return new StepResult(finished: true, attributes: $attributes);
    }

    private function commercialPlan(IntakeConversation $c, string $text): StepResult
    {
        $options = array_values((array) ($c->collected['commercial_plan_options'] ?? []));

        // A pager tap redraws the same question at another page; it is not a
        // choice. The page is clamped to the stored list so a button kept from
        // a longer list lands on a real page rather than an empty one.
        $page = CommercialPlanChoice::pageFromCallback(trim($text));
        if ($page !== null) {
            $page = CommercialPlanChoice::clampPage($page, count($options));

            return new StepResult(
                message: $this->planHeader(),
                nextStep: 'ask_commercial_plan',
                patch: ['commercial_plan_page' => $page],
                keyboard: CommercialPlanChoice::keyboard($options, $page),
            );
        }

        $choice = filter_var(trim($text), FILTER_VALIDATE_INT);
        $option = $choice === false || $choice === null ? null : ($options[$choice - 1] ?? null);
        if (! is_array($option)) {
            // The refusal redraws the SAME page's buttons rather than a bare
            // text error, so a mistaken number leaves the sender looking at the
            // choices again. The failed path does not advance the step, so the
            // stored page is still the one on screen; the redraw bumps the
            // revision, so its buttons are live and the prior screen's refused.
            return new StepResult(
                failed: true,
                message: 'رقم غير صحيح. اختر الباقة من الأزرار المعروضة أو أرسل رقم أحد الخيارات.',
                keyboard: CommercialPlanChoice::keyboard($options, (int) ($c->collected['commercial_plan_page'] ?? 0)),
            );
        }
        $timings = array_values(array_intersect(['immediate', 'next_cycle'], (array) ($option['timing_options'] ?? [])));
        if ($timings === []) {
            return new StepResult(failed: true, message: 'لا يوجد موعد تغيير منشور لهذه الباقة. أرسل /الغاء.');
        }
        $selection = ['commercial_selected_plan' => $option, 'commercial_timing_options' => $timings];
        // A question with one answer is not a question (owner, 2026-11-14: the
        // step showed only «1) فوري»). The sole published timing is taken
        // through the same finalisation a typed «1» reaches — the current-plan
        // recheck, the price version, the review that names the timing and the
        // «إرسال» that files it — so nothing is skipped but the prompt.
        if (count($timings) === 1) {
            return $this->finish($c->collected + $selection, $option, $timings[0]);
        }
        $labels = ['immediate' => 'فوري', 'next_cycle' => 'مع بداية دورة الفوترة القادمة'];
        $lines = ['اختر موعد تغيير الباقة:'];
        foreach ($timings as $i => $timing) {
            $lines[] = ($i + 1).') '.$labels[$timing];
        }
        $lines[] = 'أرسل رقم الخيار، أو /الغاء.';

        return new StepResult(message: implode("\n", $lines), nextStep: 'ask_plan_change_timing', patch: $selection);
    }

    private function timing(IntakeConversation $c, string $text): StepResult
    {
        $choice = filter_var(trim($text), FILTER_VALIDATE_INT);
        $timings = (array) ($c->collected['commercial_timing_options'] ?? []);
        $timing = $choice === false || $choice === null ? null : ($timings[$choice - 1] ?? null);
        $option = $c->collected['commercial_selected_plan'] ?? null;
        if (! is_string($timing) || ! is_array($option)) {
            return new StepResult(failed: true, message: 'رقم الموعد غير صحيح. أرسل رقم أحد الخيارات المعروضة.');
        }

        return $this->finish($c->collected, $option, $timing);
    }

    /**
     * The selection, rechecked against LEVANT's current record and handed to
     * the review. Reached from the timing answer, or straight from the plan
     * choice when one timing is all that is published.
     *
     * @param  array<string,mixed>  $collected
     * @param  array<string,mixed>  $option
     */
    private function finish(array $collected, array $option, string $timing): StepResult
    {
        $price = MinorUnits::toDecimal((int) $option['sell_price_minor'], (int) $option['minor_unit_exponent']);
        $preview = $option['name_ar'].' — '.$price.' '.$option['currency'];
        $account = StarlinkAccount::query()->where('account_number', $collected['identifier_value'] ?? '')->first();
        $intent = $account === null ? null : $this->intents->resolve($account, (int) $option['plan_id'], isset($option['configuration_id']) ? (int) $option['configuration_id'] : null);
        if ($intent === null || $intent->currentPlanId !== ($collected['commercial_current_plan_id'] ?? null)) {
            return new StepResult(failed: true, message: 'تغيّرت الباقة الحالية منذ عرض الخيارات. أرسل /الغاء وابدأ طلباً جديداً.');
        }

        return new StepResult(finished: true, attributes: [
            ...$collected,
            'payload' => $intent->payload(),
            'commercial_plan_id' => (int) $option['plan_id'],
            // A fixed plan's price version, or a configuration with the token
            // of the price shown — the filing prices it again either way.
            ...(isset($option['configuration_id'])
                ? ['commercial_configuration_id' => (int) $option['configuration_id'], 'commercial_pricing_token' => (string) $option['pricing_token']]
                : ['commercial_price_id' => (int) $option['price_id']]),
            'plan_change_timing' => $timing,
            'commercial_plan_preview' => $preview,
            'commercial_timing_preview' => $timing === 'immediate' ? 'فوري' : 'مع بداية دورة الفوترة القادمة',
        ]);
    }

    /**
     * Every published target except the line's own plan: fixed plans, then
     * data-block configurations (offered only while their own flag is on).
     * Nothing is offered for a line whose CURRENT plan sells by data blocks
     * until that flag is on: the write away from it is unproven too.
     *
     * On a data-block line, the other configurations of its OWN plan are a
     * change of its monthly blocks (owner, 2026-10-31): offered only from the
     * configuration LEVANT and Starlink agree it is on
     * (`DataBlockCurrentConfiguration`), never that one again, and from the
     * next cycle only — Starlink's own default for a monthly block change.
     *
     * @return list<array<string,mixed>>
     */
    private function targetOptions(CommercialPlan $current, StarlinkAccount $account): array
    {
        $accountNumber = (string) $account->account_number;
        // Leaving a data-block plan for another plan is not a built transition
        // (owner): a data-block line is offered no fixed-plan switch, only its
        // OWN plan's other configurations below. A fixed line is offered fixed
        // switches (and data-block configurations — entering Priority). No
        // automation flag gates the OFFER; the automated WRITE stays refused at
        // the claim.
        $options = [];
        if (! $current->hasDataBlocks()) {
            foreach ($this->commercialPlans->customerOffersAnyRegion('plan_change', 'USD', $accountNumber) as $offer) {
                if ($offer['plan']['id'] !== $current->id) {
                    $options[] = [
                        'plan_id' => $offer['plan']['id'], 'price_id' => $offer['price']['id'], 'timing_options' => $offer['timing_options'],
                        'name_ar' => $offer['plan']['name_ar'], 'sell_price_minor' => $offer['price']['sell_price_minor'],
                        'minor_unit_exponent' => $offer['price']['minor_unit_exponent'], 'currency' => $offer['price']['currency'],
                    ];
                }
            }
        }
        // The manual flow's current configuration is LEVANT's own stored quote,
        // not a provider-confirmed pool reading.
        $currentConfiguration = $current->hasDataBlocks()
            ? $this->intents->currentConfigurationFromState($account, $current)?->commercial_plan_configuration_id
            : null;
        foreach ($this->commercialPlans->configurationOffersAnyRegion('plan_change', 'USD', $accountNumber) as $offer) {
            // A data-block line never leaves its own plan here (Local <-> Global
            // is unsupported), so only its own plan's configurations are a change.
            if ($current->hasDataBlocks() && $offer['plan']['id'] !== $current->id) {
                continue;
            }
            $timings = DataBlockCurrentConfiguration::offerTimings($offer, $current, $currentConfiguration);
            if ($timings !== []) {
                $options[] = [
                    'plan_id' => $offer['plan']['id'], 'configuration_id' => $offer['configuration']['id'],
                    'pricing_token' => $offer['price']['pricing_token'], 'timing_options' => $timings,
                    'name_ar' => $offer['configuration']['name_ar'], 'sell_price_minor' => $offer['price']['sell_price_minor'],
                    'minor_unit_exponent' => $offer['price']['minor_unit_exponent'], 'currency' => $offer['price']['currency'],
                ];
            }
        }

        return $options;
    }

    /**
     * The plan question's text, above the buttons that answer it. The targets
     * are the buttons, one per name, so the body carries no list and no price;
     * the review shows the price back. How the price is kept is not the
     * requester's business (owner, 2026-11-14) and is not said here — the
     * filing still freezes it, unchanged.
     */
    private function planHeader(): string
    {
        return "اختر الباقة المطلوبة للتغيير من الأزرار أدناه.\nللإلغاء أرسل /الغاء.";
    }
}
