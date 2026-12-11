<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Platform\Telegram\BotMaintenanceGuard;
use App\Platform\Telegram\BotMaintenanceRefused;
use App\Platform\Telegram\BotRuntimeMaintenance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A bot's maintenance state, and the administrator's switch for it
 * (2026-10-22) — the status card on «إعدادات البوت».
 *
 * The answer always says what the bot is doing NOW (`enabled`, the same
 * decision the webhook makes) and why: the administrator's own switch
 * (`runtime_enabled`) and whether the server's variables force maintenance
 * (`server_enforced`), so a page never says the bot runs while the server
 * keeps it paused. No variable name, value, token or secret is sent.
 */
final class TelegramBotMaintenanceController extends Controller
{
    public function __construct(
        private readonly BotMaintenanceGuard $guard,
        private readonly BotRuntimeMaintenance $runtime,
    ) {}

    public function show(string $bot): JsonResponse
    {
        return response()->json(['maintenance' => $this->payload($bot)]);
    }

    /**
     * `PUT …/maintenance {enabled}` — pause the bot, or end the pause this
     * switch made. Fresh 2FA (route); the service re-checks the administrator
     * and audits the change.
     */
    public function update(Request $request, string $bot): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        try {
            $changed = $this->runtime->set($request->user(), $bot, (bool) $data['enabled']);
        } catch (BotMaintenanceRefused $refused) {
            return $refused->codeName === BotMaintenanceRefused::NOT_CONTROLLABLE
                ? response()->json(['code' => 'not_found', 'message' => 'هذا البوت غير موجود.'], 404)
                : response()->json(['code' => 'forbidden', 'message' => 'لا تملك صلاحية تغيير حالة البوت.'], 403);
        }

        return response()->json(['maintenance' => $this->payload($bot), 'changed' => $changed]);
    }

    /** @return array<string,mixed> */
    private function payload(string $bot): array
    {
        $setting = $this->runtime->settingFor($bot);

        return [
            'bot' => $bot,
            'enabled' => $this->guard->isEnabledFor($bot),
            'runtime_enabled' => (bool) ($setting?->maintenance_enabled ?? false),
            'server_enforced' => $this->guard->isServerEnforced($bot),
            'changed_at' => $setting?->maintenance_changed_at?->toIso8601String(),
            'changed_by' => $setting?->maintenanceChangedBy?->name,
        ];
    }
}
