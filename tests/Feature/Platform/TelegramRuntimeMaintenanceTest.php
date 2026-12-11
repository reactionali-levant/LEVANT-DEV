<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Audit\AuditEvent;
use App\Platform\Telegram\BotMaintenanceGuard;
use App\Platform\Telegram\BotMaintenanceRefused;
use App\Platform\Telegram\BotRuntimeMaintenance;
use App\Platform\Telegram\TelegramBotRuntimeSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The Intake bot's runtime maintenance switch (2026-10-22): an administrator
 * pauses and restarts the bot from «إعدادات البوت», taking effect on the next
 * message with no `.env`, config or deploy — and never lifting a maintenance
 * the server's variables impose. `TelegramMaintenanceModeTest` keeps proving
 * the server switches, the notice and the bypass; this file proves the
 * runtime switch reaches the same guard.
 */
final class TelegramRuntimeMaintenanceTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SECRET = 'runtime-maintenance-secret';

    private const URL = '/api/platform/admin/telegram/bots/starlink-intake/maintenance';

    private const CUSTOMER = '6100001';

    private const ADMIN_CHAT = '6100002';

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.webhook_secret', self::SECRET);
        config()->set('platform.telegram.maintenance.enabled', null);
        config()->set('starlink_intake.maintenance.enabled', null);
        config()->set('telegram_account_lookup.maintenance.enabled', null);
        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the switch reaches the bot at once -----------------------------------------

    public function test_pausing_from_the_page_blocks_the_next_message_with_the_approved_notice(): void
    {
        $admin = $this->admin();
        $this->signInVerified($admin);

        $this->putJson(self::URL, ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('maintenance.enabled', true)
            ->assertJsonPath('maintenance.runtime_enabled', true)
            ->assertJsonPath('maintenance.server_enforced', false)
            ->assertJsonPath('changed', true);

        // No config was touched: the guard reads the row on this update.
        $this->assertNull(config('starlink_intake.maintenance.enabled'));
        $this->postIntake($this->message(self::CUSTOMER, '/help'))->assertOk();
        $this->assertSame([app(BotMaintenanceGuard::class)->notice()], $this->telegram->renderedTexts(self::CUSTOMER));

        // Restarted: the next message is served normally again.
        $this->putJson(self::URL, ['enabled' => false])->assertOk()->assertJsonPath('maintenance.enabled', false);
        $this->telegram->reset();
        $this->postIntake($this->message(self::CUSTOMER, '/help'))->assertOk();
        $this->assertNotContains(app(BotMaintenanceGuard::class)->notice(), $this->telegram->renderedTexts(self::CUSTOMER));
    }

    public function test_a_linked_active_admin_still_passes_a_runtime_pause(): void
    {
        $linked = $this->admin(self::ADMIN_CHAT);
        app(BotRuntimeMaintenance::class)->set($linked, BotMaintenanceGuard::BOT_INTAKE, true);
        $guard = app(BotMaintenanceGuard::class);

        $this->assertFalse($guard->shouldBlock(self::ADMIN_CHAT, BotMaintenanceGuard::BOT_INTAKE));
        $this->assertTrue($guard->shouldBlock(self::CUSTOMER, BotMaintenanceGuard::BOT_INTAKE));

        // The bypass is the same rule as for the server switch: disabled, no bypass.
        $linked->forceFill(['disabled_at' => now()])->save();
        $this->assertTrue($guard->shouldBlock(self::ADMIN_CHAT, BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_the_runtime_pause_is_the_intake_bots_alone(): void
    {
        app(BotRuntimeMaintenance::class)->set($this->admin(), BotMaintenanceGuard::BOT_INTAKE, true);
        $guard = app(BotMaintenanceGuard::class);

        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP));
    }

    // ---- the server stays the emergency authority -----------------------------------

    public function test_the_page_never_lifts_a_maintenance_the_server_imposes(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'true');
        $this->signInVerified($this->admin());

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('maintenance.enabled', true)
            ->assertJsonPath('maintenance.runtime_enabled', false)
            ->assertJsonPath('maintenance.server_enforced', true);

        // Paused here as well, then restarted here: the server still holds it.
        $this->putJson(self::URL, ['enabled' => true])->assertOk();
        $this->putJson(self::URL, ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('maintenance.enabled', true)
            ->assertJsonPath('maintenance.runtime_enabled', false)
            ->assertJsonPath('maintenance.server_enforced', true);
        $this->assertTrue(app(BotMaintenanceGuard::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));

        // The global switch is the server too.
        config()->set('starlink_intake.maintenance.enabled', null);
        config()->set('platform.telegram.maintenance.enabled', 'true');
        $this->getJson(self::URL)->assertJsonPath('maintenance.server_enforced', true)->assertJsonPath('maintenance.enabled', true);
    }

    /**
     * The runtime switch only adds: a per-bot variable explicitly OFF does not
     * stop an administrator pausing the bot.
     */
    public function test_a_server_variable_set_off_does_not_cancel_a_runtime_pause(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'false');
        $guard = app(BotMaintenanceGuard::class);
        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));

        app(BotRuntimeMaintenance::class)->set($this->admin(), BotMaintenanceGuard::BOT_INTAKE, true);

        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->isServerEnforced(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertSame('runtime', $guard->sourceFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    // ---- who may flip it, and the record ---------------------------------------------

    public function test_every_change_is_audited_with_actor_bot_and_state_and_a_repeat_writes_nothing(): void
    {
        $admin = $this->admin();
        $this->signInVerified($admin);

        $this->putJson(self::URL, ['enabled' => true])->assertJsonPath('changed', true);
        $this->putJson(self::URL, ['enabled' => true])->assertOk()->assertJsonPath('changed', false);
        $this->putJson(self::URL, ['enabled' => false])->assertJsonPath('changed', true);

        $events = AuditEvent::query()->where('action', 'telegram.maintenance.runtime_changed')->orderBy('id')->get();
        $this->assertCount(2, $events, 'a press that changed nothing was audited, or a change was not');
        $this->assertSame([(int) $admin->id, (int) $admin->id], $events->pluck('actor_user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([true, false], $events->map(fn (AuditEvent $e): bool => $e->metadata['requested_maintenance'])->all());
        $this->assertSame([true, false], $events->map(fn (AuditEvent $e): bool => $e->metadata['runtime_maintenance'])->all());
        $this->assertSame([false, true], $events->map(fn (AuditEvent $e): bool => $e->metadata['previous_runtime_maintenance'])->all());
        $this->assertSame([false, false], $events->map(fn (AuditEvent $e): bool => $e->metadata['server_enforced'])->all());
        $this->assertSame([true, false], $events->map(fn (AuditEvent $e): bool => $e->metadata['effective_maintenance'])->all());
        $this->assertSame(['starlink-intake', 'starlink-intake'], $events->map(fn (AuditEvent $e): string => $e->metadata['bot'])->all());
        $this->assertSame((int) $admin->id, (int) TelegramBotRuntimeSetting::query()->sole()->maintenance_changed_by_user_id);
    }

    /** Under a server-forced maintenance the record says the bot stays stopped, whatever the switch says. */
    public function test_the_audit_records_the_effective_state_the_server_keeps(): void
    {
        config()->set('platform.telegram.maintenance.enabled', 'true');
        $admin = $this->admin();

        app(BotRuntimeMaintenance::class)->set($admin, BotMaintenanceGuard::BOT_INTAKE, true);
        app(BotRuntimeMaintenance::class)->set($admin, BotMaintenanceGuard::BOT_INTAKE, false);

        $last = AuditEvent::query()->where('action', 'telegram.maintenance.runtime_changed')->latest('id')->firstOrFail();
        $this->assertSame((int) $admin->id, (int) $last->actor_user_id);
        $this->assertFalse($last->metadata['requested_maintenance']);
        $this->assertFalse($last->metadata['runtime_maintenance']);
        $this->assertTrue($last->metadata['server_enforced']);
        $this->assertTrue($last->metadata['effective_maintenance'], 'the record claims the bot restarted while the server keeps it stopped');
    }

    public function test_a_disabled_administrator_reads_nothing(): void
    {
        $admin = $this->admin();
        $this->signInVerified($admin);
        $this->getJson(self::URL)->assertOk();

        $admin->forceFill(['disabled_at' => now()])->save();
        // The next request loads the account as it is now, as a real session does.
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin->fresh());

        $this->getJson(self::URL)->assertStatus(401)->assertJsonPath('code', 'account_disabled');
        $this->actingAs($admin->fresh());
        $this->putJson(self::URL, ['enabled' => true])->assertStatus(401)->assertJsonPath('code', 'account_disabled');
        $this->assertFalse(app(BotRuntimeMaintenance::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_only_an_administrator_reads_or_flips_it(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);
        $this->signInVerified($employee);

        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL, ['enabled' => true])->assertForbidden();
        $this->assertFalse(app(BotRuntimeMaintenance::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));

        // The service decides too, for a caller that skips the route.
        try {
            app(BotRuntimeMaintenance::class)->set($employee, BotMaintenanceGuard::BOT_INTAKE, true);
            $this->fail('a non-administrator paused the bot');
        } catch (BotMaintenanceRefused $refused) {
            $this->assertSame(BotMaintenanceRefused::FORBIDDEN, $refused->codeName);
        }
        $disabled = $this->admin();
        $disabled->forceFill(['disabled_at' => now()])->save();
        try {
            app(BotRuntimeMaintenance::class)->set($disabled, BotMaintenanceGuard::BOT_INTAKE, true);
            $this->fail('a disabled administrator paused the bot');
        } catch (BotMaintenanceRefused) {
        }
        $this->assertFalse(app(BotRuntimeMaintenance::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertSame(2, AuditEvent::query()->where('action', 'telegram.maintenance.runtime_change_denied')->count());

        // The control: an administrator may.
        $this->assertTrue(app(BotRuntimeMaintenance::class)->set($this->admin(), BotMaintenanceGuard::BOT_INTAKE, true));
    }

    public function test_flipping_it_needs_fresh_two_factor(): void
    {
        $this->signInVerified($this->admin());
        $this->withSession(['2fa_verified_at' => time() - 16 * 60]);

        $this->putJson(self::URL, ['enabled' => true])->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');
        $this->assertFalse(app(BotRuntimeMaintenance::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_only_the_intake_bot_is_switchable_and_the_answer_names_no_server_value(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'true');
        config()->set('starlink_intake.bot_token', '1234567:secret-intake-token');
        $this->signInVerified($this->admin());

        $this->putJson('/api/platform/admin/telegram/bots/telegram-account-lookup/maintenance', ['enabled' => true])->assertNotFound();
        try {
            app(BotRuntimeMaintenance::class)->set($this->admin(), BotMaintenanceGuard::BOT_LOOKUP, true);
            $this->fail('the lookup bot was switched');
        } catch (BotMaintenanceRefused $refused) {
            $this->assertSame(BotMaintenanceRefused::NOT_CONTROLLABLE, $refused->codeName);
        }
        $this->putJson(self::URL, ['enabled' => 'yes'])->assertStatus(422);

        $body = (string) $this->getJson(self::URL)->assertOk()->getContent();
        foreach (['secret-intake-token', 'STARLINK_INTAKE', 'maintenance.enabled', '"true"', 'webhook'] as $absent) {
            $this->assertStringNotContainsString($absent, $body);
        }
        $this->assertSame(
            ['bot', 'enabled', 'runtime_enabled', 'server_enforced', 'changed_at', 'changed_by'],
            array_keys($this->getJson(self::URL)->json('maintenance')),
        );
    }

    /**
     * Read on every update: a table that cannot be read (between a deploy's
     * code and its migration) answers "not paused here" and is reported,
     * rather than taking the bot off the air or failing its webhook.
     */
    public function test_an_unreadable_settings_table_neither_pauses_the_bot_nor_fails_the_webhook(): void
    {
        Exceptions::fake();
        Schema::drop('telegram_bot_runtime_settings');

        $this->assertFalse(app(BotRuntimeMaintenance::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        // Logged through the exception handler, not swallowed.
        Exceptions::assertReported(QueryException::class);
        $this->postIntake($this->message(self::CUSTOMER, '/help'))->assertOk();
        $this->assertNotContains(app(BotMaintenanceGuard::class)->notice(), $this->telegram->renderedTexts(self::CUSTOMER));

        // The server switch still decides on its own.
        config()->set('starlink_intake.maintenance.enabled', 'true');
        $this->assertTrue(app(BotMaintenanceGuard::class)->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_bot_status_names_the_runtime_switch(): void
    {
        app(BotRuntimeMaintenance::class)->set($this->admin(), BotMaintenanceGuard::BOT_INTAKE, true);

        // Its exit code is about tokens and secrets, unset here; the report is the point.
        Artisan::call('telegram:bot-status', ['--json' => true]);
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/"bot": "starlink-intake".+?"maintenance": true.+?"maintenance_source": "runtime".+?"maintenance_runtime": true/s', $output);
        $this->assertMatchesRegularExpression('/"bot": "telegram-account-lookup".+?"maintenance": false.+?"maintenance_runtime": false/s', $output);
    }

    // ---- fixtures ----------------------------------------------------------------------

    private function admin(?string $chat = null): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        if ($chat !== null) {
            $user->forceFill(['telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        }

        return $user->fresh();
    }

    /** @param array<string,mixed> $body */
    private function postIntake(array $body): TestResponse
    {
        return $this->postJson('/api/starlink-intake/telegram/webhook', $body, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ]);
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['update_id' => random_int(1, 999999), 'message' => [
            'message_id' => 1,
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'is_bot' => false],
            'text' => $text,
        ]];
    }
}
