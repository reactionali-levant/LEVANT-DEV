<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationMessageFactory;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * «رقم الكتاب» filed on the web, and where it is shown once filed.
 *
 * The web form is held to the destination Classification's setting at the
 * moment of filing — the server decides, the form's control only follows it.
 * Once filed, the company's own staff read it beside the customer's name — the
 * Supervisor's card and pages, the Operator's card, Billing and the internal
 * billing group — and the supplier never does. It is read from the request
 * alone, and only a New Activation is ever asked it.
 */
final class NewActivationBookNumberVisibilityTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SUPERVISOR = '850200';

    private const SENDER = '850100';

    private const FOREIGN_SUPERVISOR = '850400';

    private const SERIAL = 'M1HT12345678';

    private const REFERENCE = '0012/A-26';

    private Classification $classification;

    private Entity $north;

    private DistributionPlace $northPlace;

    private User $supervisorUser;

    private User $senderUser;

    private User $foreignSupervisorUser;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entity($this->classification, 'فرع الشمال');
        $this->northPlace = $this->place($this->north, 'مدرسة الزهور');
        $this->place($this->north, 'مخزن الشمال');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->northPlace = $this->northPlace->fresh();

        $this->supervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR, ['classification_id' => $this->classification->id]);
        $this->supervisorRow($this->classification, $this->supervisorUser, self::SUPERVISOR);

        $this->senderUser = $this->user(User::ROLE_SENDER, self::SENDER, ['entity_id' => $this->north->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id, 'user_id' => $this->senderUser->id, 'is_active' => true,
        ])->save();

        $foreign = Classification::create(['name' => 'شركة الجنوب']);
        $this->foreignSupervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::FOREIGN_SUPERVISOR, ['classification_id' => $foreign->id]);
        $this->supervisorRow($foreign, $this->foreignSupervisorUser, self::FOREIGN_SUPERVISOR);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the web form ------------------------------------------------------------

    public function test_a_classification_that_does_not_ask_draws_no_control_and_files_not_asked(): void
    {
        $this->signInOnTheWeb($this->senderUser);

        $branch = collect($this->getJson('/api/platform/intake/my-entities')->assertOk()->json('entities'))->firstWhere('id', $this->north->id);
        $this->assertFalse($branch['classification']['asks_book_number']);

        $id = $this->fileOnTheWeb()->assertCreated()->json('request.id');

        $this->assertStoredBook($id, BookNumber::NOT_ASKED, null);
    }

    public function test_an_answer_where_the_classification_does_not_ask_is_refused(): void
    {
        $this->signInOnTheWeb($this->senderUser);

        $this->fileOnTheWeb(['book_number_status' => 'none'])
            ->assertStatus(422)->assertJsonPath('code', 'book_number_not_accepted');
        $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => self::REFERENCE])
            ->assertStatus(422)->assertJsonPath('code', 'book_number_not_accepted');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_where_it_asks_a_missing_answer_is_refused_and_never_read_as_none(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);

        $branch = collect($this->getJson('/api/platform/intake/my-entities')->assertOk()->json('entities'))->firstWhere('id', $this->north->id);
        $this->assertTrue($branch['classification']['asks_book_number']);

        $this->fileOnTheWeb()->assertStatus(422)->assertJsonPath('code', 'book_number_required');
        // A client claiming nobody asked is refused the same way.
        $this->fileOnTheWeb(['book_number_status' => 'not_asked'])
            ->assertStatus(422)->assertJsonPath('code', 'book_number_required');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_where_it_asks_a_reference_or_none_is_filed_as_its_state(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);

        $provided = $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => "  #00127\u{200F} "])
            ->assertCreated()->json('request.id');
        $this->assertStoredBook($provided, BookNumber::PROVIDED, '#00127');

        IntakeSubmission::query()->whereKey($provided)->update(['status' => IntakeSubmission::STATUS_NOT_DONE]);
        $none = $this->fileOnTheWeb(['book_number_status' => 'none'])->assertCreated()->json('request.id');
        $this->assertStoredBook($none, BookNumber::NONE, null);
    }

    public function test_a_state_and_a_value_that_disagree_are_refused_by_name(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);

        foreach ([
            'none with a value' => ['book_number_status' => 'none', 'book_number' => self::REFERENCE],
            'provided without one' => ['book_number_status' => 'provided', 'book_number' => '   '],
            'not a reference' => ['book_number_status' => 'provided', 'book_number' => '=1+1'],
            'punctuation alone' => ['book_number_status' => 'provided', 'book_number' => '#/-'],
            'not asked with a value' => ['book_number_status' => 'not_asked', 'book_number' => self::REFERENCE],
        ] as $case => $answer) {
            $this->fileOnTheWeb($answer)->assertStatus(422)->assertJsonPath('code', 'invalid_book_number', $case);
        }

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_no_other_request_type_may_carry_one(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);

        // Each key on its own: either one names a question this type has not.
        foreach ([['book_number_status' => 'none'], ['book_number' => self::REFERENCE]] as $answer) {
            $this->postJson('/api/platform/intake/my-requests', $answer + [
                'type' => 'fault',
                'identifier_value' => '1300',
                'problem' => 'لا يعمل',
            ])->assertStatus(422)
                ->assertJsonPath('code', 'validation_error')
                ->assertJsonValidationErrors(array_keys($answer));
        }

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_duplicate_serial_is_still_refused_with_a_book_number(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);
        $this->fileOnTheWeb(['book_number_status' => 'none'])->assertCreated();

        $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => self::REFERENCE])
            ->assertStatus(422)->assertJsonPath('code', 'duplicate_open_request');

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    // ---- the Supervisor ----------------------------------------------------------

    public function test_the_supervisor_reads_it_on_the_card_the_request_center_and_the_approval_detail(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => self::REFERENCE])
            ->assertCreated()->json('request.id');

        $card = implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR));
        $this->assertStringContainsString(self::SERIAL, $card, 'no approval card reached the Supervisor');
        $this->assertStringContainsString('رقم الكتاب: '.self::REFERENCE, $card);

        $this->signInOnTheWeb($this->supervisorUser);
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))->firstWhere('id', $id);
        $this->assertSame(['status' => 'provided', 'value' => self::REFERENCE, 'display' => self::REFERENCE], $row['book_number']);

        $this->getJson("/api/platform/intake/approvals/{$id}")->assertOk()
            ->assertJsonPath('submission.book_number.display', self::REFERENCE);
    }

    public function test_no_letter_reads_as_no_letter_on_the_card_and_the_page(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb(['book_number_status' => 'none'])->assertCreated()->json('request.id');

        $this->assertStringContainsString(
            'رقم الكتاب: '.BookNumber::NONE_LABEL,
            implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR)),
        );

        $this->signInOnTheWeb($this->supervisorUser);
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))->firstWhere('id', $id);
        $this->assertSame(['status' => 'none', 'value' => null, 'display' => BookNumber::NONE_LABEL], $row['book_number']);
    }

    public function test_a_request_that_was_not_asked_carries_no_line_and_no_value(): void
    {
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb()->assertCreated()->json('request.id');

        $card = implode("\n", $this->telegram->renderedTexts(self::SUPERVISOR));
        // The control: the card was sent, so its silence is about the line.
        $this->assertStringContainsString(self::SERIAL, $card);
        $this->assertStringNotContainsString('رقم الكتاب', $card);

        $this->signInOnTheWeb($this->supervisorUser);
        $row = collect($this->getJson('/api/platform/requests?view=supervisor')->assertOk()->json('items'))->firstWhere('id', $id);
        $this->assertArrayHasKey('book_number', $row);
        $this->assertNull($row['book_number']);
    }

    public function test_a_supervisor_of_another_classification_never_reads_it(): void
    {
        $this->enable();
        $this->signInOnTheWeb($this->senderUser);
        $id = $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => self::REFERENCE])
            ->assertCreated()->json('request.id');

        $this->assertStringNotContainsString(self::REFERENCE, implode("\n", $this->telegram->renderedTexts(self::FOREIGN_SUPERVISOR)));

        $this->signInOnTheWeb($this->foreignSupervisorUser);
        $body = $this->getJson('/api/platform/requests?view=supervisor')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::REFERENCE, (string) $body);
        $this->getJson("/api/platform/intake/approvals/{$id}")->assertNotFound();
    }

    // ---- the Operator, Billing and the groups --------------------------------------

    public function test_the_operator_reads_it_on_their_card_and_their_row(): void
    {
        $submission = $this->filedWithBook();

        $this->assertStringContainsString('رقم الكتاب: '.self::REFERENCE, app(IntakeMessageCatalog::class)->operatorCard($submission));
        $this->assertSame(self::REFERENCE, app(RequestCenterProjector::class)->forOperator($submission, [])['book_number']['display']);
    }

    public function test_billing_and_the_internal_groups_read_it_and_the_supplier_never_does(): void
    {
        $this->enable();
        $this->readyStock();
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb(['book_number_status' => 'provided', 'book_number' => self::REFERENCE])
            ->assertCreated()->json('request.id');
        $this->postJson("/api/platform/intake/my-requests/{$id}/activation-package", ['package' => 'unlimited', 'revision' => 0])
            ->assertOk()->assertJsonPath('result', 'approved');

        $job = IntakeActivationJob::query()->with('submission')->firstOrFail();

        $billing = implode("\n", $this->telegram->renderedTexts('-1002'));
        $supplier = implode("\n", $this->telegram->renderedTexts('-1001'));
        // The controls: both rooms were written to.
        $this->assertStringContainsString('M911', $billing);
        $this->assertStringContainsString(self::SERIAL, $supplier);
        $this->assertStringContainsString('رقم الكتاب: '.self::REFERENCE, $billing);
        $this->assertStringNotContainsString(self::REFERENCE, $supplier);
        $this->assertStringNotContainsString('رقم الكتاب', $supplier);
        $this->assertStringNotContainsString(self::REFERENCE, app(ActivationMessageFactory::class)->activation($job));

        $this->assertSame(self::REFERENCE, app(RequestCenterProjector::class)->forBilling($job, [])['book_number']['display']);

        // The Classification group's topic message is an internal room too.
        $topic = app(IntakeMessageCatalog::class)->topicFor($job->submission, 'مرسل', self::SUPERVISOR);
        $this->assertStringContainsString('رقم الكتاب: '.self::REFERENCE, $topic);
    }

    public function test_the_administrators_submission_list_carries_it(): void
    {
        $this->filedWithBook();
        $this->freshAdmin();

        $item = collect($this->getJson('/api/platform/admin/intake/submissions')->assertOk()->json('items'))->firstWhere('reference', 'BOOKREF1');
        $this->assertSame(self::REFERENCE, $item['book_number']['display']);
    }

    // ---- other types, conversions and history -------------------------------------

    public function test_a_type_other_than_new_activation_shows_none_whatever_its_columns_hold(): void
    {
        // A converted request keeps its columns; the type it is now has no
        // such question, so nothing shows it.
        $fault = $this->filedWithBook();
        $fault->forceFill(['command' => 'fault'])->save();
        $fault = $fault->fresh();

        $this->assertStringNotContainsString('رقم الكتاب', app(IntakeMessageCatalog::class)->operatorCard($fault));
        $this->assertStringNotContainsString('رقم الكتاب', app(IntakeMessageCatalog::class)->approvalRequestCard($fault));
        $this->assertNull(app(RequestCenterProjector::class)->forOperator($fault, [])['book_number']);
        // The control: as a New Activation the same row shows it.
        $fault->forceFill(['command' => 'new_activation'])->save();
        $this->assertStringContainsString('رقم الكتاب', app(IntakeMessageCatalog::class)->operatorCard($fault->fresh()));
    }

    public function test_a_new_activation_is_never_converted_so_nothing_is_fabricated_or_carried(): void
    {
        $this->assertNotContains('new_activation', RequestConversionService::TARGETS);
        $this->assertNotContains('new_activation', RequestConversionService::SOURCES);
        $this->assertSame([], app(RequestConversionService::class)->targetsFor($this->filedWithBook()));
    }

    public function test_a_request_from_before_the_question_reads_not_asked(): void
    {
        // Inserted as a row from before the columns: nothing names them.
        DB::table('intake_submissions')->insert([
            'reference' => 'LEGACY01', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => '4PBA00012345', 'holder_name' => 'Ahmad Ali', 'sender_telegram_id' => self::SENDER,
            'status' => 'pending', 'device_type' => 'standard', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacy = IntakeSubmission::query()->where('reference', 'LEGACY01')->firstOrFail();

        $this->assertSame(BookNumber::NOT_ASKED, $legacy->book_number_status);
        $this->assertNull($legacy->book_number);
        $this->assertNull(BookNumber::of($legacy)->projection());
        $card = app(IntakeMessageCatalog::class)->approvalRequestCard($legacy);
        $this->assertStringContainsString('Ahmad Ali', $card);
        $this->assertStringNotContainsString('رقم الكتاب', $card);
    }

    // ---- helpers ------------------------------------------------------------------

    private function enable(): void
    {
        $this->classification->forceFill(['new_activation_book_number_enabled' => true])->save();
    }

    /** @param array<string,mixed> $extra */
    private function fileOnTheWeb(array $extra = []): TestResponse
    {
        return $this->postJson('/api/platform/intake/my-requests', $extra + [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->north->id,
            'public_code' => $this->northPlace->public_code,
            'identifier_value' => self::SERIAL,
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ]);
    }

    private function filedWithBook(): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'BOOKREF1', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => self::SERIAL, 'holder_name' => 'Ahmad Ali', 'device_type' => 'mini',
            'sender_telegram_id' => self::SENDER, 'sender_label' => 'مرسل', 'status' => 'pending',
            'priority' => 'normal', 'classification_id' => $this->classification->id,
            'book_number_status' => BookNumber::PROVIDED, 'book_number' => self::REFERENCE,
        ])->fresh();
    }

    private function assertStoredBook(int $id, string $status, ?string $value): void
    {
        $submission = IntakeSubmission::query()->findOrFail($id);

        $this->assertSame($status, $submission->book_number_status);
        $this->assertSame($value, $submission->book_number);
    }

    private function readyStock(): void
    {
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M911']);
        $stock->forceFill(['device_type' => 'mini', 'service_status' => 'جاهز للتفعيل'])->saveQuietly();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function supervisorRow(Classification $classification, User $user, string $chat): void
    {
        $row = IntakePartySupervisor::create([
            'classification_id' => $classification->id, 'name' => 'مشرف '.$chat, 'telegram_id' => $chat, 'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();
    }

    /** @param array<string,int> $grant */
    private function user(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@book.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    private function signInOnTheWeb(User $user): void
    {
        if (! $user->hasTwoFactorEnrolled()) {
            $service = app(TwoFactorService::class);
            $payload = $service->beginSetup($user);
            $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        }

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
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
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $code = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($code % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
