<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class OperatorRequestInitiatorTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '880100';

    private User $user;

    private IntakeOperator $operator;

    private Classification $classification;

    private Entity $first;

    private Entity $second;

    private DistributionPlace $place;

    /** @var list<string> */
    private function lastMessage(): string
    {
        $all = $this->messages();

        return $all === [] ? '' : (string) end($all);
    }

    /** @return list<string> */
    private function messages(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'تصنيف المشغل']);
        $this->first = new Entity;
        $this->first->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة الأولى'])->save();
        $this->second = new Entity;
        $this->second->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة الثانية'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->first->id, 'name' => 'المكان الأول'])->save();
        $secondPlace = new DistributionPlace;
        $secondPlace->forceFill(['entity_id' => $this->second->id, 'name' => 'المكان الثاني'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        $this->operator = IntakeOperator::create([
            'user_id' => $this->user->id,
            'telegram_id' => self::CHAT,
            'is_active' => true,
        ]);
        $this->operator->assignedClassifications()->attach($this->classification->id);

        $account = (new StarlinkAccount)->forceFill(['account_number' => '1300', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->first->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
        ])->save();

        $telegram = $this->fakeIntakeTelegram();
    }

    public function test_an_active_linked_operator_resolves_as_a_trusted_request_initiator(): void
    {
        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity'];
        $this->assertNotNull($identity);
        $this->assertSame('operator', $identity->initiatorType);
        $this->assertTrue($identity->isTrustedInitiator());
        $this->assertSame($this->operator->id, $identity->operator?->id);
    }

    public function test_an_operator_files_an_existing_account_request_without_code_routing(): void
    {
        $readiness = app(EntityBoundReadinessService::class)->report();
        $this->assertTrue($readiness['ready'], json_encode($readiness, JSON_UNESCAPED_UNICODE));
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap('menu:fault'));
        $bot->handle($this->message('1300'));

        $all = implode("\n", $this->messages());
        $this->assertStringContainsString('المشكلة', $this->lastMessage());
        $this->assertStringNotContainsString('رمز الجهة', $all);
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $all);

        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity'];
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
        $this->assertSame($this->user->id, $result['submission']?->created_by_user_id);
        $this->assertSame($this->first->id, $result['submission']?->entity_id);
    }

    public function test_an_operator_with_multiple_entities_is_asked_for_an_entity_code_for_activation(): void
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap('menu:new'));
        $bot->handle($this->message('M1HT12345678'));

        $this->assertStringContainsString('رمز الجهة', $this->lastMessage());
        $this->assertStringNotContainsString($this->first->name, $this->lastMessage());
        $this->assertStringNotContainsString($this->second->name, $this->lastMessage());
    }

    public function test_an_operator_files_activation_through_the_trusted_transition(): void
    {
        // V2 approvals bind ready stock immediately or refuse; the fixture
        // provides one mini account for the trusted commit to take.
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M910']);
        $stock->forceFill(['device_type' => 'mini', 'service_status' => 'جاهز للتفعيل'])->saveQuietly();

        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity'];
        $submitted = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'new_activation',
            [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'holder_name' => 'Ahmad Ali',
                'device_type' => 'mini',
                'priority' => 'normal',
            ],
            (string) $this->place->fresh()->public_code,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
            deferApprovalRequest: true,
            entityId: $this->first->id,
        );
        $this->assertNull($submitted['error']);

        $result = app(IntakeApprovalService::class)->approveTrustedWithPackage(
            $this->user,
            $submitted['submission']->id,
            'unlimited',
            0,
        );

        $this->assertSame('approved', $result->status);
        $this->assertNull($result->submission?->approved_by_supervisor_id);
        $this->assertSame($this->user->id, $result->submission?->created_by_user_id);
    }

    public function test_disabled_unlinked_and_out_of_scope_operators_are_denied(): void
    {
        $this->user->forceFill(['disabled_at' => now()])->save();
        $this->assertNull(app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity']);

        $this->user->forceFill(['disabled_at' => null, 'telegram_chat_id' => null])->save();
        $this->assertNull(app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity']);

        $this->user->forceFill(['telegram_chat_id' => self::CHAT])->save();
        $this->operator->assignedClassifications()->detach();
        $this->assertNull(app(RequestInitiatorResolver::class)->fromTelegramChat(self::CHAT)['identity']);
    }

    /** @return array<string,mixed> */
    private function message(string $text): array
    {
        return ['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => 'callback-'.$data,
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }
}
