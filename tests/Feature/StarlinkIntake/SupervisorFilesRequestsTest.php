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
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A classification supervisor files a request, choosing the branch by code.
 *
 * `RequestDestinationService` has always said this was allowed — "a
 * classification supervisor holds `classification_id` grants, and gets the
 * active Entities inside them. They submit on behalf of the branch they
 * supervise." Nothing implemented it: `SenderIdentityResolver` required the
 * `sender` role and an entity-level assignment, so a supervisor was refused
 * several frames before the service built to accept them ever ran, and the
 * message they saw told them to get an entity linked — which their role does
 * not have and does not need.
 *
 * The routing machine needed no change. It already asks for an Entity code
 * whenever more than one is authorised, which is every supervisor covering a
 * classification with two branches.
 */
final class SupervisorFilesRequestsTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '9001';

    private Classification $mine;

    private Entity $north;

    private Entity $south;

    private DistributionPlace $northPlace;

    private DistributionPlace $southPlace;

    private User $supervisor;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entityFor($this->mine, 'فرع الشمال');
        $this->south = $this->entityFor($this->mine, 'فرع الجنوب');

        $this->northPlace = $this->placeFor($this->north, 'مدرسة الزهور');
        $this->southPlace = $this->placeFor($this->south, 'مدرسة النور');
        // A spare in each branch, so the place question is always asked rather
        // than auto-answered — a code sent to a question nobody asked is read
        // as the answer to the next one.
        $this->placeFor($this->north, 'مخزن الشمال');
        $this->placeFor($this->south, 'مخزن الجنوب');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->northPlace = $this->northPlace->fresh();
        $this->southPlace = $this->southPlace->fresh();

        /*
         * A supervisor, and deliberately nothing else.
         *
         * One classification grant, no `intake_senders` row and no entity
         * grant — exactly the shape the owner created through the UI and the
         * shape that used to be refused.
         */
        $this->supervisor = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => self::CHAT,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->supervisor->id,
            'classification_id' => $this->mine->id,
            'granted_at' => now(),
        ])->save();

        /*
         * The row the bot recognises a chat by.
         *
         * `IntakeBotService` looks a private chat up in `intake_senders` and
         * `intake_party_supervisors` before any command runs — without one of
         * those the update is ignored and nothing replies at all. This is what
         * the classification detail page creates when a supervisor's Telegram
         * is linked, so the fixture mirrors it.
         */
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->mine->id])->save();
        $supervisorRow = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->mine->id,
            'name' => 'المشرف',
            'telegram_id' => self::CHAT,
            'is_active' => true,
        ]);
        $supervisorRow->forceFill(['user_id' => $this->supervisor->id])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '1300', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->mine->id,
            'entity_id' => $this->north->id,
            'distribution_place_id' => $this->northPlace->id,
            'is_active' => true,
        ])->save();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    public function test_the_resolver_accepts_a_supervisor(): void
    {
        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);

        $this->assertNull($resolved['reason']);
        $this->assertNotNull($resolved['identity']);
        // No single branch and no compatibility row: both are what a supervisor
        // does not have, and both used to be the refusal.
        $this->assertNull($resolved['identity']->entity);
        $this->assertNull($resolved['identity']->sender);
        $this->assertSame($this->mine->id, $resolved['identity']->classification->id);
    }

    public function test_a_supervisor_is_asked_for_a_branch_code(): void
    {
        $service = app(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        $messages = $this->allMessages();

        // The refusal that used to arrive here, by its exact wording.
        $this->assertStringNotContainsString('إعداد حسابك غير مكتمل', $messages);
        // Both branch codes offered, and neither branch named.
        $this->assertStringContainsString((string) $this->north->public_code, $messages);
        $this->assertStringContainsString((string) $this->south->public_code, $messages);
        $this->assertStringNotContainsString('فرع الشمال', $messages);
        $this->assertStringNotContainsString('فرع الجنوب', $messages);
    }

    public function test_a_supervisor_files_against_the_branch_it_chose(): void
    {
        $submission = $this->fileAt(
            (string) $this->south->public_code,
            (string) $this->southPlace->public_code,
        );

        $this->assertNotNull($submission, 'the supervisor could not file at all');
        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertSame($this->southPlace->id, $submission->distribution_place_id);
        $this->assertSame($this->mine->id, $submission->classification_id);
        $this->assertSame($this->supervisor->id, $submission->created_by_user_id);
    }

    public function test_a_supervisors_own_activation_uses_the_trusted_transition_without_self_approval(): void
    {
        // V2 approvals bind ready stock immediately or refuse; the fixture
        // provides one mini account for the trusted commit to take.
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M911']);
        $stock->forceFill(['device_type' => 'mini', 'service_status' => 'جاهز للتفعيل'])->saveQuietly();

        $submission = $this->fileAt(
            (string) $this->north->public_code,
            (string) $this->northPlace->public_code,
        );
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission?->approval_status);

        app(IntakeBotService::class)->handle($this->tap("apkg:select:{$submission->id}:unlimited"));
        $submission->refresh();

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id);
        $this->assertSame($this->supervisor->id, $submission->created_by_user_id);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'intake.activation.approval_committed',
            'actor_user_id' => $this->supervisor->id,
        ]);
    }

    public function test_a_supervisor_files_an_existing_account_request_without_code_routing(): void
    {
        $service = app(IntakeBotService::class);
        $service->handle($this->tap('menu:fault'));
        $service->handle($this->update('1300'));

        $messages = $this->allMessages();
        $this->assertStringContainsString('المشكلة', $messages);
        $this->assertStringNotContainsString('رمز الجهة', $messages);
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $messages);

        $identity = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT)['identity'];
        $result = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'fault',
            [
                'identifier_type' => 'account_number',
                'identifier_value' => '1300',
                'device_type' => 'standard',
                'priority' => 'normal',
                'payload' => ['problem' => 'لا يوجد اتصال'],
            ],
            null,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
        );
        $this->assertNull($result['error']);
        $this->assertSame($this->north->id, $result['submission']?->entity_id);
        $this->assertSame($this->supervisor->id, $result['submission']?->created_by_user_id);
    }

    public function test_a_branch_outside_the_supervised_classification_is_refused(): void
    {
        /*
         * The boundary. A supervisor gets the Entities inside their own
         * classification and no others — the grant is what decides, not the
         * fact that a code is valid somewhere.
         */
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = $this->entityFor($foreign, 'فرع غريب');
        $this->placeFor($foreignEntity, 'موقع غريب');
        $this->placeFor($foreignEntity, 'مخزن غريب');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        // The control: a branch they DO supervise still works, so a blanket
        // refusal cannot be mistaken for this rule working.
        $this->assertNotNull($this->fileAt(
            (string) $this->north->public_code,
            (string) $this->northPlace->public_code,
        ));

        $before = (int) IntakeSubmission::query()->max('id');
        $this->runWizard(
            (string) $foreignEntity->fresh()->public_code,
            (string) DistributionPlace::query()->where('entity_id', $foreignEntity->id)->firstOrFail()->public_code,
        );

        $this->assertSame(
            $before,
            (int) IntakeSubmission::query()->max('id'),
            'a supervisor filed against a classification they do not supervise',
        );
    }

    public function test_two_classification_grants_are_refused(): void
    {
        /*
         * `authorizedEntitiesFor()` returns nothing for a supervisor holding
         * two classifications, so accepting one here would produce an identity
         * that could never reach a destination — a refusal three screens later
         * instead of at the door.
         */
        $second = Classification::create(['name' => 'شركة الفرات']);
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->supervisor->id,
            'classification_id' => $second->id,
            'granted_at' => now(),
        ])->save();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);

        $this->assertNull($resolved['identity']);
        $this->assertSame(SenderIdentityResolver::DENY_ASSIGNMENT_UNUSABLE, $resolved['reason']);
    }

    public function test_an_inactive_classification_is_refused(): void
    {
        /*
         * Refused as an unusable assignment, not as an inactive classification.
         *
         * `UserAssignmentService::scopeFor()` runs `problemsFor()` first and
         * returns null for a target that is deactivated, so the reason is
         * settled a frame earlier than the classification is even loaded. The
         * refusal is right; the label is the one the assignment layer chose,
         * and asserting the other would be asserting a branch that cannot run.
         */
        $this->mine->forceFill(['is_active' => false])->save();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);

        $this->assertNull($resolved['identity']);
        $this->assertSame(SenderIdentityResolver::DENY_ASSIGNMENT_UNUSABLE, $resolved['reason']);
    }

    // -- helpers ----------------------------------------------------------------

    private function fileAt(string $entityCode, string $placeCode): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->runWizard($entityCode, $placeCode);

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function runWizard(string $entityCode, string $placeCode): void
    {
        $this->telegram = $this->fakeIntakeTelegram();

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($entityCode));
        $service->handle($this->update($placeCode));
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function allMessages(): string
    {
        $sent = [];
        $this->telegram->assertRendered(function (...$args) use (&$sent): bool {
            $sent[] = (string) ($args[1] ?? '');

            return true;
        });

        return implode('
', $sent);
    }

    /** @return array<string,mixed> */
    private function update(string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) self::CHAT, 'type' => 'private'],
                'from' => ['id' => (int) self::CHAT, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) self::CHAT, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId((string) self::CHAT),
                    'chat' => ['id' => (int) self::CHAT, 'type' => 'private'],
                ],
                'data' => $this->customerCallback((string) self::CHAT, $data),
            ],
        ];
    }
}
