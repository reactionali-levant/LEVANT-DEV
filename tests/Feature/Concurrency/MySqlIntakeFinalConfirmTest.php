<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The final confirmation of an existing-account request, on the engine
 * production runs.
 *
 * ## The defect this file was written for
 *
 * `intake_submissions.identifier_type` was created as `varchar(8)` for the two
 * values the wizard had then — `ut` and `serial`. Every existing-account
 * request type writes `account_number`, which is fourteen characters.
 *
 * On MySQL under `STRICT_TRANS_TABLES` that insert is rejected outright:
 * SQLSTATE 22001, error 1406, "Data too long for column 'identifier_type'". The
 * `QueryException` escaped through `IntakeBotService::confirmReview()` to the
 * webhook, which logged it and answered 200 — so the sender saw the review
 * screen, pressed «إرسال البلاغ ✅», and nothing at all came back.
 *
 * **SQLite does not enforce `VARCHAR(n)`.** It stores whatever it is given, so
 * the default suite inserted `account_number` into a column eight characters
 * wide and went green. That is the entire reason five request types shipped
 * broken with tests covering them: the tests were run on an engine where the
 * only failing constraint does not exist.
 *
 * The bot flow is driven end to end here — `menu:*`, the answers, then the
 * `rv:send` tap — because the defect lives on the confirm path and the existing
 * suites stopped at the account-number step and called
 * `SenderRequestSubmissionService::submit()` directly.
 *
 * Requires MySQL and `DB_DATABASE=starlink_helper_concurrency`; run with
 * `composer test:mysql`. It skips rather than fails elsewhere, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping
 * can never be mistaken for passing.
 */
final class MySqlIntakeFinalConfirmTest extends TestCase
{
    use InteractsWithIntakeTelegram;

    private const SUPERVISOR_CHAT = '8218990679';

    private const OPERATOR_CHAT = '8218990680';

    private const SENDER_CHAT = '8218990681';

    private static bool $migrated = false;

    /** @see MySqlRoutingConcurrencyTest — same reasoning, same list. */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    /** @return list<string> */
    private function sent(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        $this->truncateEverything();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = $this->entityNamed('فرع الشمال');
        $this->place = $this->placeNamed($this->entity, 'مدرسة الزهور');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();

        $this->makeSupervisor();
        $this->makeOperator();
        $this->makeSender();

        $telegram = $this->fakeIntakeTelegram();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guards: every other test here skips on the wrong driver,
        // so a misconfigured run reports "OK, some tests were skipped" and looks
        // like success. This one states the engine out loud.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertGreaterThanOrEqual(8, (int) DB::scalar('SELECT VERSION()'));
    }

    public function test_the_identifier_type_column_holds_every_value_the_wizard_writes(): void
    {
        /*
         * The column, asserted directly and on the engine that enforces it.
         *
         * Stated as "long enough for the longest value the wizard writes"
         * rather than as a number, so widening it again for a sixth request
         * type does not have to come back and edit an assertion that would
         * otherwise read as a rule.
         */
        $width = (int) DB::scalar(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'intake_submissions'
               AND COLUMN_NAME = 'identifier_type'"
        );

        $this->assertGreaterThanOrEqual(
            mb_strlen('account_number'),
            $width,
            'identifier_type cannot hold `account_number`, so every existing-account request fails to insert',
        );
    }

    /**
     * The production report, reproduced: a classification supervisor files
     * «بلاغ عطل» against an existing account and presses the send button.
     */
    public function test_a_supervisor_confirms_a_fault_against_an_existing_account(): void
    {
        $submission = $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->assertNotNull($submission, 'the supervisor pressed send and no request was created');
        $this->assertSame('account_number', $submission->identifier_type);
        $this->assertSame('M723', $submission->identifier_value);
        $this->assertSame('fault', $submission->command);
    }

    /** The same failure an operator reproduced independently, minutes later. */
    public function test_an_operator_confirms_a_fault_against_an_existing_account(): void
    {
        $submission = $this->fileFault(self::OPERATOR_CHAT, 'M723');

        $this->assertNotNull($submission, 'the operator pressed send and no request was created');
        $this->assertSame('account_number', $submission->identifier_type);
    }

    /**
     * The control.
     *
     * A sender was never reported as failing — because nobody tried one on
     * production, not because the path differs. Without this, a fix that only
     * repaired the trusted-initiator route would look complete.
     */
    public function test_a_sender_confirms_a_fault_against_an_existing_account(): void
    {
        $submission = $this->fileFault(self::SENDER_CHAT, 'M723');

        $this->assertNotNull($submission, 'the sender pressed send and no request was created');
        $this->assertSame('account_number', $submission->identifier_type);
    }

