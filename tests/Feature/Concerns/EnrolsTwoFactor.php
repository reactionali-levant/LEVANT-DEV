<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;

/**
 * A session that `2fa.verified` actually accepts.
 *
 * The middleware wants two separate things — a CONFIRMED enrolment row and the
 * session key — and it answers 403 for the first and 403 for the second. A test
 * that sets only the session key gets `2fa_setup_required`, which is
 * indistinguishable from a permission check refusing, so every authorization
 * assertion in that file passes without ever reaching the code it names.
 *
 * The TOTP generator is here rather than copied a fourth time; two existing
 * files still carry their own and are left alone deliberately, since rewriting
 * passing tests is not this change's business.
 */
trait EnrolsTwoFactor
{
    /** @var array<int,true> */
    private array $twoFactorEnrolled = [];

    protected function signInVerified(User $user): void
    {
        if (! isset($this->twoFactorEnrolled[$user->id])) {
            $service = app(TwoFactorService::class);
            $payload = $service->beginSetup($user);
            $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
            $this->twoFactorEnrolled[$user->id] = true;
        }

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    protected function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }

        // The application clock, as `TotpService` reads it: a test that froze
        // or moved time must get the code the server expects at that time.
        $counter = intdiv(now()->getTimestamp(), 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1000000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
