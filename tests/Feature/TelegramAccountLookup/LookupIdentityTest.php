<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Who the bot will answer, and who it will not.
 *
 * Every refusal produces the same reply. The reason lives in the audit trail,
 * because telling a sender *why* they were refused tells them what exists.
 */
final class LookupIdentityTest extends LookupTestCase
{
    use RefreshDatabase;

    public function test_an_unknown_chat_is_refused_and_no_user_is_created(): void
    {
        $before = User::query()->count();

        $this->bot()->handle($this->update('999999', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
        $this->assertSame($before, User::query()->count(), 'the bot must never create a platform user');
        $this->assertDatabaseHas('audit_events', [
            'module' => 'telegram-lookup', 'action' => 'lookup.denied', 'result' => 'denied',
        ]);
    }

    public function test_a_telegram_username_never_links_a_chat(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        // Same display name and username, different chat id: still a stranger.
        $update = $this->update('888888', '500');
        $update['message']['from'] = ['id' => 888888, 'username' => $user->email, 'first_name' => $user->name];

        $this->bot()->handle($update);

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
    }

    public function test_a_disabled_user_is_refused(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->bot()->handle($this->update('700100', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
        $this->assertAuditReason('user_disabled');
    }

    public function test_missing_lookup_permission_is_refused(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $this->revokeRolePermission($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE);

        $this->bot()->handle($this->update('700100', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
        $this->assertAuditReason('missing_lookup_permission');
    }

    public function test_missing_account_view_permission_is_refused(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        // Holding the bot permission is not permission to read accounts.
        $this->revokeRolePermission($user, PlatformPermissionService::ACCOUNTS_VIEW);

        $this->bot()->handle($this->update('700100', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
        $this->assertAuditReason('missing_account_view');
    }

    public function test_an_intake_sender_row_confers_nothing(): void
    {
        // A Telegram id known to the intake bot is not known to this one: the
        // two identity models are separate on purpose.
        IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل', 'is_active' => true,
        ]);
        $this->account('500', $this->zuhur);

        $this->bot()->handle($this->update('700100', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
    }

    public function test_revoking_the_permission_takes_effect_on_the_next_message(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        $this->bot()->handle($this->update('700100', '500'));
        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());

        $this->revokeRolePermission($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE);
        // The resolver reads live state, so there is no cached authorisation to
        // wait out.
        $this->bot()->handle($this->update('700100', '500'));

        $this->assertStringContainsString('غير مصرح', $this->telegram->lastText());
    }

    private function bot(): AccountLookupBotService
    {
        return $this->app->make(AccountLookupBotService::class);
    }

    private function assertAuditReason(string $reason): void
    {
        $event = AuditEvent::query()
            ->where('module', 'telegram-lookup')
            ->where('action', 'lookup.denied')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($reason, $event->metadata['reason'] ?? null);
    }

    /** Removes a role-granted permission by dropping the role mapping. */
    private function revokeRolePermission(User $user, string $permission): void
    {
        $id = DB::table('platform_permissions')
            ->where('key', $permission)->value('id');
        DB::table('platform_role_permissions')
            ->where('role', $user->role)->where('permission_id', $id)->delete();
    }
}