    /** @return list<array{0:string}> */
    public static function existingAccountTypes(): array
    {
        return [
            ['fault'],
            ['password_change'],
            ['device_stop'],
            ['device_temporary_stop'],
            ['stopped_device_reactivation'],
            ['plan_change'],
        ];
    }

    /**
     * Every existing-account type, for every initiator, through the confirm tap.
     *
     * One type was reported. All five write the same `identifier_type`, so all
     * five were broken, and fixing only the reported one would have left four
     * to be discovered the same way.
     */
    #[DataProvider('existingAccountTypes')]
    public function test_every_existing_account_type_confirms_for_every_initiator(string $type): void
    {
        foreach ([self::SUPERVISOR_CHAT, self::OPERATOR_CHAT, self::SENDER_CHAT] as $index => $chat) {
            // One account per initiator: the duplicate guard is cross-command
            // and would divert the second confirmation to the duplicate screen,
            // which is a different path from the one under test.
            $number = 'M'.(7300 + $index);
            $this->accountNumbered($number, DeviceType::Mini);

            $submission = $this->runWizard($chat, $type, $number);

            $this->assertNotNull($submission, "{$type} could not be confirmed from chat {$chat}");
            $this->assertSame($type, $submission->command);
            $this->assertSame('account_number', $submission->identifier_type);
            $this->assertSame($number, $submission->identifier_value);
            if ($type === 'plan_change') {
                // The derived pair, through MySQL's JSON column. Compared by
                // key: MySQL stores JSON objects with their keys re-sorted,
                // which is why every reader goes through
                // `PlanChangeIntent::fromPayload()` rather than array order.
                $this->assertEquals(['current_package' => '100gb', 'target_package' => 'unlimited'], $submission->fresh()->payload);
            }
        }
    }

    /**
     * The destination is the account's, for a trusted initiator too.
     *
     * A supervisor holds a whole classification, so "their" branch is not a
     * single answer. The row has to come from the account that was named, not
     * from anything about the person who named it.
     */
    public function test_the_hierarchy_is_persisted_from_the_account_not_the_initiator(): void
    {
        $submission = $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->assertNotNull($submission);
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertSame($this->place->id, $submission->distribution_place_id);
    }

    // -- fixtures ---------------------------------------------------------------

    private function fileFault(string $chat, string $number): ?IntakeSubmission
    {
        $this->accountNumbered($number, DeviceType::Mini);

        return $this->runWizard($chat, 'fault', $number);
    }

    /** Drives the wizard the way a person does, and returns whatever it filed. */
    private function runWizard(string $chat, string $type, string $number): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap($chat, 'menu:'.self::MENU[$type]));
        $bot->handle($this->message($chat, $number));

        foreach (self::ANSWERS[$type] as $answer) {
            $bot->handle(str_starts_with($answer, 'rq:')
                ? $this->tap($chat, $answer)
                : $this->message($chat, $answer));
        }

        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private const MENU = [
        'fault' => 'fault',
        'password_change' => 'password',
        'device_stop' => 'stop',
        'device_temporary_stop' => 'tempstop',
        'stopped_device_reactivation' => 'reactivate',
        'plan_change' => 'planchange',
    ];

    /** What each wizard asks between the account number and the review screen. */
    private const ANSWERS = [
        'fault' => ['لا يوجد اتصال منذ الصباح', 'rq:priority:urgent'],
        'password_change' => ['rq:priority:normal'],
        'device_stop' => ['انتهى العقد'],
        'device_temporary_stop' => ['إجازة صيفية'],
        'stopped_device_reactivation' => [],
        'plan_change' => [],
    ];

    private function accountNumbered(string $number, DeviceType $deviceType): StarlinkAccount
    {
        $existing = StarlinkAccount::query()->where('account_number', $number)->first();
        if ($existing !== null) {
            return $existing;
        }

        $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => $deviceType,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
            // 100 GB, so a plan change has a package to move from.
            'financial_value_amount' => '65.00',
        ])->save();

        return $account;
    }

    private function makeSupervisor(): void
    {
        $user = User::factory()->create(['email' => 'supervisor@example.test']);
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => self::SUPERVISOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'c:'.$this->classification->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $row = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();
    }

    private function makeOperator(): void
    {
        $user = User::factory()->create(['email' => 'operator@example.test']);
        $user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::OPERATOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => self::OPERATOR_CHAT,
            'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($this->classification->id);
    }

    private function makeSender(): void
    {
        $user = User::factory()->create(['email' => 'sender@example.test']);
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::SENDER_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'telegram_id' => self::SENDER_CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();
    }

    private function entityNamed(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeNamed(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** @return array<string,mixed> */
    private function message(string $chat, string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) $chat, 'type' => 'private'],
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $chat, string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId((string) $chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback((string) $chat, $data),
            ],
        ];
    }
}
