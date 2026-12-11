<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use App\Modules\Accounts\Services\ActivationDataEntry\FinancialValue;
use App\Modules\Accounts\Services\ActivationDataEntry\KunyaResolver;
use App\Modules\Accounts\Services\ActivationDataEntry\StructuredBlockParser;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\ValueObjects\ProviderServiceState;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * Completing an activated account's provider details.
 *
 * Three separable pieces, tested where each one decides something:
 *
 *  - the **queue**, filled by the activation transition and by nothing else;
 *  - the **parser and the resolvers**, which turn a pasted block into fields or
 *    refuse it; and
 *  - the **service**, which decides who may write, which account, and what
 *    happens when the same message arrives twice.
 *
 * The rule that runs through all of it: a near-miss is a refusal. An alias that
 * names nothing, a number that names two accounts, a mini alias against a
 * standard account, an unreadable amount — every one of them writes nothing at
 * all, because a half-entered account looks finished and nobody returns to it.
 */
final class ActivationDataEntryTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const BLOCK = <<<'TXT'
        === START ===
        ACCOUNT_ID: ACC-DF-14897372-36983-66
        ACCOUNT_NAME: JAMEEL ALKURDI 1300
        DEVICE_KIT: KIT4059010954MQ
        DEVICE_SN: 4PBA059189104K8
        DEVICE_UT: ut21401101-03128002-9996f08d
        FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR
        STATUS: فعال
        DUE_DATE: 28/8/2026
        BILLING: bg.28.03
        KUNYA: ahmadsyria1300
        === END ===
        TXT;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    // -- 1, 2: the queue -------------------------------------------------------

    public function test_an_activation_creates_exactly_one_pending_task(): void
    {
        $job = $this->job('1300', DeviceType::Standard);

        $this->activate($job, '900');

        $tasks = ActivationDataEntryTask::query()->get();

        $this->assertCount(1, $tasks);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $tasks[0]->status);
        $this->assertSame($job->starlink_account_id, (int) $tasks[0]->starlink_account_id);
        $this->assertSame($job->id, (int) $tasks[0]->activation_job_id);
    }

    public function test_pressing_activate_twice_creates_no_second_task(): void
    {
        /*
         * The case the unique index exists for. The button is in a Telegram
         * group and on a web page, both retryable, and both pressed twice by
         * people when nothing visibly happens. A second work item would put the
         * account in the queue twice and let two people enter conflicting
         * details against it.
         */
        $job = $this->job('1300', DeviceType::Standard);
        $token = $this->activate($job, '901');

        app(ActivationWorkflowService::class)->activate($token, '901');

        $this->assertSame(1, ActivationDataEntryTask::query()->count());
    }

    public function test_a_failed_activation_queues_nothing(): void
    {
        // The control. If the queue were filled by the button rather than by
        // the transition, a refused activation would still queue the account.
        $job = $this->job('1300', DeviceType::Standard);
        [$activate] = $this->actions($job);
        $this->billingUser('902');
        IntakeActivationDelivery::query()->where('activation_job_id', $job->id)
            ->where('destination', 'billing')
            ->update(['status' => ActivationDeliveryStatus::Failed->value, 'telegram_message_id' => null]);

        $result = app(ActivationWorkflowService::class)->activate($activate, '902');

        $this->assertSame('dispatch_incomplete', $result->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
    }

    // -- 7, 8, 9: the alias ----------------------------------------------------

    public function test_a_standard_alias_resolves_to_the_bare_number(): void
    {
        $this->assertSame('1300', app(KunyaResolver::class)->resolve('ahmadsyria1300')->value);
    }

    public function test_a_mini_alias_resolves_to_the_m_number(): void
    {
        $number = app(KunyaResolver::class)->resolve('ahmadsham1514');

        $this->assertSame('M1514', $number->value);
        $this->assertSame(DeviceType::Mini, $number->deviceType);
    }

    public function test_an_unknown_prefix_is_refused_rather_than_stripped(): void
    {
        /*
         * The failure mode this guards. Stripping non-digits and hoping would
         * resolve `ahmadaleppo1300` to account `1300` — a real account,
         * belonging to somebody else, updated with another customer's
         * identifiers and reported as success.
         */
        $this->expectExceptionMessage(KunyaResolver::ERR_UNKNOWN_PREFIX);

        app(KunyaResolver::class)->resolve('ahmadaleppo1300');
    }

    public function test_an_alias_with_no_digits_is_refused(): void
    {
        $this->expectExceptionMessage(KunyaResolver::ERR_MALFORMED);

        app(KunyaResolver::class)->resolve('ahmadsyria');
    }

    // -- 11, 12, 13, 14: the parser --------------------------------------------

    public function test_an_unknown_extra_field_is_ignored(): void
    {
        // A parser that refused unknown keys would break on the day the
        // provider adds one, for a field nobody wanted.
        $block = str_replace(
            'KUNYA: ahmadsyria1300',
            "NOTES: أعيد التفعيل بعد انقطاع\nKUNYA: ahmadsyria1300",
            self::BLOCK,
        );

        $this->assertSame('ahmadsyria1300', app(StructuredBlockParser::class)->parse($block)->kunya);
    }

    public function test_recognized_fields_may_arrive_in_any_order(): void
    {
        $lines = explode("\n", trim(self::BLOCK));
        $body = array_slice($lines, 1, count($lines) - 2);
        $reordered = "=== START ===\n".implode("\n", array_reverse($body))."\n=== END ===";

        $parsed = app(StructuredBlockParser::class)->parse($reordered);

        $this->assertSame('ACC-DF-14897372-36983-66', $parsed->accountId);
        $this->assertSame('ahmadsyria1300', $parsed->kunya);
    }

    public function test_crlf_and_lf_both_parse(): void
    {
        // The block is copied out of a desktop mail client as often as it is
        // typed, and one of those ends its lines differently.
        $lf = app(StructuredBlockParser::class)->parse(self::BLOCK);
        $crlf = app(StructuredBlockParser::class)->parse(str_replace("\n", "\r\n", self::BLOCK));

        $this->assertEquals($lf, $crlf);
    }

    public function test_a_duplicated_recognized_key_is_refused(): void
    {
        // Two serials with different values is a paste that went wrong, and
        // choosing either is choosing at random. The sender can see both lines.
        $block = str_replace(
            'DEVICE_SN: 4PBA059189104K8',
            "DEVICE_SN: 4PBA059189104K8\nDEVICE_SN: 4PBA000000000K9",
            self::BLOCK,
        );

        $this->expectExceptionMessage(StructuredBlockParser::ERR_DUPLICATE_KEY);

        app(StructuredBlockParser::class)->parse($block);
    }

    public function test_a_missing_recognized_key_is_refused(): void
    {
        $block = str_replace("BILLING: bg.28.03\n", '', self::BLOCK);

        $this->expectExceptionMessage(StructuredBlockParser::ERR_MISSING_KEY);

        app(StructuredBlockParser::class)->parse($block);
    }

    public function test_a_value_containing_a_colon_survives(): void
    {
        // Split on the first colon only: provider identifiers contain
        // punctuation, and truncating one would store a serial that matches
        // nothing.
        $block = str_replace('BILLING: bg.28.03', 'BILLING: bg:28:03', self::BLOCK);

        $this->assertSame('bg:28:03', app(StructuredBlockParser::class)->parse($block)->billing);
    }

    public function test_an_unreadable_due_date_is_refused(): void
    {
        // 31 February is not a date, and a lenient parser would roll it into
        // March — a payment due date a month wrong that nobody notices.
        $block = str_replace('DUE_DATE: 28/8/2026', 'DUE_DATE: 31/2/2026', self::BLOCK);

        $this->expectExceptionMessage(StructuredBlockParser::ERR_BAD_DATE);

        app(StructuredBlockParser::class)->parse($block);
    }

    // -- 15, 16, 17: the money -------------------------------------------------

    public function test_the_amount_comes_from_the_end_of_the_line(): void
    {
        $value = FinancialValue::fromLine('التجوال - غير محدود - 95 EUR');

        $this->assertSame('95.00', $value->amount);
    }

    public function test_a_leading_number_in_the_plan_is_not_the_price(): void
    {
        /*
         * The reason this is anchored at the end. A plan description carries
         * digits of its own — an allowance, a speed, a term — and a first-match
         * version would have stored `100` from `100 GB - 45 EUR`, silently, on
         * a column people then filter by.
         */
        $value = FinancialValue::fromLine('100 GB - محدود - 45 EUR');

        $this->assertSame('45.00', $value->amount);
    }

    public function test_a_decimal_amount_is_kept(): void
    {
        $this->assertSame('95.50', FinancialValue::fromLine('التجوال - 95.50 eur')->amount);
        // A decimal comma is how it arrives from several locales, and `95,50`
        // is ninety-five and a half rather than two values.
        $this->assertSame('95.50', FinancialValue::fromLine('التجوال - 95,50 EUR')->amount);
    }

    /**
     * Replaces `test_the_currency_is_normalized_to_uppercase`.
     *
     * That test asserted `eur` became `EUR` on a `currency` property, which was
     * removed with the account's currency field. The code is still REQUIRED by
     * the pattern — it is what anchors the amount to the end of the line — so
     * what matters now is that a lowercase one still locates the amount rather
     * than refusing the line.
     */
    public function test_a_lowercase_currency_still_locates_the_amount(): void
    {
        $this->assertSame('95.00', FinancialValue::fromLine('التجوال - 95 eur')->amount);
    }

    /**
     * The shape the unified extension sends today: LEVANT's own amount, by
     * plan identity, as a bare number. The parser required a currency and
     * refused every one of these blocks.
     */
    public function test_a_bare_levent_amount_is_read_with_two_decimals(): void
    {
        foreach (['65' => '65.00', '65.00' => '65.00', '130' => '130.00', '130.00' => '130.00', ' 130 ' => '130.00', '65.5' => '65.50'] as $line => $expected) {
            $this->assertSame($expected, FinancialValue::fromLine((string) $line)->amount, 'line: '.json_encode($line));
        }
    }

    public function test_a_number_inside_descriptive_text_is_not_read_as_money(): void
    {
        // Without a currency to anchor it, a number in a sentence is not an
        // amount: `Roam Unlimited 130` might be a price, an allowance or a
        // plan code, and guessing writes the wrong money.
        foreach (['Roam Unlimited 130', 'باقة 65 غيغا', '130 شهرياً', '130$', '1e5', '-65', ''] as $line) {
            try {
                FinancialValue::fromLine($line);
                $this->fail('read as money: '.json_encode($line));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(FinancialValue::ERR_UNREADABLE, $e->getMessage());
            }
        }
    }

    public function test_the_current_extension_block_is_applied(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $block = str_replace('FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR', 'FINANCIAL_STATUS: 130', self::BLOCK);

        $result = app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status'], (string) $result['error']);
        $this->assertSame('130.00', (string) $account->fresh()->financial_value_amount);
    }

    /**
     * The owner's rule: a provider block refreshes the plan's amount and never
     * touches `financial_status`, which is LEVANT's own field — the invoice
     * logic reads `مجاني` from it, so overwriting it with `130` made a free
     * device billable on the next invoice.
     */
    public function test_a_provider_block_leaves_financial_status_exactly_as_it_was(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $account->forceFill(['financial_status' => 'مجاني', 'financial_value_amount' => '65.00'])->save();
        $block = str_replace('FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR', 'FINANCIAL_STATUS: 130', self::BLOCK);

        $result = app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status']);
        $fresh = $account->fresh();
        $this->assertSame('مجاني', $fresh->financial_status);
        $this->assertSame('130.00', (string) $fresh->financial_value_amount);
    }

    public function test_the_provider_writer_refuses_financial_status_outright(): void
    {
        // Not merely unused by the block: the writer's allow-list refuses it,
        // so no later caller can reintroduce the overwrite by passing the key.
        [$account, $actor] = $this->readyToEnter();

        try {
            app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation($account, ['financial_status' => '130'], $actor);
            $this->fail('the provider writer accepted financial_status');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(ProviderDetailsWriter::ERR_FIELD_NOT_WRITABLE.':financial_status', $e->getMessage());
        }

        $this->assertNull($account->fresh()->financial_status);
    }

    public function test_an_unreadable_financial_value_writes_nothing(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $block = str_replace('FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR', 'FINANCIAL_STATUS: التجوال', self::BLOCK);

        $result = app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(FinancialValue::ERR_UNREADABLE, $result['error']);
        // Not one field. A block that cannot be read whole is not applied in
        // part — the work item would close over an account that looks entered.
        $this->assertNull($account->fresh()->kit_number);
        $this->assertNull($account->fresh()->financial_value_amount);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->first()->status);
    }

    // -- 3, 4, 23: who may do this ---------------------------------------------

    public function test_a_user_without_the_permission_cannot_process_a_block(): void
    {
        [, $actor] = $this->readyToEnter(grant: false);

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::ERR_PERMISSION_DENIED, $result['error']);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->first()->status);
    }

    public function test_a_disabled_user_cannot_process_a_block(): void
    {
        [, $actor] = $this->readyToEnter();
        $actor->forceFill(['disabled_at' => now()])->save();

        $result = app(ActivationDataEntryService::class)->apply($actor->fresh(), self::BLOCK);

        $this->assertSame(ActivationDataEntryService::ERR_PERMISSION_DENIED, $result['error']);
    }

    public function test_a_direct_service_call_cannot_bypass_the_permission(): void
    {
        /*
         * The service is not only reached from the bot. A console command, an
         * importer or a test calls it directly, and "the handler already
         * checked" is exactly the assumption that turns a direct call into a
         * privilege escalation.
         *
         * The actor here is a real, active user with a linked chat — everything
         * except the permission.
         */
        [, $actor] = $this->readyToEnter(grant: false);
        $actor->forceFill(['telegram_chat_id' => '950'])->save();

        $result = app(ActivationDataEntryService::class)->apply($actor->fresh(), self::BLOCK);

        $this->assertSame(ActivationDataEntryService::ERR_PERMISSION_DENIED, $result['error']);
    }

    public function test_a_user_without_the_permission_cannot_open_the_page(): void
    {
        [, $actor] = $this->readyToEnter(grant: false);
        $this->loginFresh($actor);

        $this->getJson('/api/accounts/activation-data-entry')->assertStatus(403);
    }

    // -- 10, 18: matching ------------------------------------------------------

    public function test_an_alias_matching_no_account_is_refused(): void
    {
        [, $actor] = $this->readyToEnter();
        $block = str_replace('KUNYA: ahmadsyria1300', 'KUNYA: ahmadsyria9999', self::BLOCK);

        $result = app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(ActivationDataEntryService::ERR_ACCOUNT_NOT_MATCHED, $result['error']);
    }

    public function test_two_accounts_cannot_share_a_number_in_the_first_place(): void
    {
        /*
         * The "several matches" case, and where it is actually prevented.
         *
         * `account_number` is unique, so the service's `count() !== 1` can only
         * ever see zero or one — the many branch is unreachable through the
         * schema. It stays as written rather than being simplified to
         * `=== null`, because the day somebody relaxes that index the service
         * must refuse rather than pick, and a test that asserted only the zero
         * case would not have said so.
         *
         * This asserts the real guard: the database will not let the ambiguous
         * state exist.
         */
        [$account] = $this->readyToEnter();

        $this->expectException(QueryException::class);

        StarlinkAccount::createWithNumber(['account_number' => $account->account_number, 'type' => 'legacy']);
    }

    public function test_a_mini_alias_against_a_standard_account_is_refused(): void
    {
        /*
         * The alias and the account disagree about what this account is.
         * Writing a serial into it would make one of them right by accident,
         * and there is no way afterwards to tell which.
         */
        [$account, $actor] = $this->readyToEnter();
        $account->forceFill(['device_type' => DeviceType::Mini])->save();

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::ERR_TYPE_MISMATCH, $result['error']);
        $this->assertNull($account->fresh()->kit_number);
    }

    public function test_an_account_with_no_task_is_refused(): void
    {
        [$account, $actor] = $this->readyToEnter();
        ActivationDataEntryTask::query()->delete();

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::ERR_NO_PENDING_TASK, $result['error']);
        $this->assertNull($account->fresh()->kit_number);
    }

    // -- 19, 20, 21, 22: applying ----------------------------------------------

    public function test_a_valid_block_completes_the_task_and_fills_the_account(): void
    {
        [$account, $actor] = $this->readyToEnter();

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status']);
        $this->assertSame('1300', $result['account_number']);

        $account = $account->fresh();
        $this->assertSame('ACC-DF-14897372-36983-66', $account->acc_number);
        $this->assertSame('JAMEEL ALKURDI 1300', $account->account_name);
        $this->assertSame('KIT4059010954MQ', $account->kit_number);
        $this->assertSame('4PBA059189104K8', $account->serial_number);
        $this->assertSame('ut21401101-03128002-9996f08d', $account->ut_number);
        // `financial_status` is LEVANT's own field and the block no longer
        // writes it — this test used to assert the raw line landed there. The
        // amount is the one financial fact a provider block carries.
        $this->assertNull($account->financial_status);
        $this->assertSame('95.00', (string) $account->financial_value_amount);
        $this->assertSame('bg.28.03', $account->billing_account);
        $this->assertSame('ahmadsyria1300', $account->provider_alias);
        $this->assertSame('2026-08-28', $account->payment_due_date->format('Y-m-d'));

        $task = ActivationDataEntryTask::query()->first();
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->status);
        $this->assertSame($actor->id, (int) $task->completed_by_user_id);
        $this->assertNotNull($task->completed_at);
    }

    public function test_status_does_not_move_allocation_or_the_machine_column(): void
    {
        /*
         * `STATUS` is what the provider says about their service. The account
         * also carries an allocation status and a machine-owned service column
         * that the activation workflow moves, and a provider's word arriving in
         * either of those would change what the account is available for.
         *
         * The model has a shim that mirrors `service_status` into the machine
         * column for exactly two values, which is correct for the writers it
         * was built for and wrong for this one. So the block says `غير فعال`
         * here: under the shim that is precisely the value that would have
         * flipped allocation's view of the account.
         */
        [$account, $actor] = $this->readyToEnter();
        $before = $account->fresh();
        $block = str_replace('STATUS: فعال', 'STATUS: غير فعال', self::BLOCK);

        app(ActivationDataEntryService::class)->apply($actor, $block);

        $after = $account->fresh();
        // Recorded as the owner's simplification, not as the provider's word:
        // any "not active" is `إيقاف مؤقت`. This used to assert `غير فعال`
        // landed verbatim, which is how unapproved vocabulary reached the column.
        $this->assertSame(ServiceStatus::Suspended->value, $after->service_status, 'the provider status was not recorded');
        $this->assertSame($before->inventory_service_status, $after->inventory_service_status);
        $this->assertSame($before->allocation_status, $after->allocation_status);
        $this->assertSame($before->availability_status, $after->availability_status);
        $this->assertSame(
            $before->activated_at?->toIso8601String(),
            $after->activated_at?->toIso8601String(),
        );
        $this->assertSame($before->activated_by_user_id, $after->activated_by_user_id);
    }

    public function test_an_identical_replay_changes_nothing(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $service = app(ActivationDataEntryService::class);

        $service->apply($actor, self::BLOCK);
        $completedAt = ActivationDataEntryTask::query()->first()->completed_at;

        $replay = $service->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_ALREADY_COMPLETED, $replay['status']);
        $this->assertSame('1300', $replay['account_number']);
        $this->assertEquals($completedAt, ActivationDataEntryTask::query()->first()->completed_at);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
    }

    public function test_a_conflicting_replay_does_not_overwrite_what_was_entered(): void
    {
        /*
         * Whoever entered the first block was reading the provider's page at
         * the time. A later, different paste is not evidence that the later one
         * is right, and overwriting on it turns a correction into a corruption
         * that nothing records.
         */
        [$account, $actor] = $this->readyToEnter();
        $service = app(ActivationDataEntryService::class);
        $service->apply($actor, self::BLOCK);

        $conflicting = str_replace('DEVICE_SN: 4PBA059189104K8', 'DEVICE_SN: 4PBA999999999X1', self::BLOCK);
        $result = $service->apply($actor, $conflicting);

        $this->assertSame(ActivationDataEntryService::RESULT_ALREADY_COMPLETED, $result['status']);
        $this->assertSame('4PBA059189104K8', $account->fresh()->serial_number);
    }

    /**
     * The defect: the service took the account's LATEST task whatever its
     * state, so a pending item behind a newer completed one was unreachable —
     * every block answered "already completed" and the item never left the
     * queue.
     */
    public function test_an_older_pending_item_behind_a_newer_completed_one_is_reachable(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $pending = ActivationDataEntryTask::query()->sole();
        $newer = $this->extraTask($account, 'device_stop', ActivationDataEntryTask::STATUS_COMPLETED);
        $newerCompletedAt = $newer->fresh()->completed_at;

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status']);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $pending->fresh()->status);
        $this->assertSame('KIT4059010954MQ', $account->fresh()->kit_number);
        // The finished item is neither reopened nor re-stamped.
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $newer->fresh()->status);
        $this->assertEquals($newerCompletedAt, $newer->fresh()->completed_at);
    }

    public function test_one_block_completes_one_pending_item_the_newest(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $older = ActivationDataEntryTask::query()->sole();
        $newer = $this->extraTask($account, 'device_stop', ActivationDataEntryTask::STATUS_PENDING);

        app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $newer->fresh()->status);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $older->fresh()->status, 'one block closed two items');
    }

    public function test_an_identifier_owned_by_another_account_is_a_clean_refusal(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $other = StarlinkAccount::createWithNumber(['account_number' => '1301', 'type' => 'legacy']);
        $other->forceFill(['kit_number' => 'KIT4059010954MQ'])->save();

        // A clean refusal under its own code — this used to escape as a raw
        // UniqueConstraintViolationException, with no reply and no audit.
        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('account_identifier_conflict', $result['error']);
        $this->assertNull($account->fresh()->kit_number);
        $this->assertNull($account->fresh()->acc_number, 'a neighbouring field landed');
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);

        $event = DB::table('audit_events')->where('action', 'activation.data_entry.rejected')->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('"conflicting_account_id":'.$other->id, (string) $event->metadata);
        $this->assertStringNotContainsString('KIT4059010954MQ', (string) $event->metadata);
    }

    public function test_a_running_activation_on_the_account_refuses_the_block(): void
    {
        [$account, $actor] = $this->readyToEnter();
        // A second activation is open on the same account right now.
        $job = $this->openJobOn($account);
        $this->assertTrue($account->fresh()->activeActivationJob()->exists(), 'the fixture opened no job');

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame('activation_in_progress', $result['error']);
        $this->assertNull($account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
    }

    /**
     * Starlink is authoritative for the status, end to end.
     *
     * This test first asserted the opposite — that a block kept a special
     * LEVANT status such as `محجوز للنقل` and reported it as withheld. The owner
     * revoked that ruling the same day: when a sync happens, the provider's
     * reading IS the status, whatever the account held. The block lands whole
     * and closes the item.
     */
    public function test_a_block_overwrites_a_special_levent_status_and_completes(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $account->forceFill(['service_status' => ServiceStatus::ReservedForTransfer->value])->saveQuietly();

        $result = app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_COMPLETED, $result['status']);
        $fresh = $account->fresh();
        $this->assertSame(ServiceStatus::Active->value, $fresh->service_status);
        $this->assertSame('KIT4059010954MQ', $fresh->kit_number);
        $this->assertSame('95.00', (string) $fresh->financial_value_amount);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, ActivationDataEntryTask::query()->sole()->status);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_a_not_active_block_stops_a_special_status_too(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $account->forceFill(['service_status' => ServiceStatus::Blocked->value])->saveQuietly();
        $block = str_replace('STATUS: فعال', 'STATUS: موقوف', self::BLOCK);

        app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
    }

    public function test_an_unrecognised_status_word_refuses_the_whole_block(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $block = str_replace('STATUS: فعال', 'STATUS: شي غريب', self::BLOCK);

        $result = app(ActivationDataEntryService::class)->apply($actor, $block);

        $this->assertSame(ProviderServiceState::ERR_UNRECOGNISED, $result['error']);
        $this->assertNull($account->fresh()->kit_number);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
    }

    public function test_a_failure_after_the_write_leaves_the_account_and_the_item_untouched(): void
    {
        /*
         * The latest point a block can fail: the provider fields have been
         * written and the item is being closed. Everything goes back — the
         * identifiers, the amount, the status transition — and the item stays
         * pending, so the next attempt starts from the same row.
         */
        [$account, $actor] = $this->readyToEnter();
        $before = $account->fresh();
        ActivationDataEntryTask::saving(function (ActivationDataEntryTask $task): void {
            if ($task->status === ActivationDataEntryTask::STATUS_COMPLETED) {
                throw new \RuntimeException('closing the item failed');
            }
        });
        $block = str_replace(['STATUS: فعال', 'FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR'], ['STATUS: موقوف', 'FINANCIAL_STATUS: 130'], self::BLOCK);

        try {
            app(ActivationDataEntryService::class)->apply($actor, $block);
            $this->fail('the late failure did not propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('closing the item failed', $e->getMessage());
        }

        $after = $account->fresh();
        $this->assertSame($before->serial_number, $after->serial_number);
        $this->assertNull($after->kit_number);
        $this->assertNull($after->ut_number);
        $this->assertNull($after->acc_number);
        $this->assertNull($after->financial_value_amount);
        $this->assertSame($before->service_status, $after->service_status);
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, ActivationDataEntryTask::query()->sole()->status);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    public function test_the_audit_records_the_fields_and_never_the_block(): void
    {
        [, $actor] = $this->readyToEnter();

        app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);

        $event = DB::table('audit_events')->where('action', 'activation.data_entry.completed')->latest('id')->first();

        $this->assertNotNull($event);
        $metadata = (string) $event->metadata;
        $this->assertStringContainsString('DEVICE_SN', $metadata, 'which fields changed is not recorded');
        // The values are not. A customer's serial number in a second store
        // outlives the account row it belongs to.
        $this->assertStringNotContainsString('4PBA059189104K8', $metadata);
        $this->assertStringNotContainsString('JAMEEL ALKURDI', $metadata);
        $this->assertStringNotContainsString('=== START ===', $metadata);
    }

    // -- 5, 6: the page ---------------------------------------------------------

    public function test_the_queue_lists_pending_work_with_its_hierarchy(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $this->loginFresh($actor);

        $body = $this->getJson('/api/accounts/activation-data-entry')->assertOk()->json();

        $this->assertCount(1, $body['tasks']);
        $this->assertSame('1300', $body['tasks'][0]['account']['number']);
        $this->assertSame('مدارس', $body['tasks'][0]['account']['classification']);
        $this->assertSame('المدير محمد', $body['tasks'][0]['account']['entity']);
        $this->assertSame('مدرسة الزهور', $body['tasks'][0]['account']['distribution_place']);
    }

    public function test_the_queue_payload_contains_no_email_at_all(): void
    {
        /*
         * Enforced in the resource, not hidden in React. A field the API sends
         * is in the browser, in the network tab and in anything that logs a
         * response, however the page chooses to render it.
         *
         * The activation flow derives `ahmadsyria1300@shamstar.site` for this
         * very account, so the value is checked as well as the key.
         */
        [, $actor] = $this->readyToEnter();
        $this->loginFresh($actor);

        $wire = (string) $this->getJson('/api/accounts/activation-data-entry')->assertOk()->getContent();

        $this->assertStringNotContainsString('email', strtolower($wire));
        $this->assertStringNotContainsString('shamstar', strtolower($wire));
        $this->assertStringNotContainsString('ahmadsyria', strtolower($wire));
    }

    public function test_the_copy_text_is_the_four_required_lines(): void
    {
        /*
         * Byte-exact, because it is pasted into somebody else's form. The
         * fourth line is the canonical operational number — `1300` for a
         * standard, `M1514` for a mini — and the same four lines the activation
         * workflow already sends to billing.
         */
        [, $actor] = $this->readyToEnter();
        $this->loginFresh($actor);

        $task = $this->getJson('/api/accounts/activation-data-entry')->assertOk()->json('tasks.0');

        $copy = "التصنيف: {$task['account']['classification']}\n"
            ."الجهة: {$task['account']['entity']}\n"
            ."الجهة الفرعية: {$task['account']['distribution_place']}\n"
            .$task['account']['number'];

        $this->assertSame(
            "التصنيف: مدارس\nالجهة: المدير محمد\nالجهة الفرعية: مدرسة الزهور\n1300",
            $copy,
        );
    }

    public function test_completed_items_are_listed_only_when_asked_for(): void
    {
        [, $actor] = $this->readyToEnter();
        app(ActivationDataEntryService::class)->apply($actor, self::BLOCK);
        $this->loginFresh($actor);

        $this->getJson('/api/accounts/activation-data-entry')->assertOk()->assertJsonCount(0, 'tasks');
        $this->getJson('/api/accounts/activation-data-entry?status=completed')
            ->assertOk()->assertJsonCount(1, 'tasks');
    }

    // -- «مكتمل»: closing an item by hand ------------------------------------------
    //
    // The queue had a «مكتملة» tab and no way to reach it: only `apply()` ever
    // completed a task, and `apply()` needs the structured message. These pin
    // both halves of the fix — that the button works, and that it is the *only*
    // thing it does.

    public function test_an_authorised_employee_marks_a_pending_item_complete(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")
            ->assertOk()
            ->assertJsonPath('result', ActivationDataEntryService::RESULT_COMPLETED)
            ->assertJsonPath('task.status', ActivationDataEntryTask::STATUS_COMPLETED)
            ->assertJsonPath('task.account.number', $account->account_number);

        $task->refresh();
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->status);
        $this->assertNotNull($task->completed_at);
        $this->assertSame($actor->id, (int) $task->completed_by_user_id);
    }

    public function test_the_completed_row_moves_between_the_two_tabs(): void
    {
        [, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);

        // Both tabs read the same column, so this is what stops the page from
        // showing a row that left one list and never joined the other.
        $this->getJson('/api/accounts/activation-data-entry')->assertOk()->assertJsonCount(1, 'tasks');

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();

        $this->getJson('/api/accounts/activation-data-entry')->assertOk()->assertJsonCount(0, 'tasks');
        $this->getJson('/api/accounts/activation-data-entry?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'tasks')
            ->assertJsonPath('tasks.0.id', $task->id)
            ->assertJsonPath('tasks.0.completed_by', $actor->name);
    }

    public function test_completion_writes_the_work_item_and_nothing_on_the_account(): void
    {
        /*
         * The requirement this whole action is bounded by. «مكتمل» says the job
         * is finished; it does not say the service is off, the account is
         * spoken for, or the activation went any differently.
         *
         * Compared column by column rather than by naming the few that matter:
         * a named list would pass a year from now while a column added next
         * month moved silently.
         */
        [$account, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $before = DB::table('starlink_accounts')->where('id', $account->id)->first();
        $jobBefore = DB::table('intake_activation_jobs')->where('starlink_account_id', $account->id)->first();
        $submissionsBefore = DB::table('intake_submissions')->orderBy('id')->get()->toArray();

        $this->loginFresh($actor);
        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();

        $this->assertEquals(
            (array) $before,
            (array) DB::table('starlink_accounts')->where('id', $account->id)->first(),
            'completing a data-entry item changed the account row',
        );
        $this->assertEquals((array) $jobBefore, (array) DB::table('intake_activation_jobs')
            ->where('starlink_account_id', $account->id)->first());
        $this->assertEquals($submissionsBefore, DB::table('intake_submissions')->orderBy('id')->get()->toArray());
    }

    public function test_a_second_completion_changes_nothing(): void
    {
        // The double-click, and the retry behind it. One completion, one
        // timestamp, one actor — and the second answer says so rather than
        // failing, because the item is in the state the caller asked for.
        [, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();
        $first = ActivationDataEntryTask::query()->findOrFail($task->id);

        $second = User::factory()->create(['email' => 'second@example.test']);
        $second->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $second->fresh(),
            PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $this->loginFresh($second->fresh());

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")
            ->assertOk()
            ->assertJsonPath('result', ActivationDataEntryService::RESULT_ALREADY_COMPLETED);

        $after = ActivationDataEntryTask::query()->findOrFail($task->id);
        $this->assertSame($first->completed_at?->toIso8601String(), $after->completed_at?->toIso8601String());
        $this->assertSame((int) $first->completed_by_user_id, (int) $after->completed_by_user_id);
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
    }

    public function test_a_user_without_the_permission_cannot_complete_an_item(): void
    {
        [, $actor] = $this->readyToEnter(grant: false);
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertStatus(403);

        $this->assertTrue(ActivationDataEntryTask::query()->findOrFail($task->id)->isPending());
    }

    public function test_the_service_refuses_a_direct_call_without_the_permission(): void
    {
        // The endpoint is not the boundary. `complete()` is reachable from a
        // console command and from a test, and "the controller already checked"
        // is the assumption that turns a direct call into an escalation.
        [, $actor] = $this->readyToEnter(grant: false);
        $task = ActivationDataEntryTask::query()->firstOrFail();

        $result = app(ActivationDataEntryService::class)->complete($actor->fresh(), (int) $task->id);

        $this->assertSame(ActivationDataEntryService::ERR_PERMISSION_DENIED, $result['error']);
        $this->assertTrue(ActivationDataEntryTask::query()->findOrFail($task->id)->isPending());
    }

    public function test_an_unknown_item_is_a_clean_404(): void
    {
        [, $actor] = $this->readyToEnter();
        $this->loginFresh($actor);

        $this->postJson('/api/accounts/activation-data-entry/999999/complete')
            ->assertStatus(404)
            ->assertJsonPath('code', 'activation_data_entry_task_not_found');
    }

    public function test_completion_is_audited_with_the_actor_and_the_item(): void
    {
        [$account, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();
        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")->assertOk();

        $rows = DB::table('audit_events')->where('action', 'activation.data_entry.marked_complete')
            ->orderBy('id')->get();

        $this->assertCount(2, $rows, 'both the completion and the repeat are recorded');
        foreach ($rows as $index => $row) {
            $metadata = json_decode((string) $row->metadata, true);
            $this->assertSame($actor->id, (int) $row->actor_user_id);
            $this->assertSame('success', $row->result);
            $this->assertSame((int) $account->id, $metadata['starlink_account_id']);
            $this->assertSame((int) $task->id, $metadata['activation_data_entry_task_id']);
            $this->assertSame($index === 1, $metadata['already_completed']);
        }
    }

    public function test_a_hand_closed_item_refuses_a_later_block_like_any_other(): void
    {
        /*
         * The consequence of closing an item by hand, pinned rather than left
         * to be discovered. A block arriving afterwards is answered
         * `already_completed` and writes nothing — the same rule that protects
         * entered details from a resend. Closing by hand therefore says no
         * block is coming.
         */
        [$account, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();

        app(ActivationDataEntryService::class)->complete($actor->fresh(), (int) $task->id);
        $result = app(ActivationDataEntryService::class)->apply($actor->fresh(), self::BLOCK);

        $this->assertSame(ActivationDataEntryService::RESULT_ALREADY_COMPLETED, $result['status']);
        // V2 success writes the job's serial at activation, so "the block
        // wrote nothing" now reads as "the serial is still the job's, never
        // the block's" — the old assertNull pinned the ut-era behaviour.
        $this->assertSame('M1HT12345678', $account->fresh()->serial_number, 'the block was written to a closed item');
    }

    public function test_the_completion_route_requires_a_fresh_second_factor(): void
    {
        // The control for the middleware, which the classification registry
        // records but does not exercise.
        [, $actor] = $this->readyToEnter();
        $task = ActivationDataEntryTask::query()->firstOrFail();
        $this->loginFresh($actor);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson("/api/accounts/activation-data-entry/{$task->id}/complete")
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        $this->assertTrue(ActivationDataEntryTask::query()->findOrFail($task->id)->isPending());
    }

    // -- helpers -----------------------------------------------------------------

    /**
     * An activated account with a pending work item, and somebody to enter it.
     *
     * @return array{0:StarlinkAccount, 1:User}
     */
    private function readyToEnter(bool $grant = true): array
    {
        $job = $this->job('1300', DeviceType::Standard);
        $this->activate($job, '910');

        $actor = User::factory()->create(['email' => 'entry@example.test']);
        $actor->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '940'])->save();
        $actor = $actor->fresh();

        if ($grant) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $actor,
                PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
                new GrantExplicitPermissionCommand,
            );
        }

        return [StarlinkAccount::query()->findOrFail($job->starlink_account_id), $actor->fresh()];
    }

    /** Runs the real activation transition. Returns the token, for a replay. */
    private function activate(IntakeActivationJob $job, string $chatId): string
    {
        [$activate] = $this->actions($job);
        $this->billingUser($chatId);

        $result = app(ActivationWorkflowService::class)->activate($activate, $chatId);
        $this->assertSame('activated', $result->status, 'the fixture did not actually activate');

        return $activate;
    }

    /** @return array{0:string,1:string} */
    private function actions(IntakeActivationJob $job): array
    {
        $activate = 'activate_token_1234567890';
        $fail = 'failure_token_12345678901';

        foreach ([['activation', 101, '-1001', 10], ['billing', 202, '-1002', 20]] as [$destination, $messageId, $chat, $topic]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id,
                'destination' => $destination,
            ], [
                'telegram_chat_id' => $chat,
                'telegram_topic_id' => $topic,
                'telegram_message_id' => $messageId,
                'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        foreach ([[ActivationActionType::Activate, $activate], [ActivationActionType::Fail, $fail]] as [$type, $token]) {
            IntakeActivationAction::firstOrCreate([
                'activation_job_id' => $job->id,
                'action' => $type,
            ], [
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHour(),
            ]);
        }

        return [$activate, $fail];
    }

    private function billingUser(string $chatId): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_BILLING,
            'is_admin' => false,
            'telegram_chat_id' => $chatId,
            'disabled_at' => null,
        ])->save();

        return $user;
    }

    private function job(string $accountNumber, DeviceType $deviceType): IntakeActivationJob
    {
        $party = IntakeParty::create(['name' => 'مدارس']);
        $classificationId = $this->classificationFor($party);

        $submission = IntakeSubmission::create([
            'reference' => 'REQ40001', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'JAMEEL ALKURDI', 'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'device_type' => $deviceType->value, 'sender_telegram_id' => '500',
            'classification_id' => $classificationId, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $accountNumber, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => $deviceType,
            'classification_id' => $classificationId,
            'entity_id' => $this->hierarchyIdFor('entities', 'المدير محمد', $classificationId),
            'distribution_place_id' => $this->hierarchyIdFor('distribution_places', 'مدرسة الزهور', $classificationId),
            'allocation_status' => AllocationStatus::Reserved,
            'allocation_order' => StarlinkAccount::query()->count(),
            'service_status' => 'غير فعال',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'package' => '100gb', 'reserved_at' => now(),
        ])->save();

        return IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس', 'device_type' => $deviceType,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'JAMEEL ALKURDI',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);
    }

    /** A second work item on the same account, as a later lifecycle request leaves one. */
    private function extraTask(StarlinkAccount $account, string $operation, string $status): ActivationDataEntryTask
    {
        $submission = IntakeSubmission::create([
            'reference' => $status === ActivationDataEntryTask::STATUS_COMPLETED ? 'REQ49100' : 'REQ49200', 'command' => $operation,
            'identifier_type' => 'account_number', 'identifier_value' => $account->account_number,
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $account->classification_id,
            'priority' => 'normal', 'status' => 'done', 'approval_status' => 'approved',
        ]);

        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'activation_job_id' => null,
            'submission_id' => $submission->id,
            'operation' => $operation,
            'starlink_account_id' => $account->id,
            'status' => $status,
            'completed_at' => $status === ActivationDataEntryTask::STATUS_COMPLETED ? now()->subHour() : null,
        ])->save();

        return $task;
    }

    /** An activation open on the account RIGHT NOW — the job owns its identity and status. */
    private function openJobOn(StarlinkAccount $account): IntakeActivationJob
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQ40002', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA077777777',
            'holder_name' => 'SECOND', 'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $account->classification_id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        return IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $account->classification_id,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'SECOND',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);
    }

    /**
     * The hierarchy row the page reads names from.
     *
     * The account carries both the historical text and the foreign key; the
     * queue payload reads the key, so a fixture that set only the text would
     * produce empty names and a copy text that passed while saying nothing.
     */
    private function hierarchyIdFor(string $table, string $name, int $classificationId): int
    {
        $existing = DB::table($table)->where('name', $name)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        $parent = $table === 'entities'
            ? ['classification_id' => $classificationId]
            : ['entity_id' => $this->hierarchyIdFor('entities', 'المدير محمد', $classificationId)];

        return (int) DB::table($table)->insertGetId($parent + [
            'name' => $name,
            'name_normalized' => $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A session that passes auth + verified 2FA, as the route requires. */
    private function loginFresh(User $user): void
    {
        app('auth')->forgetGuards();
        $fresh = User::query()->findOrFail($user->getKey());

        $svc = app(TwoFactorService::class);
        if (! $svc->isEnrolled($fresh)) {
            $payload = $svc->beginSetup($fresh);
            $svc->confirmSetup($fresh, $this->totpCodeFor($payload['secret']));
            $fresh->refresh();
        }

        $this->actingAs($fresh);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
