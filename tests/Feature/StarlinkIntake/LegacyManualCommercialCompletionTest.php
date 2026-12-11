<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class LegacyManualCommercialCompletionTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private function fixture(string $from = '100gb'): array
    {
        $this->fakeIntakeTelegram();
        $this->seed(LegacyPlansCatalogSeeder::class);
        config(['accounts.dynamic_plans_enabled' => false]);
        $to = $from === '100gb' ? 'unlimited' : '100gb';
        $source = CommercialPlan::where('key', 'legacy-'.$from)->firstOrFail();
        $target = CommercialPlan::where('key', 'legacy-'.$to)->firstOrFail();
        $sourcePrice = $source->prices()->firstOrFail();
        $actor = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '703', 'telegram_linked_at' => now()]);
        $operator = IntakeOperator::create(['user_id' => $actor->id, 'telegram_id' => '703', 'is_active' => true]);
        $account = StarlinkAccount::createWithNumber(['account_number' => 'LINKED-LEGACY']);
        $account->forceFill(['package' => $from, 'financial_value_amount' => $from === '100gb' ? '65.00' : '130.00',
            'commercial_plan_id' => $source->id, 'commercial_plan_price_id' => $sourcePrice->id])->saveQuietly();
        $submission = IntakeSubmission::create([
            'reference' => 'LINKED-LEGACY', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'sender_telegram_id' => '500', 'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING, 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'payload' => ['current_package' => $from, 'target_package' => $to],
        ]);

        return [$operator, $submission, $account, $source, $target];
    }

    public static function directions(): array
    {
        return [['100gb', 'unlimited', 13000], ['unlimited', '100gb', 6500]];
    }

    #[DataProvider('directions')]
    public function test_linked_legacy_completion_applies_only_the_approved_target_price(string $from, string $to, int $minor): void
    {
        [$operator, $submission, $account, $source, $target] = $this->fixture($from);
        $financial = $account->fresh()->financial_value_amount;
        // Commercial identity, not an old provider amount, defines filing.
        $this->assertSame($from, app(PlanChangeIntentResolver::class)->resolve($account)->currentPackage);
        $service = app(RequestCompletionService::class);
        $this->assertNotNull($service->complete($operator, $submission, IntakeSubmission::STATUS_DONE));
        $fresh = $account->fresh();
        $this->assertSame($to, $fresh->package);
        $this->assertSame($target->id, $fresh->commercial_plan_id);
        $this->assertSame($target->prices()->firstOrFail()->id, $fresh->commercial_plan_price_id);
        $this->assertSame($minor, $fresh->commercialPlanPrice->sell_price_minor);
        $this->assertNull($fresh->commercial_price_quote_id);
        $this->assertSame($financial, $fresh->financial_value_amount);
        $this->assertSame($to, app(PlanChangeIntentResolver::class)->resolve($fresh)->currentPackage);
        $this->assertNull($service->complete($operator, $submission->fresh(), IntakeSubmission::STATUS_DONE));
        $this->assertSame(1, ActivationDataEntryTask::where('submission_id', $submission->id)->count());
    }

    public function test_the_exact_current_approved_target_version_is_frozen_not_an_old_same_price(): void
    {
        [$operator, $submission, $account, $source, $target] = $this->fixture();
        $old = $target->prices()->firstOrFail();
        $old->forceFill(['effective_to' => now()->subMinute()])->save();
        $current = $old->replicate(['open_key']);
        $current->forceFill(['effective_from' => now()->subMinute(), 'effective_to' => null])->save();
        app(RequestCompletionService::class)->complete($operator, $submission, IntakeSubmission::STATUS_DONE);
        $this->assertSame($current->id, $account->fresh()->commercial_plan_price_id);
        $this->assertNotSame($old->id, $account->fresh()->commercial_plan_price_id);
        $this->assertSame('65.00', $account->fresh()->financial_value_amount);
    }

    public static function invalidPrices(): array
    {
        return [['custom_source'], ['changed_target'], ['ambiguous_target'], ['archived_target'], ['mismatched_source_price']];
    }

    #[DataProvider('invalidPrices')]
    public function test_unapproved_or_ambiguous_binding_rolls_back_the_whole_completion(string $case): void
    {
        [$operator, $submission, $account, $source, $target] = $this->fixture();
        $sourcePrice = $source->prices()->firstOrFail();
        $targetPrice = $target->prices()->firstOrFail();
        if ($case === 'custom_source') {
            $custom = $sourcePrice->replicate(['open_key']);
            $custom->sell_price_minor = 9000;
            $custom->effective_to = now()->addDay();
            $custom->save();
            $account->forceFill(['commercial_plan_price_id' => $custom->id])->saveQuietly();
        } elseif ($case === 'changed_target' || $case === 'ambiguous_target') {
            if ($case === 'changed_target') {
                $targetPrice->forceFill(['effective_to' => now()->subSecond()])->save();
            }
            $replacement = $targetPrice->replicate(['open_key']);
            $replacement->forceFill(['effective_to' => $case === 'ambiguous_target' ? now()->addDay() : null, 'effective_from' => now()->subSecond(),
                'sell_price_minor' => $case === 'changed_target' ? 15000 : 13000])->save();
        } elseif ($case === 'archived_target') {
            $target->forceFill(['archived_at' => now()])->save();
        } else {
            $account->forceFill(['commercial_plan_price_id' => $targetPrice->id])->saveQuietly();
        }
        $before = $account->fresh()->getAttributes();
        try {
            app(RequestCompletionService::class)->complete($operator, $submission, IntakeSubmission::STATUS_DONE);
            $this->fail('Unapproved price/binding must refuse: '.$case);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame('pending', $submission->fresh()->status);
        $this->assertSame($before, $account->fresh()->getAttributes());
        $this->assertSame(0, ActivationDataEntryTask::where('submission_id', $submission->id)->count());
    }
}
