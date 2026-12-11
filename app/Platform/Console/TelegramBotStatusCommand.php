<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Telegram\BotMaintenanceGuard;
use App\Platform\Telegram\BotRuntimeMaintenance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Why is this bot silent?
 *
 * Three separate bots answer three separate webhooks here, and each one can be
 * quiet for a different reason: no token, no webhook secret, a rollout gate
 * that was never switched on, maintenance mode, or a webhook Telegram is not
 * actually delivering to. Every one of those looks identical from a chat
 * window — nothing happens — and until now answering the question meant
 * reading three config files and guessing at an `.env` nobody can see.
 *
 * `intake:verify-platform-identities` reports two of these facts for one of
 * the three bots. This is the whole picture in one place.
 *
 * Read-only. Presence and shape only: a bot token in a deploy transcript is a
 * leaked bot token, and the same is true of a webhook secret.
 *
 * `--remote` additionally asks Telegram `getWebhookInfo` for each configured
 * bot. That is the one fact this application cannot know about itself — the
 * webhook is registered by hand at cutover and nothing here ever calls
 * `setWebhook`, so a bot with perfect local configuration and no registered
 * webhook is silent and looks fine. It sends the token to Telegram and to
 * nowhere else, prints no part of it, and changes nothing.
 *
 * Exits non-zero when a bot cannot answer anybody, so a deploy check can fail
 * on it. Maintenance mode is deliberately NOT a failure: it is a decision, and
 * a command that went red on a deliberate act would train people to ignore it.
 */
final class TelegramBotStatusCommand extends Command
{
    protected $signature = 'telegram:bot-status
        {--remote : also ask Telegram whether each webhook is registered}
        {--json : machine-readable output}';

    protected $description = 'Report whether each Telegram bot can answer, and what is stopping it.';

    /**
     * The three bots, and where each one keeps its settings.
     *
     * `gate` is the rollout kill switch, present only where one exists — the
     * lookup bot ships inert on purpose. `maintenance` is the guard's bot key,
     * null for a bot the guard does not cover.
     *
     * @var list<array{key:string,label:string,token:string,secret:string,base:string,gate:?string,gate_env:?string,maintenance:?string,path:string}>
     */
    private const BOTS = [
        [
            'key' => 'starlink-helper',
            'label' => 'Starlink Helper (codes / reset links)',
            'token' => 'starlink_helper.telegram.bot_token',
            'secret' => 'starlink_helper.telegram.webhook_secret',
            'base' => 'starlink_helper.telegram.api_base_url',
            'gate' => null,
            'gate_env' => null,
            'maintenance' => null,
            'path' => '/api/starlink/telegram/webhook',
        ],
        [
            'key' => 'starlink-intake',
            'label' => 'Starlink Intake (requests / approvals)',
            'token' => 'starlink_intake.bot_token',
            'secret' => 'starlink_intake.webhook_secret',
            'base' => 'starlink_intake.api_base_url',
            'gate' => null,
            'gate_env' => null,
            'maintenance' => BotMaintenanceGuard::BOT_INTAKE,
            'path' => '/api/starlink-intake/telegram/webhook',
        ],
        [
            'key' => 'telegram-account-lookup',
            'label' => 'Account Lookup (بوت الاستعلام)',
            'token' => 'telegram_account_lookup.bot_token',
            'secret' => 'telegram_account_lookup.webhook_secret',
            'base' => 'telegram_account_lookup.api_base_url',
            'gate' => 'telegram_account_lookup.enabled',
            'gate_env' => 'TELEGRAM_ACCOUNT_LOOKUP_ENABLED',
            'maintenance' => BotMaintenanceGuard::BOT_LOOKUP,
            'path' => '/api/telegram-account-lookup/webhook',
        ],
    ];

