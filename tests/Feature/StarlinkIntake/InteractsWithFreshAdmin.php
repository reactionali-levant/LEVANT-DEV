<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;

/**
 * Authenticates the test session as an enrolled, 2FA-fresh admin/employee —
 * the only way to pass (auth + 2fa.verified + admin + 2fa.fresh:15) on the
 * platform admin routes. Mirrors the helper duplicated across the existing
 * admin feature tests, kept here once for the intake admin tests.
 */
trait InteractsWithFreshAdmin
{
    private function freshAdmin(string $email = 'admin@example.test'): User
    {
        return $this->loginFresh($email, User::ROLE_ADMIN, true);
    }

    private function freshEmployee(string $email = 'emp@example.test'): User
    {
        return $this->loginFresh($email, User::ROLE_EMPLOYEE, false);
    }

    private function loginFresh(string $email, string $role, bool $isAdmin): User
    {
        $user = User::factory()->create([
            'email'    => $email,
            'role'     => $role,
            'is_admin' => $isAdmin,
            'password' => 'CorrectHorse99',
        ]);

        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = ''; $buf = 0; $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos($alphabet, $b32[$i]);
            $buf = ($buf << 5) | $idx;
            $bits += 5;
            if ($bits >= 8) { $bits -= 8; $out .= chr(($buf >> $bits) & 0xFF); }
        }
        $counter = (int) floor(time() / 30);
        $bin = pack('N*', 0) . pack('N*', $counter);
        $h = hash_hmac('sha1', $bin, $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
