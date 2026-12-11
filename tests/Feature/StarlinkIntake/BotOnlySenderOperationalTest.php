<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A sender who exists only for the bot is a finished account, not a stalled one.
 *
 * The roster import provisions senders with no web password, no two-factor
 * enrolment and no invitation, because `SenderIdentityResolver` reads none of
 * those. The senders page disagreed: it derived its status from
 * `password_set_at` alone, so thirty fully operational senders were labelled
 * «دعوة مُرسَلة» — an invitation that had never been sent and was never coming.
 *
 * Two claims are proved separately here, and they are separate on purpose:
 *
 *  1. the bot genuinely authorises these accounts — asserted through the real
 *     resolver and a real wizard run, not through the import's own return
 *     value, and
 *  2. the page says so.
 *
 * A test for (2) alone would have made the badge green while proving nothing
 * about whether the person behind it can file anything.
 */
final class BotOnlySenderOperationalTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '880100';

    private Classification $classification;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        $this->classification = Classification::create(['name' => 'تصنيف البوت']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'جهة البوت',
        ])->save();

        foreach (['مدرسة الأولى', 'مدرسة الثانية'] as $name) {
            (new DistributionPlace)->forceFill([
                'entity_id' => $this->entity->id, 'name' => $name,
            ])->save();
        }
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // ---- 1. the bot authorises them ---------------------------------------------------

    public function test_a_bot_only_sender_is_authorised_by_the_real_resolver(): void
    {
        $user = $this->botOnlySender();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);

        $this->assertNull($resolved['reason']);
        $this->assertNotNull($resolved['identity']);
        $this->assertSame($user->id, $resolved['identity']->user->id);
        $this->assertSame($this->entity->id, $resolved['identity']->entity?->id);

        // The claim under test is that none of the web ceremonies happened —
        // asserted against the row rather than assumed from how it was built.
        $this->assertNull($user->fresh()->password_set_at);
        $this->assertFalse($user->fresh()->hasTwoFactorEnrolled());
        $this->assertSame(0, UserInvite::query()->where('email', $user->email)->count());
    }

    public function test_a_bot_only_sender_can_actually_file_a_request(): void
    {
        $user = $this->botOnlySender();
        $this->fakeIntakeTelegram();

        $code = (string) DistributionPlace::query()
            ->where('entity_id', $this->entity->id)->orderBy('id')->value('public_code');

        $service = app(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($code));
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));

        // A submission is the whole claim: identity resolved, role accepted,
        // allow-list row accepted, grants resolved and the destination
        // authorised - every one of them without a password or a TOTP secret.
        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission, 'a bot-only sender could not file a request');
        $this->assertSame($user->id, (int) $submission->created_by_user_id);
        $this->assertSame($this->entity->id, (int) $submission->entity_id);
    }

    private function draftAtNotice(): array
    {
        config()->set('starlink_intake.rate_limit.per_minute', 100);
        $user = $this->botOnlySender();
        $fake = $this->fakeIntakeTelegram();
        $code = (string) DistributionPlace::query()->where('entity_id', $this->entity->id)->orderBy('id')->value('public_code');
        $bot = app(IntakeBotService::class);
        foreach (['/جديد', 'M1HT12345678', $code, 'Ahmad Ali', 'ميني'] as $text) {
            $bot->handle($this->update($text));
        }
        $bot->handle($this->tap('rq:priority:normal'));

        return [$user, $fake, $bot];
    }

    public function test_notice_acceptance_is_per_request_and_cancel_writes_nothing(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $bot->handle($this->tap('nt:skip'));
        $this->assertStringContainsString(NewActivationNotice::TEXT, $fake->lastRenderedText(self::CHAT));
        $buttons = array_merge(...$fake->lastRenderedKeyboard(self::CHAT));
        $this->assertContains('أوافق وأتحمل مسؤولية الطلب', array_column($buttons, 'text'));
        $this->assertContains('إلغاء', array_column($buttons, 'text'));
        foreach ($buttons as $button) {
            $this->assertLessThanOrEqual(64, strlen($button['callback_data']));
        }
        $this->assertSame(0, IntakeSubmission::query()->count());
        $old = $this->tap('rv:send');
        $bot->handle($this->tap('rv:cancel'));
        $bot->handle($old);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_old_notice_version_redraws_without_losing_draft_then_accepts_once(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $bot->handle($this->tap('nt:skip'));
        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $data = $conversation->collected;
        unset($data['activation_notice_version']);
        $conversation->forceFill(['collected' => $data])->save();
        $bot->handle($this->tap('rv:send'));
        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertSame('M1HT12345678', $conversation->fresh()->collected['attributes']['identifier_value']);
        $tap = $this->tap('rv:send');
        $bot->handle($tap);
        $bot->handle($tap);
        $submission = IntakeSubmission::query()->sole();
        $this->assertSame($user->id, $submission->payload['activation_notice_consent']['user_id']);
        $this->assertSame('telegram', $submission->payload['activation_notice_consent']['source']);
        foreach ($fake->renderHistoryFor(self::CHAT) as $message) {
            if (str_contains($message->text, NewActivationNotice::TEXT)) {
                $this->assertFalse($message->mirrorToRelay);
            }
        }
    }

    public function test_failed_notice_render_does_not_mark_consent_and_retry_keeps_draft(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $fake->failEditsUnexpectedly();
        $bot->handle($this->tap('nt:skip'));
        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertArrayNotHasKey('activation_notice_version', $conversation->collected);
        $this->assertSame('M1HT12345678', $conversation->collected['attributes']['identifier_value']);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_old_duplicate_screen_requires_notice_but_keeps_override_choice(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $bot->handle($this->tap('nt:skip'));
        $attributes = IntakeConversation::query()->where('telegram_id', self::CHAT)->sole()->collected['attributes'];
        $bot->handle($this->tap('rv:send'));
        $existing = IntakeSubmission::query()->sole();
        app(ConversationService::class)->startWith(self::CHAT, 'new_activation', 'duplicate', [
            'attributes' => $attributes, 'duplicate_id' => $existing->id, 'duplicate_owned' => true,
        ]);
        $bot->handle($this->tap('dup:create'));
        $this->assertSame(1, IntakeSubmission::query()->count());
        $this->assertStringContainsString(NewActivationNotice::TEXT, $fake->lastRenderedText(self::CHAT));
        $bot->handle($this->tap('rv:send'));
        $this->assertSame(2, IntakeSubmission::query()->count());
        foreach ($fake->renderHistory() as $message) {
            if ($message->chatId !== self::CHAT) {
                $this->assertStringNotContainsString(NewActivationNotice::TEXT, $message->text);
                $this->assertStringNotContainsString('activation_notice_consent', $message->text);
            }
        }
    }

    public function test_edit_after_legacy_duplicate_notice_does_not_reuse_duplicate_override(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $bot->handle($this->tap('nt:skip'));
        $attributes = IntakeConversation::query()->where('telegram_id', self::CHAT)->sole()->collected['attributes'];
        $bot->handle($this->tap('rv:send'));
        $existing = IntakeSubmission::query()->sole();
        app(ConversationService::class)->startWith(self::CHAT, 'new_activation', 'duplicate', [
            'attributes' => $attributes, 'duplicate_id' => $existing->id, 'duplicate_owned' => true,
        ]);
        $bot->handle($this->tap('dup:create'));
        $bot->handle($this->tap('rv:edit_menu'));
        $bot->handle($this->tap('rv:edit:holder_name'));
        $bot->handle($this->update('Changed Holder'));
        $bot->handle($this->tap('rv:send'));
        $this->assertSame(1, IntakeSubmission::query()->count());
        $this->assertSame('duplicate', IntakeConversation::query()->where('telegram_id', self::CHAT)->sole()->step);
    }

    public function test_reminder_after_failed_render_redraws_complete_notice_without_filing(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $fake->failEditsUnexpectedly();
        $bot->handle($this->tap('nt:skip'));
        $fake->stopFailing();
        $bot->handle($this->update('متابعة'));
        $this->assertStringContainsString(NewActivationNotice::TEXT, $fake->lastRenderedText(self::CHAT));
        $this->assertSame(0, IntakeSubmission::query()->count());
        $bot->handle($this->tap('rv:send'));
        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_delayed_notice_render_cannot_mark_a_changed_draft(): void
    {
        [$user, $fake, $bot] = $this->draftAtNotice();
        $fake->failEditsAsUneditable();
        $fake->failSendsWhen(function ($chat, $text): bool {
            if (str_contains($text, NewActivationNotice::TEXT)) {
                $row = IntakeConversation::query()->where('telegram_id', self::CHAT)->sole();
                $data = $row->collected;
                $data['attributes']['holder_name'] = 'new draft';
                $row->forceFill(['collected' => $data, 'state_version' => $row->state_version + 1])->save();
            }

            return false;
        });
        $bot->handle($this->tap('nt:skip'));
        $row = IntakeConversation::query()->where('telegram_id', self::CHAT)->sole();
        $this->assertArrayNotHasKey('activation_notice_version', $row->collected);
        $this->assertSame('new draft', $row->collected['attributes']['holder_name']);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // ---- 2. the page says so ----------------------------------------------------------

    public function test_a_bot_only_sender_is_not_reported_as_invited(): void
    {
        $this->botOnlySender();
        $this->freshAdmin();

        $response = $this->getJson('/api/platform/intake/senders')->assertOk();

        $this->assertNotSame('invited', $response->json('senders.0.status'));
        $this->assertSame('bot_only', $response->json('senders.0.status'));
        $this->assertFalse($response->json('senders.0.user.has_pending_invite'));
        $this->assertFalse($response->json('senders.0.user.has_password'));
    }

    public function test_the_single_record_endpoint_agrees_with_the_list(): void
    {
        $this->botOnlySender();
        $sender = IntakeSender::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->freshAdmin();

        // The list preloads invitations in one query and the single-record path
        // looks them up on its own. Two code paths, and they have to answer the
        // same thing or a row would change status just by being opened.
        $this->getJson('/api/platform/intake/senders/'.$sender->id)->assertOk()
            ->assertJsonPath('sender.status', 'bot_only')
            ->assertJsonPath('sender.user.has_pending_invite', false);
    }

    public function test_a_bot_only_sender_appears_in_no_pending_invitation_list(): void
    {
        $this->botOnlySender();
        $this->freshAdmin();

        $response = $this->getJson('/api/platform/intake/senders')->assertOk();

        // The resend control is drawn from this list. An empty list is the only
        // thing that keeps it off a row nobody was ever invited to.
        $this->assertSame([], $response->json('pending_invitations'));
    }

    public function test_a_real_pending_invitation_still_reads_as_invited(): void
    {
        $user = $this->botOnlySender();
        UserInvite::create([
            'email' => $user->email,
            'name' => $user->name,
            'role' => User::ROLE_SENDER,
            'token_hash' => UserInvite::hashToken('plain-token'),
            'invited_by_user_id' => $user->id,
            'expires_at' => now()->addDay(),
        ]);
        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'invited')
            ->assertJsonPath('senders.0.user.has_pending_invite', true);
    }

    public function test_an_accepted_invitation_no_longer_reads_as_invited(): void
    {
        $user = $this->botOnlySender();
        UserInvite::create([
            'email' => $user->email,
            'name' => $user->name,
            'role' => User::ROLE_SENDER,
            'token_hash' => UserInvite::hashToken('plain-token'),
            'invited_by_user_id' => $user->id,
            'expires_at' => now()->addDay(),
            'accepted_at' => now(),
            'accepted_user_id' => $user->id,
        ]);
        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'bot_only')
            ->assertJsonPath('senders.0.user.has_pending_invite', false);
    }

    public function test_an_established_web_sender_still_reads_as_active(): void
    {
        $user = $this->botOnlySender();
        $user->forceFill([
            'password' => Hash::make('a-real-password'),
            'password_set_at' => now(),
        ])->save();
        app(TwoFactorService::class)->beginSetup($user->fresh());
        UserTwoFactor::query()->where('user_id', $user->id)->update(['confirmed_at' => now()]);
        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'active');
    }

    public function test_a_web_sender_without_two_factor_still_reads_as_awaiting_it(): void
    {
        $user = $this->botOnlySender();
        $user->forceFill([
            'password' => Hash::make('a-real-password'),
            'password_set_at' => now(),
        ])->save();
        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'awaiting_two_factor');
    }

    // ---- 3. the refusals still refuse -------------------------------------------------

    public function test_a_disabled_bot_only_sender_is_denied_by_the_bot_and_shown_disabled(): void
    {
        $user = $this->botOnlySender();
        $user->forceFill(['disabled_at' => now()])->save();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);
        $this->assertNull($resolved['identity']);
        $this->assertSame(SenderIdentityResolver::DENY_DISABLED, $resolved['reason']);

        $this->freshAdmin();
        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'disabled');
    }

    public function test_a_bot_only_sender_with_no_scope_grant_is_denied(): void
    {
        $user = $this->botOnlySender();
        UserScopeGrant::query()->where('user_id', $user->id)->delete();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);
        $this->assertNull($resolved['identity']);
        $this->assertSame(SenderIdentityResolver::DENY_ASSIGNMENT_UNUSABLE, $resolved['reason']);

        // And the page must not call somebody the bot refuses "active".
        $this->freshAdmin();
        $this->assertNotSame(
            'bot_only',
            $this->getJson('/api/platform/intake/senders')->json('senders.0.status'),
        );
    }

    public function test_an_inactive_allow_list_row_is_denied(): void
    {
        $this->botOnlySender();
        IntakeSender::query()->where('telegram_id', self::CHAT)->update(['is_active' => false]);

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat(self::CHAT);
        $this->assertNull($resolved['identity']);
        $this->assertSame(SenderIdentityResolver::DENY_INACTIVE_COMPATIBILITY_ROW, $resolved['reason']);
    }

    public function test_a_sender_with_no_credential_and_no_chat_is_not_called_operational(): void
    {
        $user = $this->botOnlySender();
        $user->forceFill(['telegram_chat_id' => null])->save();
        $this->freshAdmin();

        // No password, no invitation and no chat: nothing works, and neither
        // «نشط» nor «دعوة مُرسَلة» would be true.
        $this->getJson('/api/platform/intake/senders')->assertOk()
            ->assertJsonPath('senders.0.status', 'no_access');
    }

    // ---- fixtures ---------------------------------------------------------------------

    /** Exactly what the roster import produces, built by hand so the test does not trust it. */
    private function botOnlySender(): User
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'email' => 'tg-'.self::CHAT.'@bot-senders.invalid',
            'telegram_chat_id' => self::CHAT,
        ]);
        $user->forceFill(['password_set_at' => null])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $this->entity->id, 'granted_at' => now(),
        ])->save();

        (new IntakeSender)->forceFill([
            'telegram_id' => self::CHAT,
            'label' => 'مرسل البوت',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user->fresh();
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }

    /** @return array<string,mixed> */
    private function update(string $text): array
    {
        return ['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
            'text' => $text,
        ]];
    }
}
