<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * A TOTP code signs somebody in once.
 *
 * Codes are accepted for ±1 thirty-second step, and nothing remembered which
 * step had been used, so the same six digits worked again for up to ninety
 * seconds — a code read over a shoulder or phished in real time was a second
 * login. RFC 6238 § 5.2: accept each step once, never an older one. The same
 * shape held for recovery codes, whose select-then-save let two concurrent
 * requests spend one code twice; that is now one conditional UPDATE.
 *
 * Confirming setup spends its step too. It used to record none, so the code
 * typed on the enrolment screen then passed the challenge for the rest of its
 * window. Every test that needs a second code therefore moves to the next
 * step; reusing the enrolment step is exactly what must fail.
 */
final class TotpReplayTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private User $user;

    private string $secret;

    private string $enrolmentCode;

    private int $enrolmentStep;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->user = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'password' => 'CorrectHorse99']);
        $twoFactor = app(TwoFactorService::class);
        $this->secret = $twoFactor->beginSetup($this->user)['secret'];
        $this->enrolmentCode = $this->totpCodeFor($this->secret);
        $this->enrolmentStep = intdiv(now()->getTimestamp(), TotpService::PERIOD);

        $codes = $twoFactor->confirmSetup($this->user, $this->enrolmentCode);

        $this->assertCount(TwoFactorService::RECOVERY_CODE_COUNT, (array) $codes, 'control: a fresh code confirms setup');
    }

    public function test_confirming_setup_spends_its_step(): void
    {
        $this->assertSame($this->enrolmentStep, $this->lastStep());
        $this->assertFalse(
            app(TwoFactorService::class)->verifyTotp($this->user, $this->enrolmentCode),
            'the enrolment code does not sign in again',
        );
    }

    public function test_the_enrolment_code_cannot_pass_the_challenge_but_the_next_step_can(): void
    {
        $this->challengeSession()
            ->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => $this->enrolmentCode])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_code');

        $this->travel(TotpService::PERIOD)->seconds();

        $this->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => $this->totpCodeFor($this->secret)])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame($this->enrolmentStep + 1, $this->lastStep());
    }

    public function test_a_second_confirmation_with_the_same_code_mints_nothing(): void
    {
        $this->assertNull(app(TwoFactorService::class)->confirmSetup($this->user, $this->enrolmentCode));
    }

    public function test_a_code_signs_in_once(): void
    {
        $this->travel(TotpService::PERIOD)->seconds();
        $twoFactor = app(TwoFactorService::class);
        $code = $this->totpCodeFor($this->secret);

        $this->assertTrue($twoFactor->verifyTotp($this->user, $code), 'control: a fresh code works');
        $this->assertFalse($twoFactor->verifyTotp($this->user, $code), 'the same code again');
    }

    public function test_a_code_older_than_the_last_accepted_step_is_refused(): void
    {
        $this->travel(TotpService::PERIOD)->seconds();
        UserTwoFactor::query()->where('user_id', $this->user->id)->update(['last_totp_step' => $this->enrolmentStep + 2]);

        $this->assertFalse(app(TwoFactorService::class)->verifyTotp($this->user, $this->totpCodeFor($this->secret)));
    }

    public function test_a_later_step_is_accepted_after_an_earlier_one(): void
    {
        $this->travel(TotpService::PERIOD * 3)->seconds();
        $now = intdiv(now()->getTimestamp(), TotpService::PERIOD);

        $this->assertTrue(app(TwoFactorService::class)->verifyTotp($this->user, $this->totpCodeFor($this->secret)));
        $this->assertSame($now, $this->lastStep(), 'the accepted step is remembered');
    }

    public function test_the_challenge_endpoint_refuses_a_replayed_code(): void
    {
        $this->travel(TotpService::PERIOD)->seconds();
        $code = $this->totpCodeFor($this->secret);
        $this->assertTrue(app(TwoFactorService::class)->verifyTotp($this->user, $code));

        $this->challengeSession()
            ->postJson('/api/platform/2fa/challenge', ['type' => 'totp', 'code' => $code])
            ->assertStatus(422);
    }

    public function test_a_recovery_code_is_spent_once(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $codes = $twoFactor->regenerateRecoveryCodes($this->user);

        $this->assertTrue($twoFactor->verifyRecoveryCode($this->user, $codes[0]));
        $this->assertFalse($twoFactor->verifyRecoveryCode($this->user, $codes[0]));
        $this->assertTrue($twoFactor->verifyRecoveryCode($this->user, $codes[1]), 'control: another code still works');
    }

    /** A fresh login that stopped at the challenge — a second browser, not the one that enrolled. */
    private function challengeSession(): static
    {
        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->postJson('/api/platform/login', ['email' => $this->user->email, 'password' => 'CorrectHorse99'])
            ->assertOk()
            ->assertJsonPath('next', 'challenge_2fa');

        return $this;
    }

    private function lastStep(): ?int
    {
        $step = UserTwoFactor::query()->where('user_id', $this->user->id)->value('last_totp_step');

        return $step === null ? null : (int) $step;
    }
}
