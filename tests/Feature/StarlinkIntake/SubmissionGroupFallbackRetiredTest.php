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
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * A request goes to its own Classification's group, or to no group at all.
 *
 * Until 2026-09-25 a Classification without a usable group had its requests
 * forwarded to whichever group `STARLINK_INTAKE_CHAT_ID` named — so a new
 * Classification's customers appeared in another business's chat, and nothing
 * on any screen said so. The owner retired that fallback. What disappears is
 * ONLY the forward: the request is still filed, still waits for its approval,
 * and its Operators are still told directly.
 *
 * The retired variable is deliberately POPULATED in every test here. A test
 * that leaves it empty would pass against the old code too, and measure
 * nothing.
 */
final class SubmissionGroupFallbackRetiredTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const RETIRED_GROUP = '-100999';

    private const GROUP_A = '-100111';

    private const OPERATOR_B = '790300';

    private const SUPERVISOR_B = '790200';

    private Classification $withGroup;

    private Classification $withoutGroup;

    private User $senderA;

    private User $senderB;

    private IntakePartySupervisor $supervisorB;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        config()->set('starlink_intake.chat_id', self::RETIRED_GROUP);
        config()->set('starlink_intake.threads.fault', '55');

        $this->withGroup = Classification::create(['name' => 'تصنيف له مجموعة']);
        $this->withoutGroup = Classification::create(['name' => 'تصنيف بلا مجموعة']);
        $this->giveGroup($this->withGroup, self::GROUP_A);

        $entityA = $this->entity($this->withGroup, 'فرع أ');
        $entityB = $this->entity($this->withoutGroup, 'فرع ب');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->account('1300', $entityA);
        $this->account('2300', $entityB);
        $this->account('2301', $entityB);

        $this->senderA = $this->sender('790101', $entityA);
        $this->senderB = $this->sender('790102', $entityB);

        $supervisorUser = $this->platformUser(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR_B, ['classification_id' => $this->withoutGroup->id]);
        $this->supervisorB = IntakePartySupervisor::create([
            'classification_id' => $this->withoutGroup->id,
            'name' => 'مشرف ب',
            'telegram_id' => self::SUPERVISOR_B,
            'is_active' => true,
        ]);
        $this->supervisorB->forceFill(['user_id' => $supervisorUser->id])->save();

        $operatorUser = User::factory()->create(['telegram_chat_id' => self::OPERATOR_B]);
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => self::OPERATOR_B, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->withoutGroup->id]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- 1: the Classification's own group -----------------------------------------

    public function test_a_classification_with_a_valid_group_receives_its_request_there(): void
    {
        $submission = $this->fileFault($this->senderA, '1300');

        $this->assertNotNull($submission->forwarded_at);
        $posts = $this->groupPosts();
        $this->assertCount(1, $posts);
        $this->assertSame(self::GROUP_A, $posts[0]->chatId);
        // The THREAD still falls back to configuration, inside the right group.
        $this->assertSame(55, $posts[0]->threadId);
        $this->assertStringContainsString('1300', $posts[0]->text);
    }

    // ---- 2 + 5: no group, with the retired variable populated -----------------------

    public function test_no_group_sends_nothing_even_though_the_retired_variable_is_set(): void
    {
        $submission = $this->fileFault($this->senderB, '2300');

        $this->assertSame([], $this->groupPosts(), 'a request with no group reached a group chat');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::RETIRED_GROUP));
        // Nothing was delivered, so nothing may claim it was.
        $this->assertNull($submission->forwarded_at);
    }

    public function test_no_group_leaves_the_request_filed_and_the_operator_told(): void
    {
        $submission = $this->fileFault($this->senderB, '2300');

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $submission->approval_status);
        $this->assertTrue($submission->isOperatorActionable());
        $this->assertNull($submission->deleted_at);
        $this->assertNotEmpty(
            $this->mentions(self::OPERATOR_B, (string) $submission->reference),
            'the Operator\'s own notification depends on nothing but the assignment',
        );
    }

    // ---- 3 + 4: a group that may not be used ----------------------------------------

    public function test_an_inactive_group_receives_nothing(): void
    {
        $this->giveGroup($this->withoutGroup, '-100222', active: false);

        $submission = $this->fileFault($this->senderB, '2300');

        $this->assertSame([], $this->groupPosts());
        $this->assertNull($submission->forwarded_at);
    }

    /** @return array<string,array{0:string}> */
    public static function unusableChatIds(): array
    {
        return [
            'malformed' => ['not-a-chat'],
            'empty' => [''],
            'digits and letters' => ['-100abc'],
        ];
    }

    #[DataProvider('unusableChatIds')]
    public function test_a_group_with_an_unusable_chat_id_receives_nothing(string $chatId): void
    {
        $this->giveGroup($this->withoutGroup, $chatId);

        $submission = $this->fileFault($this->senderB, '2300');

        $this->assertSame([], $this->groupPosts());
        $this->assertNull($submission->forwarded_at);
    }

    // ---- 6: approvals and the Operator workflow are untouched ------------------------

    public function test_a_gated_request_without_a_group_is_still_approved_and_handed_to_the_operator(): void
    {
        $this->signInVerified($this->senderB);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'device_stop',
            'identifier_value' => '2300',
            'priority' => 'normal',
            'stop_reason' => 'الجهاز لم يعد مستخدماً',
        ])->assertSuccessful();
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertSame([], $this->mentions(self::OPERATOR_B, (string) $submission->reference));

        $result = app(IntakeApprovalService::class)->approve($this->supervisorB, $submission->id, (int) $submission->command_revision);

        $this->assertSame('approved', $result->status);
        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertTrue($fresh->isOperatorActionable());
        $this->assertNull($fresh->forwarded_at);
        $this->assertNotEmpty($this->mentions(self::OPERATOR_B, (string) $submission->reference));
        $this->assertSame([], $this->groupPosts());
    }

    // ---- 7: configuring a group later replays nothing -------------------------------

    public function test_a_group_configured_later_receives_only_new_requests(): void
    {
        $old = $this->fileFault($this->senderB, '2300');
        $this->giveGroup($this->withoutGroup, '-100333');

        $new = $this->fileFault($this->senderB, '2301');

        $posts = $this->groupPosts();
        $this->assertCount(1, $posts);
        $this->assertSame('-100333', $posts[0]->chatId);
        $this->assertStringContainsString('2301', $posts[0]->text);
        $this->assertStringNotContainsString('2300', $posts[0]->text);
        $this->assertNull($old->fresh()->forwarded_at);
        $this->assertNotNull($new->forwarded_at);
    }

    // ---- 8: never cross-routed ------------------------------------------------------

    public function test_each_classification_is_forwarded_only_to_its_own_group(): void
    {
        $a = $this->fileFault($this->senderA, '1300');
        $b = $this->fileFault($this->senderB, '2300');

        $posts = $this->groupPosts();
        $this->assertCount(1, $posts);
        $this->assertSame(self::GROUP_A, $posts[0]->chatId);
        $this->assertStringContainsString('1300', $posts[0]->text);
        foreach ($this->groupPosts() as $message) {
            $this->assertStringNotContainsString('2300', $message->text);
        }
        $this->assertNotNull($a->forwarded_at);
        $this->assertNull($b->forwarded_at);
    }

    // ---- structural: nothing reads the variable again -------------------------------

    /**
     * The behaviour above is the rule; this is the reason it stays the rule.
     *
     * The defect was a reachable line, and "fall back to the configured group"
     * reads like robustness in a review. As long as runtime code can read a
     * group id out of the environment, one edit re-creates the incident.
     */
    public function test_no_runtime_code_reads_the_retired_submission_group(): void
    {
        $offenders = [];
        /** @var iterable<\SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Database/migrations/')) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                $trimmed = ltrim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//')
                    || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '|')) {
                    continue;
                }
                if (str_contains($line, 'starlink_intake.chat_id') || str_contains($line, 'STARLINK_INTAKE_CHAT_ID')) {
                    $offenders[] = $file->getPathname().':'.($number + 1).' '.trim($line);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "a request group is being read from configuration again:\n  ".implode("\n  ", $offenders)
            ."\nNo Classification group means no forward — never another group.",
        );
    }

    public function test_the_retired_key_is_gone_from_the_shipped_config(): void
    {
        $shipped = require base_path('app/Modules/StarlinkIntake/config/starlink_intake.php');

        $this->assertArrayNotHasKey('chat_id', $shipped);
        // Control: the file is the intake config, not an empty array.
        $this->assertArrayHasKey('threads', $shipped);
        $this->assertArrayHasKey('fault', $shipped['threads']);
    }

    // ---- fixtures -------------------------------------------------------------------

    private function fileFault(User $sender, string $accountNumber): IntakeSubmission
    {
        $this->signInVerified($sender);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault',
            'identifier_value' => $accountNumber,
            'priority' => 'normal',
            'problem' => 'لا يوجد اتصال',
        ])->assertSuccessful();

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    /** @return list<RenderedTelegramMessage> */
    private function groupPosts(): array
    {
        return array_values(array_filter(
            $this->telegram->renderHistory(),
            fn ($message): bool => str_starts_with($message->chatId, '-'),
        ));
    }

    /** @return list<RenderedTelegramMessage> */
    private function mentions(string $chatId, string $reference): array
    {
        return array_values(array_filter(
            $this->telegram->renderHistoryFor($chatId),
            fn ($message): bool => str_contains($message->text, $reference),
        ));
    }

    private function giveGroup(Classification $classification, string $chatId, bool $active = true): IntakeGroup
    {
        $group = IntakeGroup::create(['name' => 'مجموعة '.$classification->id, 'telegram_chat_id' => $chatId, 'is_active' => $active]);
        $classification->forceFill(['intake_group_id' => $group->id])->save();

        return $group;
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان '.$name])->save();

        return $entity;
    }

    private function account(string $number, Entity $entity): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => DistributionPlace::query()->where('entity_id', $entity->id)->value('id'),
            'service_status' => 'فعال',
            'is_active' => true,
        ])->save();
    }

    private function sender(string $chat, Entity $entity): User
    {
        $user = $this->platformUser(User::ROLE_SENDER, $chat, ['entity_id' => $entity->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => $chat,
            'label' => 'مرسل '.$chat,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user;
    }

    /** @param array<string,int> $grant */
    private function platformUser(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@fallback.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }
}