    public function handle(BotMaintenanceGuard $maintenance, BotRuntimeMaintenance $runtime): int
    {
        $remote = (bool) $this->option('remote');
        $report = [];

        foreach (self::BOTS as $bot) {
            $token = $this->configured($bot['token']);
            $secret = $this->configured($bot['secret']);
            $gate = $bot['gate'] === null ? null : config($bot['gate']) === true;

            $row = [
                'bot' => $bot['key'],
                'label' => $bot['label'],
                'webhook_path' => $bot['path'],
                'token_configured' => $token,
                'webhook_secret_configured' => $secret,
                'rollout_gate' => $gate,
                'rollout_gate_env' => $bot['gate_env'],
                'maintenance' => $bot['maintenance'] === null
                    ? null
                    : $maintenance->isEnabledFor($bot['maintenance']),
                // Which of the three switches decided it. Editing the global
                // while a per-bot override is present changes nothing, and
                // looks exactly like the change not taking effect.
                'maintenance_source' => $bot['maintenance'] === null
                    ? null
                    : $maintenance->sourceFor($bot['maintenance']),
                // The administrator's switch in LEVANT, on its own: it can be
                // on beside a server switch that already decides.
                'maintenance_runtime' => $bot['maintenance'] === null
                    ? null
                    : $runtime->isEnabledFor($bot['maintenance']),
            ];

            // "Silent" is the operational question: can this bot answer anyone
            // at all. Maintenance is not silence — it replies with the notice,
            // and an administrator still gets normal service.
            $row['silent'] = ! $token || ! $secret || $gate === false;
            $row['reasons'] = $this->reasons($row);

            if ($remote && $token) {
                $row['telegram'] = $this->webhookInfo((string) config($bot['token']), (string) config($bot['base']));
            }

            $report[] = $row;
        }

        $silent = array_values(array_filter($report, fn (array $r): bool => $r['silent']));

        $this->option('json') ? $this->renderJson($report) : $this->renderTable($report, $remote);

        return $silent === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Every reason this bot cannot answer, not just the first.
     *
     * Reporting one at a time turns a single fix into three round trips
     * against a production server the operator has to SSH into each time.
     *
     * @param  array<string,mixed>  $row
     * @return list<string>
     */
    private function reasons(array $row): array
    {
        return array_values(array_filter([
            $row['token_configured'] ? null : 'no bot token — Telegram cannot be answered at all',
            $row['webhook_secret_configured'] ? null : 'no webhook secret — every update is refused before it is read',
            $row['rollout_gate'] === false
                ? sprintf('rollout gate off — set %s=true; until then the webhook answers 200 and does nothing', $row['rollout_gate_env'])
                : null,
        ]));
    }

    /**
     * What Telegram believes about this bot's webhook.
     *
     * Failure is reported, never thrown: a diagnostic that dies because the
     * network is unreachable has answered none of the questions it could have
     * answered offline.
     *
     * @return array<string,mixed>
     */
    private function webhookInfo(string $token, string $base): array
    {
        try {
            $response = Http::connectTimeout(4)->timeout(8)
                ->get(rtrim($base, '/').'/bot'.$token.'/getWebhookInfo');

            if (! $response->successful()) {
                // The status alone. A Telegram error body for a bad token can
                // echo the request, and this output is pasted into chats.
                return ['error' => 'telegram returned HTTP '.$response->status()];
            }

            $info = (array) ($response->json('result') ?? []);

            return [
                'url' => $info['url'] ?? '',
                'registered' => ($info['url'] ?? '') !== '',
                // A number that keeps climbing across two runs means Telegram
                // is delivering and this application is not accepting.
                'pending_update_count' => $info['pending_update_count'] ?? null,
                // The most useful line Telegram gives: a wrong secret, a bad
                // certificate and a 500 all show up here in plain words.
                'last_error_message' => $info['last_error_message'] ?? null,
                'last_error_date' => isset($info['last_error_date'])
                    ? date('c', (int) $info['last_error_date'])
                    : null,
            ];
        } catch (Throwable $e) {
            return ['error' => 'could not reach Telegram: '.$e->getMessage()];
        }
    }

    private function configured(string $key): bool
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '';
    }

    /** @param list<array<string,mixed>> $report */
    private function renderJson(array $report): void
    {
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param list<array<string,mixed>> $report */
    private function renderTable(array $report, bool $remote): void
    {
        foreach ($report as $row) {
            $this->newLine();
            $this->line(sprintf('<options=bold>%s</>', $row['label']));
            $this->line(sprintf('  %-26s %s', 'webhook path', $row['webhook_path']));
            $this->line(sprintf('  %-26s %s', 'bot token', $row['token_configured'] ? 'configured' : 'MISSING'));
            $this->line(sprintf('  %-26s %s', 'webhook secret', $row['webhook_secret_configured'] ? 'configured' : 'MISSING'));

            if ($row['rollout_gate'] !== null) {
                $this->line(sprintf(
                    '  %-26s %s', 'rollout gate',
                    $row['rollout_gate'] ? 'on' : 'OFF ('.$row['rollout_gate_env'].')',
                ));
            }
            if ($row['maintenance'] !== null) {
                $this->line(sprintf(
                    '  %-26s %s', 'maintenance mode',
                    $row['maintenance']
                        ? 'ON — replies with the notice, admins pass (from: '.$row['maintenance_source'].')'
                        : 'off (from: '.$row['maintenance_source'].')',
                ));
            }

            if ($remote && isset($row['telegram'])) {
                foreach ((array) $row['telegram'] as $key => $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $this->line(sprintf('  %-26s %s', 'telegram: '.$key, var_export($value, true)));
                }
            }

            foreach ($row['reasons'] as $reason) {
                $this->error('  '.$reason);
            }
            if ($row['reasons'] === []) {
                $this->info('  can answer');
            }
        }

        $this->newLine();
        if ($remote) {
            return;
        }

        // Said once, at the end: local configuration cannot tell whether
        // Telegram is actually delivering. A bot that looks perfect here and
        // has no registered webhook is silent.
        $this->comment('Local configuration only. Re-run with --remote to ask Telegram whether each webhook is registered.');
    }
}
