<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A sender identifies their device by whatever identifier they hold.
 *
 * The five account-scoped request types accepted only the operational account
 * number; a pasted Serial/UT/KIT/ACC was refused as «رقم غير صالح» even though
 * the estate stores all five identifiers uniquely on the account row. The
 * wizard step now resolves any of the five through the same single authority
 * the submit layer uses (`RequestDestinationService::resolveExistingAccount`),
 * canonicalises `identifier_value` to the account number from the step onward,
 * and teaches the canonical number when the paste was not one.
 *
 * The privacy boundary carries the weight: an out-of-scope identifier and an
 * unknown one answer with one identical sentence; a foreign row can neither
 * match nor manufacture ambiguity (scope-before-match); and Activation V2's
 * serial-only intake is structurally untouched and pinned here.
 */
final class DeviceIdentifierIntakeTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700100';

    private const SERIAL = '4PBA00099001';

    private const UT = 'ut1a2b3c4d-1a2b3c4d-1a2b3c4d';

    private const KIT = 'KITX00700';

    private const ACC = 'ACCX00700';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 200);
        $this->seed700();
    }

    /** @return array<string,array{0:string,1:list<string>}> command => [menu keyword, mid answers] */
    public static function accountScopedFlows(): array
    {
        return [
            'fault' => ['عطل', ['الجهاز لا يقلع', 'rq:priority:normal']],
            'password_change' => ['كلمة المرور', ['rq:priority:normal']],
            'device_stop' => ['ايقاف', ['انتهى العقد']],
            'device_temporary_stop' => ['ايقاف مؤقت', ['إجازة صيفية']],
            'stopped_device_reactivation' => ['اعادة تفعيل', []],
        ];
    }

    // ---- T21: every command takes every identifier kind ----------------------

    #[DataProvider('accountScopedFlows')]
    public function test_each_command_files_by_serial_with_the_canonical_number_stored(string $keyword, array $answers): void
    {
        $this->fakeIntakeTelegram();
        $submission = $this->runFlow($keyword, self::SERIAL, $answers);

        $this->assertNotNull($submission, 'a request filed by serial did not commit');
        $this->assertSame('account_number', $submission->identifier_type);
        $this->assertSame('700', $submission->identifier_value, 'identifier_value is not the canonical account number');
        $this->assertSame('standard', $submission->device_type);
    }

    /** @return array<string,array{0:string}> */
    public static function identifierKinds(): array
    {
        return [
            'account number' => ['700'],
            'serial' => [self::SERIAL],
            'lowercase serial' => ['4pba00099001'],
            'ut with prefix' => [self::UT],
            'ut without prefix' => ['1a2b3c4d-1a2b3c4d-1a2b3c4d'],
            'kit' => [self::KIT],
            'acc' => [self::ACC],
        ];
    }

    #[DataProvider('identifierKinds')]
    public function test_the_fault_step_accepts_every_identifier_kind(string $paste): void
    {
        $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, $paste));

        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('ask_problem', $conversation->step, "the step refused {$paste}");
        $this->assertSame('700', (string) ($conversation->collected['identifier_value'] ?? ''));
        $this->assertSame('account_number', (string) ($conversation->collected['identifier_type'] ?? ''));
    }

    // ---- the teaching line ----------------------------------------------------

    public function test_a_non_account_number_paste_teaches_the_canonical_number(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, self::SERIAL));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === self::CHAT
            && is_string($m) && str_contains($m, 'تم تحديد الجهاز: 700'))->once();
    }

    public function test_an_account_number_paste_is_not_lectured(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));

        $tg->assertNotRendered(fn ($chat, $m, ...$rest) => is_string($m) && str_contains($m, 'تم تحديد الجهاز'));
    }

    // ---- T7/T8: unknown and foreign are one sentence --------------------------

    public function test_unknown_and_foreign_identifiers_get_the_same_scoped_refusal(): void
    {
        $this->seedForeign('4PBA00099002');
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '4PBA99999999'));
        $unknown = $this->lastTo($tg, self::CHAT);

        $bot->handle($this->message(self::CHAT, '4PBA00099002'));
        $foreign = $this->lastTo($tg, self::CHAT);

        $this->assertStringContainsString('لم يتم العثور على جهاز', $unknown);
        $this->assertSame($unknown, $foreign, 'unknown and foreign identifiers are distinguishable — enumeration channel');
        $this->assertSame(0, IntakeSubmission::count());

        // The control: the in-scope serial still advances the step.
        $bot->handle($this->message(self::CHAT, self::SERIAL));
        $this->assertSame(
            'ask_problem',
            IntakeConversation::query()->where('telegram_id', self::CHAT)->value('step'),
        );
    }

    // ---- T9 / T9b: ambiguity fails closed, scope decides it -------------------

    public function test_an_in_scope_cross_column_collision_is_refused_with_the_same_sentence(): void
    {
        // A second in-scope account whose ACC equals the first's account number.
        $collider = (new StarlinkAccount)->forceFill(['account_number' => '4000', 'type' => 'legacy']);
        $collider->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'acc_number' => '700',
            'is_active' => true,
        ])->save();

        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));

        $this->assertStringContainsString('لم يتم العثور على جهاز', $this->lastTo($tg, self::CHAT));
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_a_foreign_row_cannot_turn_an_in_scope_identifier_ambiguous(): void
    {
        // Foreign account wearing this sender's ACC string as its KIT.
        $this->seedForeign(null, kit: self::ACC);
        $this->fakeIntakeTelegram();

        $submission = $this->runFlow('عطل', self::ACC, ['الجهاز لا يقلع', 'rq:priority:normal']);

        $this->assertNotNull($submission, 'a foreign row manufactured ambiguity for an in-scope identifier');
        $this->assertSame('700', $submission->identifier_value);
    }

    // ---- T10: canonicalisation feeds the duplicate guard ----------------------

    public function test_a_fault_by_serial_collides_with_a_stop_by_number_at_the_duplicate_screen(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->runFlow('عطل', self::SERIAL, ['الجهاز لا يقلع', 'rq:priority:normal']);

        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->message(self::CHAT, 'ايقاف'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'انتهى العقد'));
        $bot->handle($this->tap(self::CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::CHAT, 'rv:send'));

        $this->assertSame(1, IntakeSubmission::count(), 'the duplicate screen did not intercept');
        $this->assertSame(
            'duplicate',
            IntakeConversation::query()->where('telegram_id', self::CHAT)->value('step'),
        );
    }

    // ---- T11: Activation V2 stays serial-only ---------------------------------

    public function test_new_activation_still_refuses_every_non_serial_identifier(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        foreach (['700', self::UT, self::KIT, self::ACC] as $paste) {
            $bot->handle($this->message(self::CHAT, 'جديد'));
            $bot->handle($this->message(self::CHAT, $paste));
            $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
            $this->assertSame('ask_identifier', $conversation->step, "new_activation advanced on {$paste}");
            $bot->handle($this->message(self::CHAT, '/الغاء'));
        }

        // Control: a valid serial advances — the refusal above is not a
        // blanket one.
        $bot->handle($this->message(self::CHAT, 'جديد'));
        $bot->handle($this->message(self::CHAT, 'M1HT12345678'));
        $this->assertNotSame(
            'ask_identifier',
            IntakeConversation::query()->where('telegram_id', self::CHAT)->value('step'),
        );
    }

    // ---- shape refusal ---------------------------------------------------------

    public function test_a_multi_word_message_at_the_identifier_step_is_refused_as_a_shape(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, 'الجهاز رقم سبعمئة'));

        $this->assertSame(
            'ask_identifier',
            IntakeConversation::query()->where('telegram_id', self::CHAT)->value('step'),
        );
        $this->assertSame(0, IntakeSubmission::count());
    }

    // ---- helpers ---------------------------------------------------------------

    /** @param list<string> $answers */
    private function runFlow(string $keyword, string $identifier, array $answers): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->message(self::CHAT, $keyword));
        $bot->handle($this->message(self::CHAT, $identifier));
        foreach ($answers as $answer) {
            $bot->handle(str_starts_with($answer, 'rq:')
                ? $this->tap(self::CHAT, $answer)
                : $this->message(self::CHAT, $answer));
        }
        $bot->handle($this->tap(self::CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::CHAT, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function lastTo(object $tg, string $chat): string
    {
        $texts = $this->intakeTelegramFake?->renderedTexts() ?? [];

        return $texts === [] ? '' : (string) end($texts);
    }

    private function seed700(): void
    {
        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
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
            'telegram_id' => self::CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '700', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'serial_number' => self::SERIAL,
            'ut_number' => self::UT,
            'kit_number' => self::KIT,
            'acc_number' => self::ACC,
            'is_active' => true,
        ])->save();
    }

    private function seedForeign(?string $serial, ?string $kit = null): void
    {
        $classification = Classification::create(['name' => 'شركة الفرات']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع غريب'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'موقع غريب'])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '9000', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'serial_number' => $serial,
            'kit_number' => $kit,
            'is_active' => true,
        ])->save();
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
                    'message_id' => $this->customerCallbackMessageId($chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback($chat, $data),
            ],
        ];
    }
}
