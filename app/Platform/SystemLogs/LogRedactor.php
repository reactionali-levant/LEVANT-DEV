<?php

declare(strict_types=1);

namespace App\Platform\SystemLogs;

/**
 * Removes credentials from log context before it reaches a browser.
 *
 * ## Why this exists even though nothing should log a secret
 *
 * `AuditLogger` deny-lists secrets, and the Telegram clients are careful never
 * to log a token. That protects what we write from now on; it does nothing for
 * what is already on disk. A log file is years of lines written by every
 * version of this application that ever ran, including the one that had the
 * bug, and this viewer would put all of it on a screen.
 *
 * So redaction happens on the way OUT, on every value, every time. It is the
 * only layer that can protect against a log statement nobody remembers writing.
 *
 * ## Keys, not values
 *
 * Matching on key names rather than on value shapes is deliberate. A regex for
 * "things that look like a token" both misses real credentials and destroys
 * ordinary identifiers, and an operator who cannot see `topic_id` cannot use
 * the page. Identifiers are the reason to open it: account ids, telegram ids,
 * classification ids, topic ids and CF-Ray are all kept.
 */
final class LogRedactor
{
    public const PLACEHOLDER = '[REDACTED]';

    /**
     * Substrings matched case-insensitively anywhere in a key.
     *
     * Substring rather than exact: real logs carry `bot_token`,
     * `telegram_bot_token`, `X-Api-Key` and `authorization_header`, and an
     * exact list would have to predict every one of them. The cost is that a
     * key merely CONTAINING one of these is redacted too — acceptable, because
     * the failure mode is a hidden value rather than a leaked one.
     *
     * @var list<string>
     */
    private const SENSITIVE = [
        'authorization',
        'bearer',
        'token',
        'password',
        'passwd',
        'secret',
        'cookie',
        'api_key',
        'apikey',
        'auth_key',
        'credential',
        'private_key',
        'signature',
        'session_id',
        'csrf',
    ];

    /**
     * Keys that CONTAIN a sensitive substring but are safe and useful.
     *
     * `token_id` names a row, not a credential; the identifier of a paired
     * device is exactly what an administrator is looking for. Exact matches
     * only — this is a short, reviewed list, not a second pattern language.
     *
     * @var list<string>
     */
    private const ALLOWED = [
        'token_id',
        'token_name',
        'token_ability',
        'tokenable_id',
        'has_token',
        'token_expired',
        'token_missing',
        'token_legacy',
    ];

    /**
     * @return mixed the same shape, with sensitive leaves replaced
     */
    public function redact(mixed $context, int $depth = 0): mixed
    {
        // A guard against a pathological structure, not an expected case. A
        // log line deep enough to hit this is unreadable anyway.
        if ($depth > 16) {
            return self::PLACEHOLDER;
        }

        if (is_array($context)) {
            $out = [];
            foreach ($context as $key => $value) {
                $out[$key] = is_string($key) && $this->isSensitive($key)
                    ? self::PLACEHOLDER
                    : $this->redact($value, $depth + 1);
            }

            return $out;
        }

        if (is_object($context)) {
            return $this->redact((array) $context, $depth + 1);
        }

        return $context;
    }

    public function isSensitive(string $key): bool
    {
        /*
         * Separators are normalised before matching.
         *
         * The same credential arrives as `api_key`, `apiKey`, `X-Api-Key` and
         * `api key` depending on whether it came from config, a header or a
         * request dump — and `X-Api-Key` is precisely the one an old debug line
         * is most likely to have written. Matching the literal spellings would
         * mean listing every variant and still missing the next one.
         */
        $lower = str_replace([' ', '-', '.'], '_', mb_strtolower(trim($key)));

        if (in_array($lower, self::ALLOWED, true)) {
            return false;
        }

        foreach (self::SENSITIVE as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A `Bearer …` that appears in free text rather than in a key.
     *
     * Applied to the message line, where an old `Log::error($e->getMessage())`
     * may have carried a whole header. Narrow on purpose: only the credential
     * after the scheme is replaced, so the line still reads.
     */
    public function redactText(string $text): string
    {
        return (string) preg_replace(
            '/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i',
            '$1 '.self::PLACEHOLDER,
            $text,
        );
    }
}
