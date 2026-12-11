<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Platform\Auth\Services\TotpService;
use PHPUnit\Framework\TestCase;

class TotpServiceTest extends TestCase
{
    private TotpService $totp;

    protected function setUp(): void
    {
        $this->totp = new TotpService('Internal Tools');
    }

    public function test_generated_secret_is_base32_and_long_enough(): void
    {
        $s = $this->totp->generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $s);
    }

    public function test_provisioning_uri_includes_required_params(): void
    {
        $uri = $this->totp->provisioningUri('alice@example.test', 'JBSWY3DPEHPK3PXP');
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret=JBSWY3DPEHPK3PXP', $uri);
        $this->assertStringContainsString('issuer=Internal+Tools', $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function test_verify_accepts_a_currently_valid_code(): void
    {
        // Generate a fresh secret and produce the current code via verify's
        // internal logic by trying every valid 6-digit input until one
        // passes — but cheaper: re-implement the RFC inline using the same
        // service so the test is end-to-end.
        $secret = $this->totp->generateSecret();
        $code = $this->codeForNow($secret);
        $this->assertTrue($this->totp->verify($secret, $code));
    }

    public function test_verify_rejects_wrong_code(): void
    {
        $secret = $this->totp->generateSecret();
        $this->assertFalse($this->totp->verify($secret, '000000'));
    }

    public function test_verify_rejects_non_numeric(): void
    {
        $secret = $this->totp->generateSecret();
        $this->assertFalse($this->totp->verify($secret, 'abcdef'));
        $this->assertFalse($this->totp->verify($secret, ''));
        $this->assertFalse($this->totp->verify($secret, '12'));
    }

    public function test_verify_window_tolerates_one_step_drift(): void
    {
        $secret = $this->totp->generateSecret();
        // Code generated for 30 seconds ago is still valid with default window=1.
        $code = $this->codeAt($secret, time() - 30);
        $this->assertTrue($this->totp->verify($secret, $code));

        // 90 seconds ago is too far — should fail.
        $old = $this->codeAt($secret, time() - 90);
        $this->assertFalse($this->totp->verify($secret, $old));
    }

    /** Mirror of TotpService internal generateAt — for test code generation. */
    private function codeForNow(string $secret): string
    {
        return $this->codeAt($secret, time());
    }

    private function codeAt(string $secret, int $timestamp): string
    {
        $key = $this->base32Decode($secret);
        $counter = (int) floor($timestamp / 30);
        $bin = pack('N*', 0) . pack('N*', $counter);
        $hmac = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
        $value = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function base32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32) ?? '');
        $out = '';
        $buf = 0;
        $bitsLeft = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos($alphabet, $b32[$i]);
            if ($idx === false) {
                continue;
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
