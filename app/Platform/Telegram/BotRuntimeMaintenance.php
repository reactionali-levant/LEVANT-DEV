<?php

declare(strict_types=1);

namespace App\Platform\Telegram;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The maintenance switch an administrator flips from LEVANT (2026-10-22).
 *
 * The server's maintenance variables (`BotMaintenanceGuard`) need an `.env`
 * edit and a config reload; this one is a row, read on every webhook update,
 * so it takes effect on the next message. It only ever ADDS maintenance:
 * `BotMaintenanceGuard::isEnabledFor()` is on while either this or the server
 * says so, and turning this off never lifts a maintenance the server imposes.
 *
 * Keyed by bot name. Only the bots in `CONTROLLABLE` may be switched from the
 * platform; every other bot reads as off here.
 */
final readonly class BotRuntimeMaintenance
{
    /** The bots an administrator may pause from LEVANT. */
    public const CONTROLLABLE = [BotMaintenanceGuard::BOT_INTAKE];

    public function __construct(
        private AuditLogger $audit,
        private ServerBotMaintenance $server,
    ) {}

    /**
     * Whether an administrator has paused this bot from LEVANT.
     *
     * Read on every webhook update. A settings table that cannot be read — the
     * moment between a deploy's code and its migration, above all — must
     * neither take the bot off the air nor turn its webhook into an error
     * Telegram retries: the read reports the failure and answers "not paused
     * here", and the server's own variables still decide.
     */
    public function isEnabledFor(string $bot): bool
    {
        try {
            return (bool) TelegramBotRuntimeSetting::query()->where('bot', $bot)->value('maintenance_enabled');
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    public function settingFor(string $bot): ?TelegramBotRuntimeSetting
    {
        return TelegramBotRuntimeSetting::query()->with('maintenanceChangedBy:id,name')->where('bot', $bot)->first();
    }

    /**
     * Pause the bot, or end the pause this switch made. Returns whether it
     * changed; a press that asks for the state already set changes nothing and
     * writes nothing.
     *
     * Decided here, not only by the route's `admin` middleware: the actor is
     * re-read, and must still be an administrator who is not disabled.
     *
     * @throws BotMaintenanceRefused
     */
    public function set(User $actor, string $bot, bool $enabled): bool
    {
        if (! in_array($bot, self::CONTROLLABLE, true)) {
            throw new BotMaintenanceRefused(BotMaintenanceRefused::NOT_CONTROLLABLE);
        }

        // Outside the transaction, so the refusal's own audit row survives it.
        $current = User::query()->find($actor->getKey());
        if ($current === null || $current->isDisabled() || ! $current->isAdmin()) {
            $this->audit->denied('platform', 'telegram.maintenance.runtime_change_denied', $actor, [
                'bot' => $bot,
                'requested_maintenance' => $enabled,
            ]);
            throw new BotMaintenanceRefused(BotMaintenanceRefused::FORBIDDEN);
        }

        return DB::transaction(function () use ($current, $bot, $enabled): bool {
            // One row per bot, created on first use and then locked: two
            // administrators pressing at once are serialised, and each reads
            // the state the other left.
            TelegramBotRuntimeSetting::query()->insertOrIgnore([
                'bot' => $bot,
                'maintenance_enabled' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            /** @var TelegramBotRuntimeSetting $setting */
            $setting = TelegramBotRuntimeSetting::query()->where('bot', $bot)->lockForUpdate()->firstOrFail();

            $previous = (bool) $setting->maintenance_enabled;
            if ($previous === $enabled) {
                return false;
            }

            $setting->forceFill([
                'maintenance_enabled' => $enabled,
                'maintenance_changed_at' => now(),
                'maintenance_changed_by_user_id' => $current->getKey(),
            ])->save();

            // What was asked, what the switch now says, and what the bot does
            // as a result — the server's variables still decide on their own.
            $serverEnforced = $this->server->isEnforced($bot);
            $this->audit->success('platform', 'telegram.maintenance.runtime_changed', $current, [
                'bot' => $bot,
                'requested_maintenance' => $enabled,
                'runtime_maintenance' => $enabled,
                'previous_runtime_maintenance' => $previous,
                'server_enforced' => $serverEnforced,
                'effective_maintenance' => $serverEnforced || $enabled,
            ]);

            return true;
        });
    }
}
