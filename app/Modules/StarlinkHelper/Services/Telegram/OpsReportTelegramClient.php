<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Telegram;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The operations report bot, and the credential the extension no longer holds.
 *
 * `levant-ops-report` posted to `api.telegram.org` itself with a bot token
 * written into `content.js` — a file every employee unzips onto their own disk,
 * so anyone who opened the folder could post to the group as that bot. This is
 * the replacement: the token stays on the server and the extension asks us to
 * send.
 *
 * A fourth client rather than a reuse of one of the three existing ones. Each
 * bot in this codebase owns its token, its client and its limits precisely so
 * that a bad update or an outage on one cannot reach another; the ops report
 * bot is the same kind of thing and gets the same isolation.
 *
 * **The destination is configuration.** `chat_id` and `thread_id` are read from
 * config and never from a caller — an endpoint that let the client pick could
 * post company operations into any chat this bot can reach.
 */
final readonly class OpsReportTelegramClient
{
    public const ERR_NOT_CONFIGURED = 'ops_report_not_configured';

    public const ERR_DELIVERY_FAILED = 'ops_report_delivery_failed';

    /**
     * @param  array<string,mixed>  $config
     */
    public function __construct(
        private HttpFactory $http,
        private array $config,
    ) {}

    public function isConfigured(): bool
    {
        return $this->token() !== '' && (string) ($this->config['chat_id'] ?? '') !== '';
    }

    public function maxLength(): int
    {
        return (int) ($this->config['max_length'] ?? 3900);
    }

    /**
     * Send one report.
     *
     * @return array{ok:bool,code:?string,message_id:?int}
     */
    public function send(string $text): array
    {
        if (! $this->isConfigured()) {
            // Named distinctly from a delivery failure: "nobody set the token"
            // and "Telegram rejected us" need different actions, and collapsing
            // them would have an operator retrying a send that cannot work.
            Log::warning('starlink.ops_report.not_configured');

            return ['ok' => false, 'code' => self::ERR_NOT_CONFIGURED, 'message_id' => null];
        }

        $payload = [
            'chat_id' => (string) $this->config['chat_id'],
            'text' => $text,
            'disable_web_page_preview' => true,
        ];

        $thread = (string) ($this->config['thread_id'] ?? '');
        if ($thread !== '') {
            $payload['message_thread_id'] = $thread;
        }

        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 10))
                ->asForm()
                ->post($this->endpoint(), $payload);

            if ($response->failed()) {
                // The body can echo the request, and the URL contains the
                // token, so only the status is logged. Never the response.
                Log::warning('starlink.ops_report.failed', ['status' => $response->status()]);

                return ['ok' => false, 'code' => self::ERR_DELIVERY_FAILED, 'message_id' => null];
            }

            $id = $response->json('result.message_id');

            return ['ok' => true, 'code' => null, 'message_id' => is_int($id) ? $id : null];
        } catch (Throwable $e) {
            /*
             * The category and a redacted reason — never the exception, and
             * never its message verbatim.
             *
             * This used to log the message on the reasoning that only the
             * exception's STRING form carried the URL. The message carries it
             * too: a Guzzle connection failure reads `cURL error 28: … for
             * https://api.telegram.org/bot<TOKEN>/sendMessage`, and Guzzle
             * redacts only user-info, not the path the token lives in. So every
             * timeout wrote the bot token into the application log.
             */
            Log::warning('starlink.ops_report.exception', [
                'category' => class_basename($e),
                'reason' => $this->redacted($e->getMessage()),
            ]);

            return ['ok' => false, 'code' => self::ERR_DELIVERY_FAILED, 'message_id' => null];
        }
    }

    /**
     * A failure message safe to log: no token, no tokenised path, bounded.
     *
     * The literal token is removed wherever it appears, and any `/bot…/`
     * segment is collapsed as well, so a token this client does not currently
     * hold — a rotated one echoed back by a proxy — is caught by its shape.
     * Bounded so no request or response body can ride along in a long message.
     */
    private function redacted(string $message): string
    {
        $token = $this->token();
        if ($token !== '') {
            $message = str_replace($token, '[redacted]', $message);
        }

        $message = (string) preg_replace('~/bot[^/\s]+~i', '/bot[redacted]', $message);

        return mb_substr($message, 0, 300);
    }

    private function endpoint(): string
    {
        return sprintf(
            '%s/bot%s/sendMessage',
            rtrim((string) ($this->config['api_base_url'] ?? 'https://api.telegram.org'), '/'),
            $this->token(),
        );
    }

    private function token(): string
    {
        return trim((string) ($this->config['bot_token'] ?? ''));
    }
}
