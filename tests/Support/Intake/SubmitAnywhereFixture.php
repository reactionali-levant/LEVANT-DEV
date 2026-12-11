<?php

declare(strict_types=1);

namespace Tests\Support\Intake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;

/**
 * Two Classifications, each a whole working branch — a Supervisor, an
 * Operator, an Intake Group, Entities, Places and an account — and a third
 * that is switched off, for the submit-anywhere tests.
 *
 *   A «شركة الشام»  — home of the Sender, Supervisor A and Operator A.
 *                      Entity EA → Place PA. Account 1300.
 *   B «شركة النور»  — nobody above is assigned here. Entity EB → Places PB1,
 *                      PB2, PB_DEAD (inactive), PB_UNLINKED (active, its
 *                      assignment to EB inactive); Entity EB2 → Place PB3
 *                      (EB2's only); Entity EB_DEAD (inactive). Account 2400
 *                      at EB/PB1, also known by Serial, UT, KIT and ACC.
 *   C «شركة مغلقة»  — inactive, with an active Entity EC and Place PC.
 *
 * The requests are filed through the real bot and approval flows.
 */
trait SubmitAnywhereFixture
{
    use InteractsWithIntakeTelegram;

    protected const SENDER = '771100';

    protected const SUPERVISOR_A = '771200';

    protected const SUPERVISOR_B = '771300';

    protected const OPERATOR_A = '771400';

    protected const OPERATOR_B = '771500';

    protected const GROUP_A = '-100771001';

    protected const GROUP_B = '-100771002';

    protected Classification $a;

    protected Classification $b;

    protected Classification $c;

    protected Entity $ea;

    protected Entity $eb;

    protected Entity $eb2;

    protected Entity $ebDead;

    protected Entity $ec;

    protected DistributionPlace $pa;

    protected DistributionPlace $pb1;

    protected DistributionPlace $pb2;

    protected DistributionPlace $pb3;

    protected DistributionPlace $pbDead;

    protected DistributionPlace $pbUnlinked;

    protected DistributionPlace $pc;

    protected StarlinkAccount $accountA;

    protected StarlinkAccount $accountB;

    protected User $sender;

    protected User $supervisorA;

    protected User $supervisorB;

    protected User $operatorA;

    protected User $operatorB;

    protected IntakePartySupervisor $supervisorRowA;

    protected IntakePartySupervisor $supervisorRowB;

    protected IntakeOperator $operatorRowA;

    protected IntakeOperator $operatorRowB;

    protected FakeIntakeTelegramClient $telegram;

    protected function setUpSubmitAnywhere(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->a = Classification::create(['name' => 'شركة الشام']);
        $this->b = Classification::create(['name' => 'شركة النور']);
        $this->c = Classification::create(['name' => 'شركة مغلقة']);
        $this->group($this->a, self::GROUP_A);
        $this->group($this->b, self::GROUP_B);

        $this->ea = $this->entity($this->a, 'فرع الشام');
        $this->eb = $this->entity($this->b, 'فرع النور');
        $this->eb2 = $this->entity($this->b, 'فرع النور الثاني');
        $this->ebDead = $this->entity($this->b, 'فرع النور الموقوف');
        $this->ec = $this->entity($this->c, 'فرع مغلق');

        $this->pa = $this->place($this->ea, 'مدرسة الشام');
        $this->pb1 = $this->place($this->eb, 'مدرسة النور');
        $this->pb2 = $this->place($this->eb, 'مستوصف النور');
        $this->pb3 = $this->place($this->eb2, 'مكتب النور الثاني');
        $this->pbDead = $this->place($this->eb, 'مدرسة موقوفة');
        $this->pbUnlinked = $this->place($this->eb, 'مكان مفصول');
        $this->place($this->ebDead, 'مكان تحت فرع موقوف');
        $this->pc = $this->place($this->ec, 'مكان مغلق');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $this->ebDead->forceFill(['is_active' => false])->save();
        $this->c->forceFill(['is_active' => false])->save();
        $this->pbDead->forceFill(['is_active' => false])->save();
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->eb->id)
            ->where('distribution_place_id', $this->pbUnlinked->id)
            ->update(['is_active' => false]);
        foreach (['ea', 'eb', 'eb2', 'ebDead', 'ec', 'pa', 'pb1', 'pb2', 'pb3', 'pbDead', 'pbUnlinked', 'pc'] as $row) {
            $this->{$row} = $this->{$row}->fresh();
        }

        $this->accountA = $this->account('1300', $this->a, $this->ea, $this->pa);
        $this->accountB = $this->account('2400', $this->b, $this->eb, $this->pb1);
        $this->accountB->forceFill([
            'serial_number' => 'UTSERIAL2400',
            'ut_number' => 'UT2400TERMINAL',
            'kit_number' => 'KIT2400',
            'acc_number' => 'ACC-2400-0000',
        ])->save();

        $this->sender = $this->platformUser(User::ROLE_SENDER, self::SENDER, ['entity_id' => $this->ea->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER,
            'label' => 'مرسل الشام',
            'classification_id' => $this->a->id,
            'entity_id' => $this->ea->id,
            'user_id' => $this->sender->id,
            'is_active' => true,
        ])->save();

        [$this->supervisorA, $this->supervisorRowA] = $this->supervisor($this->a, self::SUPERVISOR_A);
        [$this->supervisorB, $this->supervisorRowB] = $this->supervisor($this->b, self::SUPERVISOR_B);
        [$this->operatorA, $this->operatorRowA] = $this->operator($this->a, self::OPERATOR_A);
        [$this->operatorB, $this->operatorRowB] = $this->operator($this->b, self::OPERATOR_B);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the permission, through its normal grant and revoke --------------------------------

