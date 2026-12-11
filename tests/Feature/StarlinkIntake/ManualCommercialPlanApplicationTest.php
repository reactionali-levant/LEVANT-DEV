<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\PlanChange\ManualCommercialPlanApplication;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The commercial half of a manual «تم التغيير»: operator-confirmed, never
 * provider-verified. It applies the request's authorized target plan and its
 * frozen price to the LEVANT account, does NOT call Starlink or create a
 * provider execution, defers a next-cycle change, and refuses a selection whose
 * frozen price moved.
 */
final class ManualCommercialPlanApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $user = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            PlatformPermissionService::PLANS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /** A priced, active, plan-change-visible plan — NO provider mapping. */
    private function plan(User $actor, string $key, string $sellPrice = '65.00'): array
    {
        $plan = app(PlanCatalogService::class)->createPlan($actor, [
            'key' => $key, 'name_ar' => 'باقة '.$key, 'data_allowance_gb' => 100,
            'visible_in_plan_change' => true,
        ]);
        app(PlanCatalogService::class)->activate($actor, $plan);
        $price = app(PlanPricingService::class)->addPriceVersion($actor, $plan, [
            'currency' => 'USD', 'sell_price' => $sellPrice, 'cost' => '45.00',
            'tax_rate_bp' => 1000, 'tax' => '6.50', 'fees' => ['setup_minor' => 250],
        ]);

        return [$plan->fresh(), $price->fresh()];
    }

    private function account(CommercialPlan $from, CommercialPlanPrice $fromPrice): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => 'ACC-MANUAL-1']);
        $account->forceFill([
            'commercial_plan_id' => $from->id,
            'commercial_plan_price_id' => $fromPrice->id,
            'commercial_price_quote_id' => null,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** A done plan-change submission carrying a frozen fixed-plan selection. */
    private function submission(CommercialPlan $from, CommercialPlan $target, CommercialPlanPrice $targetPrice, string $timing, int $revision = 1): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => 'MCP'.random_int(1000, 9999),
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => 'ACC-MANUAL-1',
            'sender_telegram_id' => '500',
            'status' => IntakeSubmission::STATUS_DONE,
            'payload' => [
                'current_plan_id' => $from->id,
                'target_plan_id' => $target->id,
                'commercial_selection' => $this->selection($target, $targetPrice, $timing),
            ],
        ]);
        // command_revision is not fillable (the Operator's buttons carry it).
        $submission->forceFill(['command_revision' => $revision])->save();

        return $submission->fresh();
    }

    /** @return array<string,mixed> */
    private function selection(CommercialPlan $target, CommercialPlanPrice $price, string $timing): array
    {
        return [
            'plan_id' => $target->id,
            'price_id' => $price->id,
            'currency' => 'USD',
            'minor_unit_exponent' => (int) $price->minor_unit_exponent,
            'sell_price_minor' => (int) $price->sell_price_minor,
            'billing_cycle' => 'monthly',
            'selected_at' => now()->toISOString(),
            'plan_change_timing' => $timing,
        ];
    }

    /** A verified provider execution bound to the submission at $revision, for $target. */
    private function verifiedExecution(IntakeSubmission $submission, StarlinkAccount $account, int $revision, CommercialPlan $target, array $selection): void
    {
        (new IntakePlanChangeExecution)->forceFill([
            'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'submission_reference' => (string) $submission->reference,
            'command_revision' => $revision, 'current_package' => 'a', 'target_package' => 'b',
            'target_plan_id' => $target->id,
            'starlink_account_id' => $account->id, 'account_number' => (string) $account->account_number,
            'commercial_selection' => $selection,
            'executed_by_user_id' => User::factory()->create()->id, 'state' => IntakePlanChangeExecution::STATE_VERIFIED,
            'active_slot' => 1, 'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(5),
        ])->save();
    }

    private function apply(IntakeSubmission $submission, StarlinkAccount $account, User $actor): array
    {
        return DB::transaction(fn (): array => app(ManualCommercialPlanApplication::class)->apply($submission, $account, $actor));
    }

    public function test_an_immediate_change_applies_the_target_plan_and_frozen_price_as_operator_confirmed(): void
    {
        $actor = $this->manager();
        [$from, $fromPrice] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        $account = $this->account($from, $fromPrice);
        $submission = $this->submission($from, $target, $targetPrice, 'immediate');

        $result = $this->apply($submission, $account, $actor);

        $this->assertSame('applied', $result['outcome']);
        $fresh = $account->fresh();
        $this->assertSame($target->id, $fresh->commercial_plan_id, 'the target plan is applied');
        $this->assertSame($targetPrice->id, $fresh->commercial_plan_price_id, 'the frozen target price is applied');
        $this->assertNull($fresh->commercial_price_quote_id, 'one frozen price: no quote beside a fixed version');

        // Never provider-verified: no execution row is invented, and the audit
        // is the operator-confirmed one.
        $this->assertSame(0, IntakePlanChangeExecution::query()->count(), 'no provider execution is created');
        $this->assertDatabaseHas('audit_events', [
            'action' => 'account.commercial_plan_set_manually',
        ]);
        $audit = DB::table('audit_events')->where('action', 'account.commercial_plan_set_manually')->first();
        $meta = json_decode((string) $audit->metadata, true);
        $this->assertSame('operator_confirmed', $meta['verification']);
        $this->assertSame('manual_completion', $meta['channel']);
        $this->assertSame($from->id, $meta['previous_plan_id']);
        $this->assertSame([['prior_state', $fromPrice->id, null, null], ['plan_change_completion', $targetPrice->id, null, $submission->reference]],
            AccountCommercialPlanPeriod::query()->where('starlink_account_id', $account->id)->orderBy('id')->get()->map(fn (AccountCommercialPlanPeriod $p): array => [$p->source, $p->commercial_plan_price_id, $p->commercial_price_quote_id, $p->source_reference])->all());
    }

    public function test_an_unmapped_target_plan_still_applies(): void
    {
        // The plans this test builds have NO provider mapping at all; the apply
        // above proves an unmapped target is applied. This asserts it explicitly.
        $actor = $this->manager();
        [$from, $fromPrice] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        $this->assertSame(0, CommercialPlanProductMap::query()->count(), 'the fixture builds no mappings');

        $account = $this->account($from, $fromPrice);
        $result = $this->apply($this->submission($from, $target, $targetPrice, 'immediate'), $account, $actor);

        $this->assertSame('applied', $result['outcome']);
        $this->assertSame($target->id, $account->fresh()->commercial_plan_id);
    }

    public function test_a_next_cycle_change_defers_and_writes_no_plan(): void
    {
        $actor = $this->manager();
        [$from, $fromPrice] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        $account = $this->account($from, $fromPrice);

        $result = $this->apply($this->submission($from, $target, $targetPrice, 'next_cycle'), $account, $actor);

        $this->assertSame('deferred_next_cycle', $result['outcome']);
        $this->assertSame($from->id, $account->fresh()->commercial_plan_id, 'a not-yet-effective change never writes the current plan');
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.commercial_plan_set_manually']);
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->count(), 'a deferred change records no history');
    }

    public function test_a_legacy_binding_without_an_approved_target_is_refused(): void
    {
        $actor = $this->manager();
        [$from, $fromPrice] = $this->plan($actor, 'legacy-100gb');
        $account = $this->account($from, $fromPrice);
        $submission = IntakeSubmission::create([
            'reference' => 'MCPL'.random_int(1000, 9999),
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => 'ACC-MANUAL-1',
            'sender_telegram_id' => '500',
            'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);

        $before = $account->fresh()->getAttributes();
        try {
            $this->apply($submission, $account, $actor);
            $this->fail('A recognizable source key alone does not supply the approved target price');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame($before, $account->fresh()->getAttributes());
    }

    public function test_a_legacy_immediate_completion_updates_the_displayed_package_without_changing_money(): void
    {
        $actor = $this->manager();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'ACC-LEGACY-REPRO']);
        $account->forceFill(['package' => '100gb', 'financial_value_amount' => '65.00'])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'LEGACY-REPRO', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => 'ACC-LEGACY-REPRO',
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited',
                'plan_change_timing' => 'immediate'],
        ]);

        $this->apply($submission, $account, $actor);

        $fresh = $account->fresh();
        $this->assertSame('unlimited', $fresh->package);
        $this->assertSame('65.00', $fresh->financial_value_amount);
        $this->assertNotNull($fresh->manual_package_confirmed_at);
        config(['accounts.dynamic_plans_enabled' => false]);
        $next = app(PlanChangeIntentResolver::class)->resolve($fresh);
        $this->assertSame('unlimited', $next->currentPackage);
        $this->assertSame('100gb', $next->targetPackage);
        $this->assertSame('100gb', StoredPlan::of($fresh)->package,
            'provider-derived state remains distinct from manual state');
        $this->assertNull($fresh->commercial_plan_id);
        $this->assertNull($fresh->commercial_plan_price_id);
        $this->assertNull($fresh->commercial_price_quote_id);
        $this->assertSame(0, IntakePlanChangeExecution::query()->count());
    }

    public function test_explicit_legacy_completion_refuses_wrong_identity_stale_state_and_commercial_binding(): void
    {
        $actor = $this->manager();
        [$plan, $price] = $this->plan($actor, 'legacy-guard');
        foreach (['wrong_account', 'stale', 'commercial'] as $case) {
            $account = StarlinkAccount::createWithNumber(['account_number' => 'LEGACY-'.$case]);
            $account->forceFill([
                'package' => $case === 'stale' ? 'unlimited' : '100gb',
                'manual_package_confirmed_at' => $case === 'stale' ? now() : null,
                'commercial_plan_id' => $case === 'commercial' ? $plan->id : null,
                'commercial_plan_price_id' => $case === 'commercial' ? $price->id : null,
            ])->saveQuietly();
            $before = $account->fresh()->getAttributes();
            $submission = IntakeSubmission::create([
                'reference' => 'REF-'.$case, 'command' => 'plan_change',
                'identifier_type' => 'account_number',
                'identifier_value' => $case === 'wrong_account' ? 'ANOTHER' : $account->account_number,
                'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
                'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited',
                    'plan_change_timing' => 'immediate'],
            ]);
            try {
                $this->apply($submission, $account, $actor);
                $this->fail('Expected refusal for '.$case);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors());
            }
            $this->assertSame($before, $account->fresh()->getAttributes());
        }
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.legacy_package_set_manually']);
    }

    public function test_legacy_default_is_immediate_but_explicit_next_cycle_never_applies_early(): void
    {
        $actor = $this->manager();
        foreach ([null, 'next_cycle'] as $timing) {
            $number = 'LEGACY-'.($timing ?? 'missing');
            $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
            $account->forceFill(['package' => '100gb'])->saveQuietly();
            $payload = ['current_package' => '100gb', 'target_package' => 'unlimited'];
            if ($timing !== null) {
                $payload['plan_change_timing'] = $timing;
            }
            $submission = IntakeSubmission::create([
                'reference' => 'REF-'.$number, 'command' => 'plan_change',
                'identifier_type' => 'account_number', 'identifier_value' => $number,
                'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
                'payload' => $payload,
            ]);
            $result = $this->apply($submission, $account, $actor);
            $this->assertSame($timing === null ? 'applied_legacy' : 'skipped_legacy', $result['outcome']);
            $this->assertSame($timing === null ? 'unlimited' : '100gb', $account->fresh()->package);
        }
    }

    public function test_legacy_guard_uses_the_filed_provider_baseline_not_a_stale_activation_snapshot(): void
    {
        $actor = $this->manager();
        config(['accounts.dynamic_plans_enabled' => false]);
        foreach ([[null, '65.00', '100gb', 'unlimited'], ['100gb', '130.00', 'unlimited', '100gb']] as $i => [$package, $amount, $from, $to]) {
            $account = StarlinkAccount::createWithNumber(['account_number' => 'BASELINE-'.$i]);
            $account->forceFill(['package' => $package, 'financial_value_amount' => $amount])->saveQuietly();
            $submission = IntakeSubmission::create([
                'reference' => 'BASELINE-'.$i, 'command' => 'plan_change',
                'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
                'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
                'payload' => ['current_package' => $from, 'target_package' => $to],
            ]);
            $result = $this->apply($submission, $account, $actor);
            $this->assertSame('applied_legacy', $result['outcome']);
            $this->assertSame($to, $account->fresh()->package);
            $this->assertSame($amount, $account->fresh()->financial_value_amount);
        }
    }

    public function test_an_approved_conversion_uses_its_new_intent_time_not_the_original_request_time(): void
    {
        $actor = $this->manager();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'CONVERTED-LEGACY']);
        $account->forceFill(['package' => 'unlimited', 'financial_value_amount' => '65.00',
            'manual_package_confirmed_at' => now()->subHour()])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'CONVERTED-LEGACY', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => 'unlimited', 'target_package' => '100gb'],
        ]);
        $submission->forceFill(['created_at' => now()->subDay(), 'command_revision' => 1])->save();
        (new IntakeSubmissionConversion)->forceFill([
            'submission_id' => $submission->id, 'revision' => 1,
            'from_command' => 'fault', 'to_command' => 'plan_change',
            'previous_approval_status' => 'not_required', 'new_approval_status' => 'approved',
            'requires_approval' => true, 'reason' => 'reviewed conversion',
            'converted_by_user_id' => $actor->id, 'created_at' => now()->subMinute(),
        ])->save();
        $result = $this->apply($submission->fresh(), $account, $actor);
        $this->assertSame('applied_legacy', $result['outcome']);
        $this->assertSame('100gb', $account->fresh()->package);
        $this->assertSame('65.00', $account->fresh()->financial_value_amount);
    }

    public function test_rejected_conversion_does_not_refresh_the_restored_legacy_intent(): void
    {
        $actor = $this->manager();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'RESTORED-LEGACY']);
        $account->forceFill(['package' => '100gb', 'financial_value_amount' => '65.00',
            'manual_package_confirmed_at' => now()->subHour()])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'RESTORED-LEGACY', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
        $submission->forceFill(['created_at' => now()->subDay(), 'command_revision' => 2])->save();
        (new IntakeSubmissionConversion)->forceFill([
            'submission_id' => $submission->id, 'revision' => 1,
            'from_command' => 'plan_change', 'to_command' => 'fault',
            'previous_approval_status' => 'approved', 'new_approval_status' => 'pending',
            'requires_approval' => true, 'reason' => 'subsequently rejected conversion',
            'converted_by_user_id' => $actor->id, 'created_at' => now()->subMinute(),
        ])->save();
        try {
            $this->apply($submission->fresh(), $account, $actor);
            $this->fail('Restoring an older intent must not bypass the newer account confirmation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame('100gb', $account->fresh()->package);
        $this->assertSame('65.00', $account->fresh()->financial_value_amount);
    }

    public function test_inventory_observing_the_manual_target_first_does_not_block_completion(): void
    {
        $actor = $this->manager();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'SYNC-FIRST']);
        $account->forceFill(['package' => '100gb', 'financial_value_amount' => '130.00'])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'SYNC-FIRST', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
        $result = $this->apply($submission, $account, $actor);
        $this->assertSame('applied_legacy', $result['outcome']);
        $this->assertSame('unlimited', $account->fresh()->package);
        $this->assertSame('130.00', $account->fresh()->financial_value_amount);
        $this->assertSame(0, IntakePlanChangeExecution::query()->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'account.legacy_package_set_manually']);
    }

    public function test_matching_legacy_verified_completion_preserves_its_provider_provenance(): void
    {
        $actor = $this->manager();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'LEGACY-VERIFIED']);
        $account->forceFill(['package' => '100gb', 'financial_value_amount' => '130.00'])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'LEGACY-VERIFIED', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_DONE,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
        $submission->forceFill(['command_revision' => 2])->save();
        $execution = (new IntakePlanChangeExecution)->forceFill([
            'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'submission_reference' => $submission->reference,
            'command_revision' => 2, 'current_package' => '100gb', 'target_package' => 'unlimited',
            'starlink_account_id' => $account->id, 'account_number' => $account->account_number,
            'executed_by_user_id' => $actor->id, 'state' => IntakePlanChangeExecution::STATE_VERIFIED,
            'active_slot' => 1, 'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(5),
        ]);
        $execution->save();
        $result = $this->apply($submission->fresh(), $account, $actor);
        $this->assertSame('applied_legacy_verified', $result['outcome']);
        $this->assertSame('unlimited', $account->fresh()->package);
        $this->assertSame('130.00', $account->fresh()->financial_value_amount);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.legacy_package_set_manually']);
        $event = DB::table('audit_events')->where('action', 'account.legacy_package_set_from_verified_execution')->first();
        $metadata = json_decode($event->metadata, true);
        $this->assertSame('provider_verified', $metadata['verification']);
        $this->assertSame($execution->public_id, $metadata['execution_id']);
    }

    public function test_a_current_revision_verified_execution_short_circuits_without_stale_rejection(): void
    {
        $actor = $this->manager();
        [$from] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        // The request's OWN provider-verified execution (at the CURRENT revision,
        // matching account/target/selection) already moved the account A -> B.
        $account = $this->account($target, $targetPrice);
        $submission = $this->submission($from, $target, $targetPrice, 'immediate', revision: 2);
        $this->verifiedExecution($submission, $account, revision: 2, target: $target, selection: $submission->payload['commercial_selection']);

        $result = $this->apply($submission, $account, $actor);

        // Bound to this request's verified execution: no re-apply, and NOT the
        // stale rejection (the account legitimately moved via this request).
        $this->assertSame('already_applied_by_verified_execution', $result['outcome']);
        $this->assertSame($target->id, $account->fresh()->commercial_plan_id);
        // Provenance stays provider-verified — no operator-confirmed audit.
        $this->assertSame(0, DB::table('audit_events')->where('action', 'account.commercial_plan_set_manually')->count());
    }

    public function test_a_historical_verified_revision_does_not_suppress_a_newer_approved_target(): void
    {
        // Rev 1 verified A->B (account now B). An approved conversion then bumped
        // the request to rev 2 with a NEW target C, leaving the OLD verified
        // execution attached at rev 1. The completion must apply C, not treat
        // the stale rev-1 execution as "already done" and suppress it.
        $actor = $this->manager();
        [$b, $bPrice] = $this->plan($actor, 'new-b', '65.00');
        [$c, $cPrice] = $this->plan($actor, 'next-c', '115.00');
        $account = $this->account($b, $bPrice); // the rev-1 execution already applied B

        // The request now, at rev 2: change FROM B TO C.
        $submission = $this->submission($b, $c, $cPrice, 'immediate', revision: 2);
        // The historical verified execution, at rev 1, for the old target B.
        $this->verifiedExecution($submission, $account, revision: 1, target: $b, selection: $this->selection($b, $bPrice, 'immediate'));

        $result = $this->apply($submission, $account, $actor);

        $this->assertSame('applied', $result['outcome'], 'the newer target is applied, not suppressed by the stale rev-1 execution');
        $this->assertSame($c->id, $account->fresh()->commercial_plan_id);
        $this->assertSame($cPrice->id, $account->fresh()->commercial_plan_price_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_set_manually']);
    }

    public function test_a_moved_account_plan_refuses_the_completion_as_stale(): void
    {
        $actor = $this->manager();
        [$from] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        [$other, $otherPrice] = $this->plan($actor, 'other', '90.00');
        // The request was filed FROM $from, but the account has since moved to
        // $other (an earlier completion applied another change).
        $account = $this->account($other, $otherPrice);
        $submission = $this->submission($from, $target, $targetPrice, 'immediate');

        try {
            $this->apply($submission, $account, $actor);
            $this->fail('a moved account plan must refuse the completion as stale');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame($other->id, $account->fresh()->commercial_plan_id, 'nothing was written');
        $this->assertSame(0, DB::table('audit_events')->where('action', 'account.commercial_plan_set_manually')->count());
    }

    public function test_a_frozen_price_that_moved_refuses_and_writes_nothing(): void
    {
        $actor = $this->manager();
        [$from, $fromPrice] = $this->plan($actor, 'from');
        [$target, $targetPrice] = $this->plan($actor, 'target', '115.00');
        $account = $this->account($from, $fromPrice);
        $submission = $this->submission($from, $target, $targetPrice, 'immediate');
        // The stored selection no longer matches the catalog price.
        $payload = $submission->payload;
        $payload['commercial_selection']['sell_price_minor'] = 9999;
        $submission->forceFill(['payload' => $payload])->save();

        try {
            $this->apply($submission->fresh(), $account, $actor);
            $this->fail('a moved frozen price must refuse the completion');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame($from->id, $account->fresh()->commercial_plan_id, 'nothing was written');
        $this->assertSame(0, DB::table('audit_events')->where('action', 'account.commercial_plan_set_manually')->count());
    }
}
