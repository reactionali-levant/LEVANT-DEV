<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Jobs\SendIntakeAnnouncementJob;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncement;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementDelivery;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementRun;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeAnnouncementService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

/**
 * «الإعلانات العامة»: content with a saved audience, sent in runs (2026-10-16).
 *
 * An announcement was one send attempt: a delivery was unique per
 * (announcement, recipient), so it reached a person once, ever, and only active
 * Senders. Now the audience is chosen — Classifications, kinds of identity,
 * people by name — resolved afresh by every send, deduplicated by person, and
 * kept inside what the sender may address; every send or re-send is a run with
 * its own deliveries, and earlier runs are history.
 */
final class AdminIntakeAnnouncementsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const BASE = '/api/platform/admin/intake/announcements';

    /** @var list<array{0:string,1:string}> chat, text — what Telegram was asked to send */
    private array $sent = [];

    // ---- the content -----------------------------------------------------------------

    public function test_admin_can_create_an_announcement_with_the_default_audience(): void
    {
        $admin = $this->freshAdmin();

        $this->postJson(self::BASE, ['text' => 'رسالة عامة'])
            ->assertCreated()
            ->assertJsonPath('announcement.text', 'رسالة عامة')
            // What an announcement always meant: every active Sender in reach.
            ->assertJsonPath('announcement.audience', ['classification_ids' => null, 'recipient_types' => ['sender'], 'user_ids' => []])
            ->assertJsonPath('announcement.last_send', null);

        $this->assertDatabaseHas('intake_announcements', ['created_by_user_id' => $admin->id, 'text' => 'رسالة عامة']);
    }

    public function test_non_admin_cannot_create_preview_or_send(): void
    {
        $employee = $this->freshEmployee();
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $employee->id, 'text' => 'x']);

        $this->postJson(self::BASE, ['text' => 'no'])->assertForbidden();
        $this->postJson(self::BASE.'/audience-preview', ['audience' => ['recipient_types' => ['sender']]])->assertForbidden();
        $this->postJson(self::BASE."/{$announcement->id}/runs")->assertForbidden();
        $this->assertSame(0, IntakeAnnouncementRun::count());
    }

    public function test_fresh_2fa_required_for_send(): void
    {
        $admin = $this->freshAdmin();
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'x']);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertForbidden()
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_text_over_limit_is_rejected(): void
    {
        $this->freshAdmin();

        $this->postJson(self::BASE, ['text' => str_repeat('أ', 4001)])->assertUnprocessable();
    }

    // ---- a test to oneself -------------------------------------------------------------

    public function test_test_send_sends_only_to_the_admins_own_chat(): void
    {
        $admin = $this->freshAdmin();
        $admin->forceFill(['telegram_chat_id' => '900'])->save();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'اختبار']);
        $this->telegram();

        $this->postJson(self::BASE."/{$announcement->id}/test")
            ->assertOk()
            ->assertJsonPath('run.kind', 'test')
            ->assertJsonPath('run.status', 'sent')
            ->assertJsonPath('run.sent_count', 1);

        $this->assertSame([['900', 'اختبار']], $this->sent);
        $this->assertDatabaseHas('intake_announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'recipient_type' => IntakeAnnouncementDelivery::RECIPIENT_ADMIN_USER,
            'recipient_id' => $admin->id,
            'status' => IntakeAnnouncementDelivery::STATUS_SENT,
        ]);
    }

    // ---- a send ----------------------------------------------------------------------

    public function test_a_send_reaches_the_active_senders(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => '502', 'label' => 'B', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => '503', 'label' => 'Inactive', 'is_active' => false]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $this->telegram();

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertCreated()
            ->assertJsonPath('run.kind', 'send')
            ->assertJsonPath('run.sent_count', 2)
            ->assertJsonPath('run.status', 'sent');

        $this->assertEqualsCanonicalizing([['501', 'للجميع'], ['502', 'للجميع']], $this->sent);
        $this->assertDatabaseMissing('intake_announcement_deliveries', ['telegram_id' => '503']);
    }

    public function test_a_recipient_with_no_chat_its_person_holds_is_skipped_and_counted(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => 'pending:9', 'label' => 'Unlinked', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => 'not-a-chat', 'label' => 'Bad', 'is_active' => true]);
        // Linked, but its user now holds another chat: the old one is nobody's.
        $moved = User::factory()->create(['telegram_chat_id' => '599']);
        IntakeSender::create(['telegram_id' => '504', 'label' => 'Moved', 'is_active' => true])->forceFill(['user_id' => $moved->id])->save();
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $this->telegram();

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertCreated()
            ->assertJsonPath('run.sent_count', 0)
            ->assertJsonPath('run.skipped_count', 3)
            ->assertJsonPath('run.status', 'failed');

        $this->assertSame([], $this->sent);
        $this->assertSame(3, IntakeAnnouncementDelivery::query()->where('error_code', 'no_telegram_chat')->count());
    }

    public function test_telegram_failures_are_recorded_and_do_not_stop_other_recipients(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => '502', 'label' => 'B', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $this->telegram(fail: ['501' => TelegramSendResult::failure('403', 'Forbidden: bot was blocked by the user')]);

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertCreated()
            ->assertJsonPath('run.sent_count', 1)
            ->assertJsonPath('run.failed_count', 1)
            ->assertJsonPath('run.status', 'partial_failed');

        $this->assertDatabaseHas('intake_announcement_deliveries', ['telegram_id' => '501', 'status' => 'failed', 'error_code' => '403']);
        $this->assertDatabaseHas('intake_announcement_deliveries', ['telegram_id' => '502', 'status' => 'sent']);

        // The page's failure list is the run's failed and skipped only; the whole run is still there.
        $problems = $this->getJson(self::BASE."/{$announcement->id}/deliveries?problems_only=1")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.status', 'failed')->assertJsonPath('items.0.error_code', '403');
        $this->getJson(self::BASE."/{$announcement->id}/deliveries")->assertOk()->assertJsonPath('total', 2);
        // History names the recipient and the outcome; it does not hand out
        // their chat, or Telegram's own words.
        $this->assertSame(
            ['id', 'run_id', 'recipient_type', 'recipient_id', 'status', 'error_code', 'attempted_at'],
            array_keys($problems->json('items.0')),
        );
        $this->assertStringNotContainsString('501', (string) json_encode($problems->json('items')));
    }

    /** One recipient's exception is that recipient's failure; the run still finishes. */
    public function test_a_send_that_throws_fails_one_delivery_and_the_run_settles(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => '502', 'label' => 'B', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessageDetailed')->andReturnUsing(function ($chat): TelegramSendResult {
            if ((string) $chat === '501') {
                throw new \RuntimeException('network down');
            }

            return TelegramSendResult::success(7);
        });
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertCreated()
            ->assertJsonPath('run.status', 'partial_failed')
            ->assertJsonPath('run.sent_count', 1)
            ->assertJsonPath('run.failed_count', 1);
        $this->assertDatabaseHas('intake_announcement_deliveries', ['telegram_id' => '501', 'status' => 'failed', 'error_code' => 'application_exception']);
    }

    // ---- sending again -----------------------------------------------------------------

    /**
     * Was: a delivery was unique per (announcement, recipient), so a second
     * send re-used the first attempt's rows and reached nobody new. Each send
     * is a run now: the second reaches everybody again, and the first is kept
     * exactly as it was.
     */
    public function test_an_announcement_can_be_sent_again_and_its_history_kept(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $this->telegram(fail: ['501' => TelegramSendResult::failure('400', 'Bad Request: chat not found')]);

        $first = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run');

        // Fixed meanwhile; and a second Sender joined.
        $this->telegram();
        IntakeSender::create(['telegram_id' => '502', 'label' => 'B', 'is_active' => true]);
        $second = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run');

        $this->assertNotSame($first['id'], $second['id']);
        $this->assertSame([1, 0, 'failed'], [$first['failed_count'], $first['sent_count'], $first['status']]);
        $this->assertSame([2, 'sent'], [$second['sent_count'], $second['status']]);
        $this->assertEqualsCanonicalizing([['501', 'للجميع'], ['502', 'للجميع']], $this->sent);

        // The first run's outcome is untouched by the second.
        $this->assertDatabaseHas('intake_announcement_deliveries', ['run_id' => $first['id'], 'telegram_id' => '501', 'status' => 'failed']);
        $this->assertSame(1, IntakeAnnouncementDelivery::query()->where('run_id', $first['id'])->count());

        $runs = $this->getJson(self::BASE."/{$announcement->id}/runs")->assertOk();
        $this->assertSame([$second['id'], $first['id']], array_column($runs->json('runs'), 'id'));
        $this->assertSame($second['id'], $runs->json('announcement.last_send.id'));

        // Each run's deliveries are its own.
        $this->getJson(self::BASE."/{$announcement->id}/deliveries?run_id={$first['id']}")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.status', 'failed');
    }

    public function test_a_send_is_refused_while_the_previous_one_is_still_sending(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        IntakeAnnouncementRun::create([
            'announcement_id' => $announcement->id, 'kind' => 'send', 'text_snapshot' => 'للجميع',
            'status' => IntakeAnnouncementRun::STATUS_SENDING, 'started_at' => now(),
        ]);
        $this->telegram();

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertStatus(409)->assertJsonPath('code', 'run_in_progress');
        $this->assertSame([], $this->sent);
        $this->assertSame(1, IntakeAnnouncementRun::count());
    }

    /**
     * A run whose job never ran, or was killed, would block the announcement
     * for ever. Quiet for a quarter of an hour it is closed — what it owed is
     * failed, unsent — and the new run starts; its old job, if it ever runs,
     * sends nothing. A run still attempting deliveries is not quiet, however
     * long ago it started.
     */
    public function test_a_run_gone_quiet_is_closed_and_the_announcement_can_be_sent_again(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'للجميع']);
        $this->telegram();
        Queue::fake();
        $deadId = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run.id');

        // Started long ago but still working: a delivery was just attempted.
        $this->travel(20)->minutes();
        $dead = IntakeAnnouncementRun::query()->findOrFail($deadId);
        $dead->deliveries()->create([
            'announcement_id' => $announcement->id, 'recipient_type' => 'sender', 'recipient_id' => 999,
            'telegram_id' => '599', 'status' => 'sent', 'attempted_at' => now(),
        ]);
        $this->postJson(self::BASE."/{$announcement->id}/runs")->assertStatus(409)->assertJsonPath('code', 'run_in_progress');

        // Quiet for 16 minutes: closed, and the new run starts.
        $this->travel(16)->minutes();
        $newId = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run.id');

        $dead->refresh();
        $this->assertNotSame(IntakeAnnouncementRun::STATUS_SENDING, $dead->status);
        $this->assertDatabaseHas('intake_announcement_deliveries', ['run_id' => $deadId, 'telegram_id' => '501', 'status' => 'failed', 'error_code' => 'run_abandoned']);
        $this->assertSame(1, AuditEvent::where('action', 'intake.announcement.run_abandoned')->count());

        // The new run sends; the dead run's job, arriving late, sends nothing
        // and does not overwrite what the list shows.
        (new SendIntakeAnnouncementJob($announcement->id, $newId))->handle(app(IntakeAnnouncementService::class));
        (new SendIntakeAnnouncementJob($announcement->id, $deadId))->handle(app(IntakeAnnouncementService::class));
        $this->assertSame([['501', 'للجميع']], $this->sent);
        $this->assertSame('sent', $announcement->fresh()->status);
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('items.0.last_send.id', $newId);
    }

    public function test_a_run_keeps_the_text_it_sent_when_the_announcement_is_edited(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'النص الأول']);
        $this->telegram();

        $first = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run.id');
        $this->patchJson(self::BASE."/{$announcement->id}", ['text' => 'النص المعدّل'])->assertOk();
        $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated();

        $this->assertSame('النص الأول', IntakeAnnouncementRun::query()->findOrFail($first)->text_snapshot);
        $this->assertSame([['501', 'النص الأول'], ['501', 'النص المعدّل']], $this->sent);
    }

    /** A run still waiting in the queue when the text is edited sends what was confirmed, not the edit. */
    public function test_a_queued_run_sends_the_text_it_was_started_with(): void
    {
        $admin = $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'النص الأول']);
        $this->telegram();
        Queue::fake();

        $runId = $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated()->json('run.id');
        Queue::assertPushed(SendIntakeAnnouncementJob::class, fn (SendIntakeAnnouncementJob $job): bool => $job->runId === $runId);
        $this->patchJson(self::BASE."/{$announcement->id}", ['text' => 'النص المعدّل'])->assertOk();

        (new SendIntakeAnnouncementJob($announcement->id, $runId))->handle(app(IntakeAnnouncementService::class));

        $this->assertSame([['501', 'النص الأول']], $this->sent);
        $this->assertSame('sent', IntakeAnnouncementRun::query()->findOrFail($runId)->status);
    }

    /**
     * A job queued before runs existed carries the announcement alone; it
     * sends that announcement's latest send run — the one the migration made
     * of its deliveries — never a test.
     */
    public function test_a_job_queued_before_runs_sends_the_latest_send_run(): void
    {
        $admin = $this->freshAdmin();
        $admin->forceFill(['telegram_chat_id' => '900'])->save();
        IntakeSender::create(['telegram_id' => '501', 'label' => 'A', 'is_active' => true]);
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'قديم']);
        $this->telegram();
        $this->postJson(self::BASE."/{$announcement->id}/test")->assertOk();
        Queue::fake();
        $this->postJson(self::BASE."/{$announcement->id}/runs")->assertCreated();
        $this->sent = [];

        (new SendIntakeAnnouncementJob($announcement->id))->handle(app(IntakeAnnouncementService::class));

        $this->assertSame([['501', 'قديم']], $this->sent);
    }

    // ---- the audience --------------------------------------------------------------------

    /**
     * The kinds chosen inside the Classifications chosen, plus people by name;
     * one message per person, counted once under the first part that reached
     * them; nothing of the Classification left out.
     */
    public function test_the_audience_is_the_union_of_its_parts_once_per_person(): void
    {
        $admin = $this->freshAdmin();
        [$north, $south] = [Classification::create(['name' => 'الشمال']), Classification::create(['name' => 'الجنوب'])];
        $senderUser = User::factory()->create(['telegram_chat_id' => '601']);
        IntakeSender::create(['telegram_id' => '601', 'label' => 'مرسل الشمال', 'is_active' => true, 'classification_id' => $north->id])
            ->forceFill(['user_id' => $senderUser->id])->save();
        IntakeSender::create(['telegram_id' => '602', 'label' => 'مرسل الجنوب', 'is_active' => true, 'classification_id' => $south->id]);
        $supervisorUser = User::factory()->create(['telegram_chat_id' => '603']);
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill(['classification_id' => $north->id, 'name' => 'مشرف', 'telegram_id' => '603', 'user_id' => $supervisorUser->id, 'is_active' => true])->save();
        $operatorUser = User::factory()->create(['telegram_chat_id' => '604']);
        IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => '604', 'is_active' => true])
            ->assignedClassifications()->sync([$north->id]);
        $named = User::factory()->create(['telegram_chat_id' => '605']);

        $audience = [
            'classification_ids' => [$north->id],
            'recipient_types' => ['sender', 'supervisor', 'operator'],
            // The North Sender is named too, and must not get two messages.
            'user_ids' => [$senderUser->id, $named->id],
        ];

        $this->postJson(self::BASE.'/audience-preview', ['audience' => $audience])
            ->assertOk()
            ->assertExactJson(['preview' => [
                'total' => 4,
                'by_type' => ['operator' => 1, 'sender' => 1, 'supervisor' => 1, 'user' => 1],
                'skipped' => 0,
            ]]);

        $created = $this->postJson(self::BASE, ['text' => 'للشمال', 'audience' => $audience])->assertCreated();
        $id = $created->json('announcement.id');
        // The builder is shown who was named — by name only, never a chat or an email.
        $this->assertEqualsCanonicalizing([$senderUser->id, $named->id], array_column($created->json('announcement.named_users'), 'id'));
        $this->assertSame(['id', 'name'], array_keys($created->json('announcement.named_users.0')));
        $this->telegram();
        $this->postJson(self::BASE."/{$id}/runs")->assertCreated()->assertJsonPath('run.sent_count', 4);

        $this->assertEqualsCanonicalizing(['601', '603', '604', '605'], array_column($this->sent, 0));
        $this->assertNotContains('602', array_column($this->sent, 0), "another Classification's Sender was reached");
    }

    public function test_only_the_kinds_chosen_are_reached(): void
    {
        $admin = $this->freshAdmin();
        $north = Classification::create(['name' => 'الشمال']);
        IntakeSender::create(['telegram_id' => '601', 'label' => 'مرسل', 'is_active' => true, 'classification_id' => $north->id]);
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill(['classification_id' => $north->id, 'name' => 'مشرف', 'telegram_id' => '603', 'is_active' => true])->save();

        $this->postJson(self::BASE.'/audience-preview', ['audience' => ['recipient_types' => ['supervisor']]])
            ->assertOk()->assertJsonPath('preview.total', 1)->assertJsonPath('preview.by_type', ['supervisor' => 1]);
    }

    public function test_an_empty_or_unreadable_audience_is_refused_by_name(): void
    {
        $this->freshAdmin();

        foreach ([
            ['recipient_types' => []],
            ['recipient_types' => ['everybody']],
            // Refused whole, not read as Senders alone.
            ['recipient_types' => ['sender', 'everybody']],
            ['recipient_types' => ['sender'], 'classification_ids' => []],
            ['recipient_types' => ['sender'], 'user_ids' => ['x']],
        ] as $audience) {
            $this->postJson(self::BASE.'/audience-preview', ['audience' => $audience])
                ->assertStatus(422)->assertJsonPath('code', 'invalid_audience');
        }
    }

    public function test_an_audience_with_nobody_in_it_sends_nothing(): void
    {
        $admin = $this->freshAdmin();
        $announcement = IntakeAnnouncement::create(['created_by_user_id' => $admin->id, 'text' => 'لا أحد']);
        $this->telegram();

        $this->postJson(self::BASE."/{$announcement->id}/runs")
            ->assertStatus(422)->assertJsonPath('code', 'audience_empty');
        $this->assertSame(0, IntakeAnnouncementRun::count());
    }

    /**
     * An announcement is not a way to reach people the sender could not
     * otherwise address: a Classification outside their scope, or a person
     * holding no identity inside it, is refused — never narrowed — and a
     * whole-estate audience is their own Classifications only.
     */
    public function test_a_limited_sender_cannot_address_beyond_their_scope(): void
    {
        $admin = $this->freshAdmin();
        [$mine, $theirs] = [Classification::create(['name' => 'لي']), Classification::create(['name' => 'لغيري'])];
        $admin->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $admin->id, 'classification_id' => $mine->id, 'granted_at' => now()])->save();
        IntakeSender::create(['telegram_id' => '701', 'label' => 'لي', 'is_active' => true, 'classification_id' => $mine->id]);
        IntakeSender::create(['telegram_id' => '702', 'label' => 'لغيري', 'is_active' => true, 'classification_id' => $theirs->id]);
        $outsider = User::factory()->create(['name' => 'سامر الغريب', 'telegram_chat_id' => '703']);
        $insider = User::factory()->create(['name' => 'سامر القريب', 'telegram_chat_id' => '704']);
        IntakeOperator::create(['user_id' => $insider->id, 'telegram_id' => '704', 'is_active' => true])->assignedClassifications()->sync([$mine->id]);

        $this->postJson(self::BASE.'/audience-preview', ['audience' => ['classification_ids' => [$theirs->id], 'recipient_types' => ['sender']]])
            ->assertForbidden()->assertJsonPath('code', 'audience_outside_scope');
        $this->postJson(self::BASE.'/audience-preview', ['audience' => ['recipient_types' => ['sender'], 'user_ids' => [$outsider->id]]])
            ->assertForbidden()->assertJsonPath('code', 'audience_outside_scope');
        $this->postJson(self::BASE, ['text' => 'x', 'audience' => ['classification_ids' => [$theirs->id], 'recipient_types' => ['sender']]])
            ->assertForbidden();
        $this->assertSame(0, IntakeAnnouncement::count());
        // Editing is held to the same reach as creating.
        $mineOnly = $this->postJson(self::BASE, ['text' => 'x', 'audience' => ['recipient_types' => ['sender']]])->assertCreated()->json('announcement.id');
        $this->patchJson(self::BASE."/{$mineOnly}", ['audience' => ['classification_ids' => [$theirs->id], 'recipient_types' => ['sender']]])
            ->assertForbidden()->assertJsonPath('code', 'audience_outside_scope');
        $this->assertSame(['classification_ids' => null, 'recipient_types' => ['sender'], 'user_ids' => []], IntakeAnnouncement::find($mineOnly)->audience);

        // The control: everything within reach is theirs only, and a person
        // serving their Classification may be named.
        $this->postJson(self::BASE.'/audience-preview', ['audience' => ['recipient_types' => ['sender'], 'user_ids' => [$insider->id]]])
            ->assertOk()->assertJsonPath('preview.total', 2)->assertJsonPath('preview.by_type', ['sender' => 1, 'user' => 1]);
        $this->getJson(self::BASE)->assertOk()
            ->assertJsonPath('audience_options.classifications', [['id' => $mine->id, 'name' => 'لي', 'is_active' => true]]);
        // The selector offers only the people they may name.
        $this->getJson(self::BASE.'/eligible-users?search='.urlencode('سامر'))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('users.0.id', $insider->id);
    }

    /**
     * Who is in an audience is decided on the rows as they stand: an inactive
     * identity, a disabled or deleted account, and an Operator serving only
     * another Classification are not in it at all — not even as skipped.
     */
    public function test_inactive_disabled_and_elsewhere_identities_are_not_in_the_audience(): void
    {
        $this->freshAdmin();
        [$north, $south] = [Classification::create(['name' => 'الشمال']), Classification::create(['name' => 'الجنوب'])];
        IntakeSender::create(['telegram_id' => '901', 'label' => 'حاضر', 'is_active' => true, 'classification_id' => $north->id]);
        IntakeSender::create(['telegram_id' => '902', 'label' => 'متوقف', 'is_active' => false, 'classification_id' => $north->id]);
        $disabled = User::factory()->create(['telegram_chat_id' => '903', 'disabled_at' => now()]);
        IntakeSender::create(['telegram_id' => '903', 'label' => 'معطّل', 'is_active' => true, 'classification_id' => $north->id])
            ->forceFill(['user_id' => $disabled->id])->save();
        $supervisor = new IntakePartySupervisor;
        $supervisor->forceFill(['classification_id' => $north->id, 'name' => 'مشرف متوقف', 'telegram_id' => '904', 'is_active' => false])->save();
        $southOperator = User::factory()->create(['telegram_chat_id' => '905']);
        IntakeOperator::create(['user_id' => $southOperator->id, 'telegram_id' => '905', 'is_active' => true])->assignedClassifications()->sync([$south->id]);
        $disabledOperator = User::factory()->create(['telegram_chat_id' => '906', 'disabled_at' => now()]);
        IntakeOperator::create(['user_id' => $disabledOperator->id, 'telegram_id' => '906', 'is_active' => true])->assignedClassifications()->sync([$north->id]);
        $gone = User::factory()->create(['telegram_chat_id' => '907']);
        $gone->forceFill(['deleted_at' => now()])->save();
        $off = User::factory()->create(['telegram_chat_id' => '908', 'disabled_at' => now()]);

        $this->postJson(self::BASE.'/audience-preview', ['audience' => [
            'classification_ids' => [$north->id],
            'recipient_types' => ['sender', 'supervisor', 'operator'],
            'user_ids' => [$gone->id, $off->id],
        ]])->assertOk()->assertExactJson(['preview' => ['total' => 1, 'by_type' => ['sender' => 1], 'skipped' => 0]]);
    }

    public function test_the_named_people_selector_answers_live_linked_accounts_only(): void
    {
        $this->freshAdmin();
        User::factory()->create(['name' => 'سامر أحمد', 'telegram_chat_id' => '801']);
        User::factory()->create(['name' => 'سامر بلا تيليجرام', 'telegram_chat_id' => null]);
        User::factory()->create(['name' => 'سامر المعطّل', 'telegram_chat_id' => '802', 'disabled_at' => now()]);

        // Encoded, as a client sends it (CLAUDE.md § 9: macOS mangles raw Arabic in a URL).
        $this->getJson(self::BASE.'/eligible-users?search='.urlencode('سامر'))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('users.0.name', 'سامر أحمد');
    }

    /** @param array<string,TelegramSendResult> $fail */
    private function telegram(array $fail = []): void
    {
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessageDetailed')->andReturnUsing(function ($chat, $text) use ($fail): TelegramSendResult {
            if (isset($fail[(string) $chat])) {
                return $fail[(string) $chat];
            }
            $this->sent[] = [(string) $chat, (string) $text];

            return TelegramSendResult::success(100 + count($this->sent));
        });
        $this->app->instance(IntakeTelegramClient::class, $tg);
    }
}
