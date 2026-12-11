<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * «تم التغيير» through the real completion boundary (the web/service path, the
 * same `RequestCompletionService` the existing operator buttons use): an
 * immediate manual plan change updates the LEVANT account's commercial plan and
 * still owes Data Entry; a next-cycle one defers; «لم يتم التغيير» changes no
 * plan; and the completion is idempotent — no new confirmation workflow, no
 * provider write.
 */
final class ManualCommercialPlanCompletionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($user->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);

        return $user->fresh();
    }

    /** @return array{0:CommercialPlan,1:CommercialPlanPrice} a priced, active, plan-change plan with no mapping */
    private function plan(User $actor, string $key, string $sell): array
    {
        $plan = app(PlanCatalogService::class)->createPlan($actor, [
            'key' => $key, 'name_ar' => 'باقة '.$key, 'data_allowance_gb' => 100, 'visible_in_plan_change' => true,
        ]);
        app(PlanCatalogService::class)->activate($actor, $plan);
        $price = app(PlanPricingService::class)->addPriceVersion($actor, $plan, [
            'currency' => 'USD', 'sell_price' => $sell, 'cost' => '45.00', 'tax_rate_bp' => 1000, 'tax' => '6.50',
        ]);

        return [$plan->fresh(), $price->fresh()];
    }

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount,3:CommercialPlan,4:CommercialPlan} */
    private function fixture(string $timing): array
    {
        $actor = $this->admin();
        [$from, $fromPrice] = $this->plan($actor, 'from'.random_int(100, 999), '65.00');
        [$target, $targetPrice] = $this->plan($actor, 'target'.random_int(100, 999), '115.00');

        $opUser = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now()]);
        $operator = IntakeOperator::create(['user_id' => $opUser->id, 'telegram_id' => '700', 'is_active' => true]);

        $account = StarlinkAccount::createWithNumber(['account_number' => 'ACC-CMP-1']);
        $account->forceFill(['commercial_plan_id' => $from->id, 'commercial_plan_price_id' => $fromPrice->id])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'CMP'.random_int(1000, 9999),
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => 'ACC-CMP-1',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'command_revision' => 1,
            'payload' => [
                'current_plan_id' => $from->id,
                'target_plan_id' => $target->id,
                'current_plan_name' => $from->name_ar,
                'target_plan_name' => $target->name_ar,
                'commercial_selection' => [
                    'plan_id' => $target->id, 'price_id' => $targetPrice->id, 'currency' => 'USD',
                    'minor_unit_exponent' => (int) $targetPrice->minor_unit_exponent,
                    'sell_price_minor' => (int) $targetPrice->sell_price_minor, 'billing_cycle' => 'monthly',
                    'selected_at' => now()->toISOString(), 'plan_change_timing' => $timing,
                ],
            ],
        ]);

        return [$operator, $submission->fresh(), $account->fresh(), $from, $target];
    }

    private function service(): RequestCompletionService
    {
        return app(RequestCompletionService::class);
    }

    public function test_legacy_done_updates_package_on_both_completion_paths_without_replaying(): void
    {
        $this->fakeIntakeTelegram();
        config(['accounts.dynamic_plans_enabled' => false]);
        foreach (['completion', 'status'] as $path) {
            [$operator, $submission, $account] = $this->fixture('immediate');
            $account->forceFill([
                'package' => '100gb', 'financial_value_amount' => '65.00',
                'commercial_plan_id' => null, 'commercial_plan_price_id' => null,
            ])->saveQuietly();
            $submission->forceFill(['payload' => ['current_package' => '100gb', 'target_package' => 'unlimited']])->save();
            if ($path === 'completion') {
                $this->service()->complete($operator, $submission->fresh(), IntakeSubmission::STATUS_DONE);
                $this->assertNull($this->service()->complete($operator, $submission->fresh(), IntakeSubmission::STATUS_DONE));
            } else {
                app(SubmissionStatusService::class)->change($operator->user, $submission->fresh(), IntakeSubmission::STATUS_DONE, null, false);
            }
            $this->assertSame('done', $submission->fresh()->status);
            $this->assertSame('unlimited', $account->fresh()->package);
            $this->assertSame('65.00', $account->fresh()->financial_value_amount);
            $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
            // Fixture uses a single operational number; keep the first history
            // but give the next fixture its own account number.
            $account->forceFill(['account_number' => 'FINISHED-'.$account->id])->saveQuietly();
            $operator->forceFill(['telegram_id' => 'OLD-'.$operator->id])->saveQuietly();
            $operator->user->forceFill(['telegram_chat_id' => null])->saveQuietly();
        }
    }

    public function test_an_immediate_done_applies_the_plan_and_owes_data_entry(): void
    {
        $this->fakeIntakeTelegram();
        [$operator, $submission, $account, $from, $target] = $this->fixture('immediate');

        $completed = $this->service()->complete($operator, $submission, IntakeSubmission::STATUS_DONE);

        $this->assertNotNull($completed);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame($target->id, $account->fresh()->commercial_plan_id, 'the LEVANT account now carries the target plan');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('operation', ActivationDataEntryTask::OPERATION_PLAN_CHANGE)->count(), 'Data Entry is still owed');
        $this->assertSame(0, IntakePlanChangeExecution::query()->count(), 'no provider execution is created');
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_set_manually']);
    }

    public function test_a_next_cycle_done_completes_and_defers_the_account_plan(): void
    {
        $this->fakeIntakeTelegram();
        [$operator, $submission, $account, $from] = $this->fixture('next_cycle');

        $completed = $this->service()->complete($operator, $submission, IntakeSubmission::STATUS_DONE);

        $this->assertNotNull($completed);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame($from->id, $account->fresh()->commercial_plan_id, 'a not-yet-effective change does not move the current plan');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('operation', ActivationDataEntryTask::OPERATION_PLAN_CHANGE)->count());
    }

    public function test_not_done_changes_no_plan_and_owes_no_task(): void
    {
        $this->fakeIntakeTelegram();
        [$operator, $submission, $account, $from] = $this->fixture('immediate');

        $completed = $this->service()->complete($operator, $submission, IntakeSubmission::STATUS_NOT_DONE);

        $this->assertNotNull($completed);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        $this->assertSame($from->id, $account->fresh()->commercial_plan_id);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.commercial_plan_set_manually']);
    }

    public function test_the_website_request_center_path_applies_the_plan_too(): void
    {
        // The web Request Center completes through SubmissionStatusService, a
        // DIFFERENT path from the Telegram/Requests-page RequestCompletionService
        // tested above. Both must apply the commercial plan identically.
        $this->fakeIntakeTelegram();
        [$operator, $submission, $account, $from, $target] = $this->fixture('immediate');
        $admin = $operator->user;

        app(SubmissionStatusService::class)->change($admin->fresh(), $submission->fresh(), IntakeSubmission::STATUS_DONE, null, false);

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame($target->id, $account->fresh()->commercial_plan_id, 'the web path applies the target plan too');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('operation', ActivationDataEntryTask::OPERATION_PLAN_CHANGE)->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_set_manually']);
    }

    public function test_a_second_completion_is_idempotent(): void
    {
        $this->fakeIntakeTelegram();
        [$operator, $submission, $account, $from, $target] = $this->fixture('immediate');

        $this->assertNotNull($this->service()->complete($operator, $submission->fresh(), IntakeSubmission::STATUS_DONE));
        $second = $this->service()->complete($operator, $submission->fresh(), IntakeSubmission::STATUS_DONE);

        $this->assertNull($second, 'a finished request has nothing left to do');
        $this->assertSame($target->id, $account->fresh()->commercial_plan_id);
        $this->assertSame(1, ActivationDataEntryTask::query()->where('operation', ActivationDataEntryTask::OPERATION_PLAN_CHANGE)->count(), 'no second task');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'account.commercial_plan_set_manually')->count(), 'no second account write');
    }
}
