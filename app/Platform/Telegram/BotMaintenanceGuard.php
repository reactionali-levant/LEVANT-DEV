<?php

declare(strict_types=1);

namespace App\Platform\Telegram;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Maintenance mode for the Telegram bots.
 *
 * One guard, two bots, no shared business logic. Each bot keeps its own token,
 * its own HTTP client, its own parse mode and its own webhook — this class owns
 * only the four things that must not be decided twice: is maintenance on for
 * this bot, may this actor bypass it, what does the notice say, and has this
 * actor already been told. "On" is the server's variables OR an
 * administrator's runtime switch in LEVANT (`BotRuntimeMaintenance`); the
 * bypass and the notice are the same whichever turned it on.
 *
 * The bypass is deliberately narrow. A Telegram identity is not authority: an
 * IntakeBotAdmin row, an intake sender, an operator, a supervisor and a
 * matching @username all confer exactly nothing here. The only thing that
 * bypasses maintenance is a platform user who is linked to the chat, holds the
 * `admin` role and is not disabled — read live from the database on every
 * update, so revoking the role or disabling the account takes effect on the
 * next message rather than at the next deploy.
 */
final class BotMaintenanceGuard
{
    public const BOT_INTAKE = 'starlink-intake';

    public const BOT_LOOKUP = 'telegram-account-lookup';

    /**
     * The maintenance notice, verbatim.
     *
     * This string is the contract — `tests/Feature/Platform/…` pins its exact
     * UTF-8 bytes. Do not reflow it, do not reorder it to match how a terminal
     * renders right-to-left text, and do not route it through the translator:
     * the owner approved this text, and a lang file would add a layer where it
     * could silently change.
     */
    private const NOTICE = "الإخوة الأكارم،\n"
        ."البوت متوقف مؤقتًا لإجراء أعمال صيانة وتحديثات مهمة، تشمل تحسين الأداء ورفع مستوى الحماية والأمان وإضافة عدد من التحسينات الجديدة.\n"
        ."سيتم إعلامكم فور انتهاء أعمال الصيانة وعودة الخدمة.\n"
        .'شكرًا لتفهمكم.';

    /** How long an actor stays quiet after being told once, per bot. */
    private const NOTICE_WINDOW_SECONDS = 600;

    public function __construct(
        private readonly ServerBotMaintenance $server,
        private readonly AuditLogger $audit,
        private readonly BotRuntimeMaintenance $runtime,
    ) {}

    /**
     * Is maintenance on for this bot?
     *
     * On while EITHER switch says so (2026-10-22): the server's variables
     * (`isServerEnforced()`) or the switch an administrator flips in LEVANT
     * (`BotRuntimeMaintenance`, read live on every update). The runtime switch
     * can only add maintenance — turning it off never lifts one the server
     * imposes, so the server stays the emergency authority.
     */
    public function isEnabledFor(string $bot): bool
    {
        return $this->isServerEnforced($bot) || $this->runtime->isEnabledFor($bot);
    }

    /**
     * Do the server's own variables put this bot in maintenance? The
     * emergency switch (`ServerBotMaintenance`); nothing in LEVANT lifts it.
     */
    public function isServerEnforced(string $bot): bool
    {
        return $this->server->isEnforced($bot);
    }

    /**
     * Which switch decided it: `bot`, `global`, `runtime`, or `default`.
     *
     * "Maintenance is on" and "which of the switches turned it on" are
     * different questions, and an operator staring at a silent bot needs the
     * second one — editing the global while a per-bot override is present
     * changes nothing at all, and looks exactly like the change not taking
     * effect. `runtime` when the server's variables leave it off and an
     * administrator paused it in LEVANT. Reported by `telegram:bot-status`.
     */
    public function sourceFor(string $bot): string
    {
        $server = $this->server->source($bot);

        return ! $this->isServerEnforced($bot) && $this->runtime->isEnabledFor($bot) ? 'runtime' : $server;
    }

    /**
     * Should this update be refused?
     *
     * Fail-closed on identity: an update with no usable actor id cannot prove
     * an admin bypass, so while maintenance is on it is blocked.
     */
    public function shouldBlock(?string $actorTelegramId, string $bot): bool
    {
        if (! $this->isEnabledFor($bot)) {
            return false;
        }

        return ! $this->isBypassAdmin($actorTelegramId);
    }

    public function notice(): string
    {
        return self::NOTICE;
    }

    /**
     * May the notice be sent to this actor right now?
     *
     * NOT a pure query: it consumes the throttle slot, so call it once per
     * blocked update and only when a reply can actually be delivered. A
     * bypassing admin never reaches this method, so an admin using the bot
     * during maintenance cannot burn somebody else's slot — or their own.
     *
     * The key carries the bot name and a one-way hash of the actor id. The raw
     * Telegram id never reaches the cache store, and the two bots cannot share
     * a slot, so being told about Intake does not silence Lookup.
     */
    public function shouldSendNotice(?string $actorTelegramId, string $bot): bool
    {
        $key = $this->throttleKey($bot, $actorTelegramId);
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return false;
        }
        RateLimiter::hit($key, self::NOTICE_WINDOW_SECONDS);

        return true;
    }

    /**
     * Record the refusal.
     *
     * Written only when the notice was actually sent — that is, at most once
     * per actor per bot per ten minutes. Auditing every blocked update would
     * turn a chatty group into an unbounded row count during a week-long
     * window and bury the events worth reading. It follows the convention the
     * lookup bot already uses for rate limiting, which audits once per window
     * rather than once per refused message.
     *
     * Metadata is the minimum that supports an investigation: which bot, the
     * hashed actor, and whether anyone was told. No message text, no callback
     * payload, no username, no display name, no raw chat or actor id.
     */
    public function recordBlocked(string $bot, ?string $actorTelegramId, bool $noticeSent): void
    {
        if (! $noticeSent) {
            return;
        }

        $this->audit->denied('platform', 'telegram.maintenance.blocked', null, [
            'bot' => $bot,
            'actor_hash' => $this->actorHash($actorTelegramId),
            'notice_sent' => true,
        ]);
    }

    /**
     * The one bypass.
     *
     * `users.role === 'admin'` exactly — not `User::isAdmin()`, which also
     * honours the legacy `is_admin` column. The owner specified the role
     * column, and the narrower test is the safer one.
     */
    private function isBypassAdmin(?string $actorTelegramId): bool
    {
        $id = trim((string) $actorTelegramId);

        // A human actor id is a positive integer. A negative value is a group
        // or channel chat, which is never a person and must never bypass.
        if (preg_match('/^\d{1,32}$/', $id) !== 1) {
            return false;
        }

        return User::query()
            ->where('telegram_chat_id', $id)
            ->whereNull('disabled_at')
            ->where('role', User::ROLE_ADMIN)
            ->exists();
    }

    private function throttleKey(string $bot, ?string $actorTelegramId): string
    {
        return 'telegram-maintenance:'.$bot.':'.$this->actorHash($actorTelegramId);
    }

    private function actorHash(?string $actorTelegramId): string
    {
        return substr(hash('sha256', trim((string) $actorTelegramId)), 0, 32);
    }
}
