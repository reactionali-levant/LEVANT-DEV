<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Telegram;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Minimal Telegram Bot API client: `sendMessage`, and `setMyCommands` for the
 * slash menu. Each method is typed and named rather than a generic call(), to
 * keep call sites grep-able.
 */
class TelegramClient
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {}

    public function sendMessage(int|string $chatId, string $text): bool
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('telegram.client.missing_token');

            return false;
        }

        $url = sprintf('%s/bot%s/sendMessage', rtrim((string) $this->config['api_base_url'], '/'), $token);

        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 5))
                ->asForm()
                ->post($url, [
                    'chat_id'                  => $chatId,
                    'text'                     => $text,
                    'parse_mode'               => $this->config['parse_mode'] ?? 'Markdown',
                    'disable_web_page_preview' => true,
                ]);

            if ($response->failed()) {
                Log::warning('telegram.client.send_failed', [
                    'chat_id' => $chatId,
                    'status'  => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::error('telegram.client.exception', [
                'chat_id' => $chatId,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Replace this bot's slash-command menu, for every chat.
     *
     * True only when Telegram's body says `"ok": true` — its own success
     * signal, which every refusal (a non-2xx included) lacks. A caller told
     * "done" for a menu Telegram rejected would leave the old menu in place
     * with nothing saying so. The log carries the status and Telegram's own
     * description, never the token.
     *
     * @param  list<array{command:string,description:string}>  $commands
     */
    public function setMyCommands(array $commands): bool
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('telegram.client.missing_token');

            return false;
        }

        $url = sprintf('%s/bot%s/setMyCommands', rtrim((string) $this->config['api_base_url'], '/'), $token);

        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 5))
                ->asForm()
                ->post($url, ['commands' => json_encode($commands, JSON_UNESCAPED_UNICODE)]);

            if ($response->json('ok') !== true) {
                Log::warning('telegram.client.set_commands_failed', [
                    'status' => $response->status(),
                    'description' => is_string($response->json('description')) ? $response->json('description') : null,
                ]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::error('telegram.client.exception', ['exception_class' => $e::class]);

            return false;
        }
    }
}
