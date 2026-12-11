<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;

/**
 * What one reported Starlink operation SAYS, reduced to a digest.
 *
 * A retried event id is a replay only when it describes the same event. It
 * used to be enough for the same employee to send the same operation and
 * result: a second, different operation under a reused id — another account,
 * another source, another product — was answered as a harmless replay and
 * silently lost (security review of PR #27, finding A).
 *
 * The digest covers every fact the client sends that changes the meaning of
 * the event, normalized so a genuine retry of the same request hashes the
 * same: the operation, source and result, the correlation, the extension
 * version, the logins, the device, the service line, the ACC, the product,
 * both values, the error code, the allow-listed details, and WHEN the client
 * says it happened (`client_occurred_at`, in UTC to the millisecond) — the
 * outbox re-sends that same stamp, so a changed one under the same id is a
 * different event. It leaves out the event id itself, `client_sent_at` (each
 * delivery attempt's own clock reading, which differs on every retry by
 * design), and anything the SERVER derived — which account the logins named
 * is today's database, and a retry must not change meaning because an
 * unrelated row changed in between.
 */
final class OperationEventFingerprint
{
    /**
     * @param  array<string,mixed>  $data  a validated `ReportOperationEventRequest`
     */
    public static function of(array $data): string
    {
        $aliases = [];
        foreach ((array) ($data['alias_evidence'] ?? []) as $item) {
            if (is_array($item)) {
                $aliases[] = [self::text($item['source'] ?? null), strtolower((string) self::text($item['email'] ?? null))];
            }
        }
        sort($aliases);

        $device = (array) ($data['device'] ?? []);
        $details = (array) ($data['details'] ?? []);

        $canonical = [
            'operation' => self::text($data['operation'] ?? null),
            'source' => self::text($data['source'] ?? null),
            'result' => self::text($data['result'] ?? null),
            'correlation_id' => self::lower($data['correlation_id'] ?? null),
            'extension_version' => self::text($data['extension_version'] ?? null),
            'client_occurred_at' => ClientOperationTime::canonical(self::text($data['client_occurred_at'] ?? null)),
            'alias_evidence' => $aliases,
            'device' => [
                self::text($device['dish_serial_number'] ?? null),
                self::text($device['kit_number'] ?? null),
                self::text($device['user_terminal_id'] ?? null),
            ],
            'service_line_id' => self::text($data['service_line_id'] ?? null),
            'provider_account_reference' => self::text($data['provider_account_reference'] ?? null),
            'product_id' => self::text($data['product_id'] ?? null),
            'previous_value' => self::text($data['previous_value'] ?? null),
            'new_value' => self::text($data['new_value'] ?? null),
            'error_code' => self::text($data['error_code'] ?? null),
            'details' => [
                'http_status' => isset($details['http_status']) ? (int) $details['http_status'] : null,
                'schedule' => self::flag($details['schedule'] ?? null),
                'is_immediate' => self::flag($details['is_immediate'] ?? null),
                'provider_error_codes' => array_values(array_map('strval', (array) ($details['provider_error_codes'] ?? []))),
                'verification' => self::text($details['verification'] ?? null),
                'effective_at' => self::text($details['effective_at'] ?? null),
                'reactivation_path' => self::text($details['reactivation_path'] ?? null),
                // A data-block change's facts (2026-11-11) join the digest only
                // when sent, so every event recorded before them keeps the
                // digest it was stored with and its replay stays a replay.
                ...self::dataBlockChange($details),
                ...self::replacementFacts($details),
            ],
        ];

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The path, the current-cycle flag and the target blocks — in the order
     * sent, since a different order is a different request body.
     *
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private static function dataBlockChange(array $details): array
    {
        $facts = [];
        if (self::text($details['change_path'] ?? null) !== null) {
            $facts['change_path'] = self::text($details['change_path']);
        }
        if (self::flag($details['apply_to_current_month'] ?? null) !== null) {
            $facts['apply_to_current_month'] = self::flag($details['apply_to_current_month']);
        }
        if (is_array($details['data_blocks'] ?? null) && $details['data_blocks'] !== []) {
            $facts['data_blocks'] = array_map(
                static fn (mixed $block): array => [
                    self::text(is_array($block) ? ($block['product_id'] ?? null) : null),
                    is_array($block) && isset($block['count']) ? (int) $block['count'] : null,
                ],
                array_values($details['data_blocks']),
            );
        }

        return $facts;
    }

    /** New facts are included only when sent, preserving old replay digests. */
    private static function replacementFacts(array $details): array
    {
        $facts = [];
        foreach (['replacement_create_accepted', 'replacement_delete_accepted', 'replacement_readback_verified', 'replacement_recovered'] as $key) {
            if (array_key_exists($key, $details)) {
                $facts[$key] = self::flag($details[$key]);
            }
        }

        return $facts;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function lower(mixed $value): ?string
    {
        $text = self::text($value);

        return $text === null ? null : strtolower($text);
    }

    private static function flag(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [1, '1', 'true'], true)) {
            return true;
        }
        if (in_array($value, [0, '0', 'false'], true)) {
            return false;
        }

        return null;
    }
}
