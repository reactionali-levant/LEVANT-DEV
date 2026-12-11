<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use InvalidArgumentException;

/**
 * Self-contained RFC 6238 TOTP implementation.
 *
 * No extra dependency: PHP's hash_hmac + base32 alphabet are enough.
 * Defaults match what Google Authenticator / Authy use:
 *
 *   - SHA-1, 6 digits, 30-second period
 *   - secret length: 20 bytes (160 bits) → 32 base32 characters
 *
 * The verify() method accepts a small drift window (±1 step by default,
 * i.e. 30 s before/after the current step) to tolerate clock skew.
 */
class TotpService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const DIGITS    = 6;
    public const PERIOD    = 30;
    public const ALGO      = 'sha1';

    public function __construct(private readonly string $issuer) {}

    /** Generate a fresh 160-bit base32 secret. */
    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes($bytes));
    }

    /**
     * Build the otpauth:// URI shown as a QR code by the client.
     *
     *   otpauth://totp/<issuer>:<account>?secret=<base32>&issuer=<issuer>
     *           &algorithm=SHA1&digits=6&period=30
     */
    public function provisioningUri(string $account, string $secret): string
    {
        $label = rawurlencode($this->issuer) . ':' . rawurlencode($account);
        $params = http_build_query([
            'secret'    => $secret,
            'issuer'    => $this->issuer,
            'algorithm' => mb_strtoupper(self::ALGO),
            'digits'    => self::DIGITS,
            'period'    => self::PERIOD,
        ]);
        return 'otpauth://totp/' . $label . '?' . $params;
    }

    /**
     * Verify a 6-digit code with ± `window` 30-second steps of tolerance.
     * Empty / non-numeric input is rejected without checking, so attackers
     * can't probe the throttle with junk.
     */
    public function verify(string $secret, string $code, int $window = 1): bool
    {
        return $this->matchedStep($secret, $code, $window) !== null;
    }

    /**
     * The time step this code belongs to, or null when it matches none in the
     * window. Callers that sign somebody in use it to accept each step once.
     */
    public function matchedStep(string $secret, string $code, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }

        $key = $this->base32Decode($secret);
        if ($key === '') {
            return null;
        }

        $now = $this->currentStep();

        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals($this->generateAt($key, $now + $i), $code)) {
                return $now + $i;
            }
        }
        return null;
    }

    /**
     * The code this secret produces right now.
     *
     * Public because enrolling a user programmatically — the browser suite's
     * fixture does exactly this — needs to answer its own challenge, and the
     * alternative was a second copy of the algorithm somewhere with no tests
     * on it.
     *
     * It grants nothing. Anyone holding the secret can already generate codes;
     * that is what a secret is. The capability is possession of the secret, and
     * this method requires it as an argument.
     */
    public function codeFor(string $secret): string
    {
        $key = $this->base32Decode($secret);
        if ($key === '') {
            throw new \InvalidArgumentException('totp_secret_undecodable');
        }

        return $this->generateAt($key, $this->currentStep());
    }

    /**
     * The 30-second step on the application clock. It was PHP's `time()`,
     * which nothing can move: once each step is accepted only once, a test of
     * "the next code works" has to reach the next step, and the alternative was
     * sleeping thirty seconds. In production the two clocks are the same.
     */
    private function currentStep(): int
    {
        return intdiv(now()->getTimestamp(), self::PERIOD);
    }

    /** Internal: produce the TOTP code for a given counter. */
    private function generateAt(string $key, int $counter): string
    {
        $binCounter = pack('N*', 0) . pack('N*', $counter); // 8-byte big-endian
        $hmac = hash_hmac(self::ALGO, $binCounter, $key, true);
        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
        $value = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);
        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function base32Encode(string $bytes): string
    {
        $out = '';
        $buf = 0;
        $bitsLeft = 0;
        foreach (str_split($bytes) as $byte) {
            $buf = ($buf << 8) | ord($byte);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $out .= self::ALPHABET[($buf >> $bitsLeft) & 0x1F];
            }
        }
        if ($bitsLeft > 0) {
            $out .= self::ALPHABET[($buf << (5 - $bitsLeft)) & 0x1F];
        }
        return $out;
    }

    private function base32Decode(string $b32): string
    {
        $b32 = mb_strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32) ?? '');
        if ($b32 === '') {
            return '';
        }

        $out = '';
        $buf = 0;
        $bitsLeft = 0;

        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos(self::ALPHABET, $b32[$i]);
            if ($idx === false) {
                throw new InvalidArgumentException('Invalid base32 character.');
            }
            $buf = ($buf << 5) | $idx;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $out .= chr(($buf >> $bitsLeft) & 0xFF);
            }
        }
        return $out;
    }
}
