<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * sendMessage for the account-lookup bot's own token.
 *
 * Deliberately not shared with the intake or mail bots: each bot owns its token
 * and its timeouts, so a revoked token or a slow endpoint on one cannot silence
 * the others.
 *
 * The two timeouts matter separately. Levant Link's client set neither, and a
 * Telegram outage that accepted the TCP connection but never replied held a
 * PHP-FPM worker for the full 30-second default on every single message. The
 * connect timeout bounds "cannot reach Telegram"; the request timeout bounds
 * "Telegram is answering slowly or not at all".
 *
 * Not final: it is the external boundary the tests fake.
 */
class LookupTelegramClient
{
    /** @param array<string,mixed> $config */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {}

    public function sendMessage(int|string $chatId, string $text): LookupSendResult
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            // Never log the token, present or absent — only the fact.
            Log::warning('telegram_lookup.client.missing_token');

            return LookupSendResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/sendMessage', rtrim((string) ($this->config['api_base_url'] ?? ''), '/'), $token);
        $http = (array) ($this->config['http'] ?? []);
        $maxAttempts = 1 + max(0, (int) ($http['retry_attempts'] ?? 1));
        $delayMs = max(0, (int) ($http['retry_delay_ms'] ?? 300));

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            // MarkdownV2 buys the tap-to-copy code spans employees rely on.
            // Every interpolated value goes through MarkdownV2::escape first —
            // see AccountCardFormatter. Nothing reaches here unescaped.
            'parse_mode' => 'MarkdownV2',
            'disable_web_page_preview' => true,
        ];

        $attempt = 0;
        $last = LookupSendResult::failure('not_attempted');

        while ($attempt < $maxAttempts) {
            $attempt++;
            $last = $this->attempt($url, $payload, $chatId, $attempt);

            if ($last->ok) {
                return $last;
            }
            // Retry only transport-level trouble. A Telegram error code means
            // the request itself was wrong or refused; repeating it is noise,
            // and repeating a possibly-delivered send duplicates the message.
            if (! $this->isRetryable($last) || $attempt >= $maxAttempts) {
                return $last;
            }
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }

        return $last;
    }

    /** @param array<string,mixed> $payload */
    private function attempt(string $url, array $payload, int|string $chatId, int $attempt): LookupSendResult
    {
        $http = (array) ($this->config['http'] ?? []);

        try {
            $response = $this->http
                ->connectTimeout((int) ($http['connect_timeout'] ?? 3))
                ->timeout((int) ($http['request_timeout'] ?? 6))
                ->asForm()
                ->post($url, $payload);

            $json = $response->json();
            $data = is_array($json) ? $json : [];

            if ($response->failed() || ($data['ok'] ?? false) !== true) {
                $code = isset($data['error_code']) ? (string) $data['error_code'] : (string) $response->status();
                // Descriptions are Telegram's own words and safe to keep, but
                // bounded: a huge body must not land in the log.
                $description = isset($data['description'])
                    ? mb_substr((string) $data['description'], 0, 200)
                    : null;

                Log::warning('telegram_lookup.client.send_failed', [
                    'chat_id' => (string) $chatId,
                    'status' => $response->status(),
                    'error_code' => $code,
                    'attempt' => $attempt,
                ]);

                // 429 and 5xx are Telegram asking us to come back later.
                return $response->status() === 429 || $response->serverError()
                    ? LookupSendResult::uncertain('http_'.$response->status(), $attempt)
                    : LookupSendResult::failure($code, $description, $attempt);
            }

            $messageId = $data['result']['message_id'] ?? null;

            return LookupSendResult::success(is_numeric($messageId) ? (int) $messageId : null, $attempt);
        } catch (ConnectionException) {
            Log::warning('telegram_lookup.client.transport_uncertain', [
                'chat_id' => (string) $chatId, 'attempt' => $attempt,
            ]);

            return LookupSendResult::uncertain('transport_uncertain', $attempt);
        } catch (Throwable $e) {
            // Class name only. An exception message can quote the request URL,
            // which carries the bot token.
            Log::error('telegram_lookup.client.exception', [
                'chat_id' => (string) $chatId,
                'exception_class' => $e::class,
                'attempt' => $attempt,
            ]);

            return LookupSendResult::failure('application_exception', null, $attempt);
        }
    }

    /**
     * A 429 or 5xx means Telegram explicitly did not deliver, so resending is
     * clean. A dropped connection is genuinely ambiguous — Laravel reports a
     * connect timeout and a read timeout as the same exception, so we cannot
     * know whether the message went out.
     *
     * We retry it anyway, and that is a deliberate trade: this bot only ever
     * sends read-only replies, so the worst case is an employee seeing the same
     * account card twice, against the alternative of being answered not at all.
     * A bot with write side effects must not copy this policy.
     */
    private function isRetryable(LookupSendResult $result): bool
    {
        return $result->uncertain;
    }
}
