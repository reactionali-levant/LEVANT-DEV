<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

/**
 * The signature on a bulk preview token: what the server read, handed to the
 * client and taken back unchanged.
 *
 * A preview token carries the operation's identity (random, 128 bits), its
 * expiry, the actor, and what each selected row was when the preview read it.
 * The client cannot alter any of it unseen: the payload is signed with the
 * application key under a context per kind of token, so a notes token is
 * never read as a plan token. Opaque to the client, never a secret — it names
 * no field values beyond ids (row evidence is a keyed hash, or the row's own
 * plan ids, which the reader already sees).
 *
 * One place for the arithmetic, so the two token kinds cannot drift
 * (AccountBulkNotesBasis, AccountBulkPlanBasis).
 */
final class AccountBulkSeal
{
    /** How long a preview can be applied (or retried). */
    public const TTL_SECONDS = 86400;

    /** @param  array<string,mixed>  $payload */
    public function seal(string $context, array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=').'.'.$this->sign($context, $json);
    }

    /**
     * The payload, when the token is this server's under this context; null
     * for anything else.
     *
     * @return array<string,mixed>|null
     */
    public function open(string $context, ?string $token): ?array
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 2) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($json === false || ! hash_equals($this->sign($context, $json), $parts[1])) {
            return null;
        }
        $payload = json_decode($json, true);

        return is_array($payload) ? $payload : null;
    }

    /** A new operation's identity. */
    public static function operationId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** A keyed hash, for row evidence a token must not reveal. */
    public function digest(string $context, string $value): string
    {
        return substr(hash_hmac('sha256', 'bulk-'.$context.'|'.$value, $this->key()), 0, 32);
    }

    private function sign(string $context, string $json): string
    {
        return hash_hmac('sha256', 'bulk-'.$context.'|'.$json, $this->key());
    }

    private function key(): string
    {
        return (string) config('app.key');
    }
}