    protected function grantAnywhere(User $user): void
    {
        app(PlatformPermissionService::class)->grantExplicitPermission(
            $this->permissionManager(),
            $user,
            PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE,
        );
    }

    protected function revokeAnywhere(User $user): void
    {
        app(PlatformPermissionService::class)->revokeExplicitPermission(
            $this->permissionManager(),
            $user,
            PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE,
        );
    }

    protected function permissionManager(): User
    {
        $manager = User::query()->where('email', 'manager@anywhere.test')->first();
        if ($manager !== null) {
            return $manager;
        }

        $manager = User::factory()->create(['email' => 'manager@anywhere.test']);
        $manager->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $manager,
            PlatformPermissionService::PERMISSIONS_MANAGE,
            app(GrantExplicitPermissionCommand::class),
        );

        return $manager->fresh();
    }

    // ---- the bot ----------------------------------------------------------------------------

    /**
     * An existing-account request, typed into the bot by `$chat`, up to the
     * press of «إرسال». Returns the request filed, or null.
     */
    protected function fileForAccount(string $chat, string $menu, string $identifier): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, $menu));
        $bot->handle($this->message($chat, $identifier));
        if ($menu !== 'menu:reactivate') {
            $bot->handle($this->message($chat, $menu === 'menu:fault' ? 'الجهاز لا يقلع' : 'الجهاز لم يعد مستخدماً'));
        }
        if ($menu === 'menu:fault') {
            $bot->handle($this->tap($chat, 'rq:priority:normal'));
        }
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        $this->resetConversations();

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** «تفعيل جديد» up to the routing question: the serial, then whatever routing asks. */
    protected function startNewActivation(string $chat, string $serial = 'M1HT12345678'): void
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, 'menu:new'));
        $bot->handle($this->message($chat, $serial));
    }

    protected function say(string $chat, string $text): void
    {
        app(IntakeBotService::class)->handle($this->message($chat, $text));
    }

    /** The rest of «تفعيل جديد» once the destination is resolved. Returns the request filed, or null. */
    protected function finishNewActivation(string $chat): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = app(IntakeBotService::class);
        $bot->handle($this->message($chat, 'Ahmad Ali'));
        $bot->handle($this->tap($chat, 'rq:priority:normal'));
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        $this->resetConversations();

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    protected function pressAs(string $chat, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chat],
            'message' => ['message_id' => 5000, 'chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]]);
    }

    /** @return list<string> every callback drawn on any message this chat was sent */
    protected function callbacksTo(string $chat): array
    {
        $callbacks = [];
        foreach ($this->telegram->renderHistoryFor($chat) as $message) {
            array_push($callbacks, ...$message->callbackData());
        }

        return $callbacks;
    }

    /** @return list<string> every text this chat was sent that names the request */
    protected function messagesAbout(string $chat, IntakeSubmission $submission): array
    {
        return array_values(array_filter(
            $this->telegram->renderedTexts($chat),
            fn (string $text): bool => str_contains($text, (string) $submission->reference),
        ));
    }

    protected function resetConversations(): void
    {
        IntakeConversation::query()->delete();
        foreach ([self::SENDER, self::SUPERVISOR_A, self::SUPERVISOR_B, self::OPERATOR_A, self::OPERATOR_B] as $chat) {
            RateLimiter::clear('intake:'.$chat);
            RateLimiter::clear('intake-bot:'.$chat);
        }
    }

    // ---- the estate -------------------------------------------------------------------------

    protected function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    protected function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $entity->id, 'distribution_place_id' => $place->id],
            ['is_active' => true],
        );

        return $place;
    }

    protected function account(string $number, Classification $classification, Entity $entity, DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subMonth(),
        ])->save();

        return $account->fresh();
    }

    private function group(Classification $classification, string $chat): void
    {
        $group = IntakeGroup::create(['name' => 'مجموعة '.$classification->name, 'telegram_chat_id' => $chat, 'is_active' => true]);
        $classification->forceFill(['intake_group_id' => $group->id])->save();
    }

    /** @return array{User,IntakePartySupervisor} */
    private function supervisor(Classification $classification, string $chat): array
    {
        $user = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, $chat, ['classification_id' => $classification->id]);
        $party = IntakeParty::create(['name' => $classification->name]);
        $party->forceFill(['classification_id' => $classification->id])->save();
        $row = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$classification->name,
            'telegram_id' => $chat,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return [$user, $row->fresh()];
    }

    /**
     * The Classification's Operator, relaying its Senders' conversations into
     * the Classification's own chat — an Operator may link a group that is
     * also an Intake Group, and here each does, so "A's relay" and "A's
     * group" are one chat as the tests name them.
     *
     * @return array{User,IntakeOperator}
     */
    private function operator(Classification $classification, string $chat): array
    {
        $user = User::factory()->create(['email' => 'operator-'.$chat.'@anywhere.test', 'telegram_chat_id' => $chat]);
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_linked_at' => now()])->save();
        $row = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $chat,
            'is_active' => true,
            'relay_chat_id' => $classification->is($this->a) ? self::GROUP_A : self::GROUP_B,
            'relay_enabled' => true,
        ]);
        $row->assignedClassifications()->sync([$classification->id]);

        return [$user->fresh(), $row->fresh()];
    }

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@anywhere.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => [
                'message_id' => $this->customerCallbackMessageId($chatId),
                'chat' => ['id' => $chatId, 'type' => 'private'],
            ],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }
}
