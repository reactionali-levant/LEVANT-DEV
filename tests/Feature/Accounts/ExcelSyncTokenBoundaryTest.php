<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * The authentication boundary itself, with real tokens.
 *
 * ## Why not Sanctum::actingAs here
 *
 * `Sanctum::actingAs()` fabricates a `TransientToken` whose `can()` answers
 * true to everything. That is fine for testing what a route DOES once you are
 * through the door, and useless for testing the door: every one of these cases
 * would pass. So each test below mints a real `PersonalAccessToken` with
 * `createToken()` and sends its plaintext in an `Authorization: Bearer` header,
 * which is what the workbook actually sends.
 *
 * ## The invariant
 *
 *     workbook bearer token with the ability  ->  may sync
 *     anything else, including a logged-in browser session  ->  may not
 *
 * The second half is not theoretical. `RequireTokenAbility` has a branch that
 * accepts an already-resolved user and asks `tokenCan()`, added for
 * `Sanctum::actingAs()` — and a cookie-session request IS an already-resolved
 * user whose `TransientToken` says yes to every ability. On the Starlink
 * module that branch is harmless (those routes are bearer-only in practice);
 * here it would have meant any signed-in employee could POST account writes
 * that bypass the fresh-2FA gate every other account write carries. The Excel
 * route therefore asks for the strict form of the middleware, and this file is
 * what proves it.
 */
final class ExcelSyncTokenBoundaryTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private const URL = '/api/accounts/excel-sync/rows';

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    // ---- 1. no auth ------------------------------------------------------------

    public function test_a_request_with_no_credential_is_refused(): void
    {
        $this->postJson(self::URL, $this->body())
            ->assertStatus(401)->assertJsonPath('code', 'token_missing');
    }

    public function test_a_bearer_token_that_does_not_exist_is_refused(): void
    {
        $this->withToken('1|totallyMadeUpTokenValue')
            ->postJson(self::URL, $this->body())
            ->assertStatus(401)->assertJsonPath('code', 'token_missing');
    }

    // ---- 2. the real thing -----------------------------------------------------

    public function test_a_real_bearer_token_with_the_ability_is_accepted(): void
    {
        $this->account('109');
        $token = $this->tokenFor($this->operator(), [ExcelAccountSyncService::ABILITY]);

        $this->withToken($token)
            ->postJson(self::URL, $this->body())
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('results.0.status', 'synced');
    }

    // ---- 3. wrong ability ------------------------------------------------------

    public function test_a_real_token_without_the_excel_ability_is_refused(): void
    {
        // The Chrome extension's own credential. It authenticates perfectly and
        // must still be refused here.
        $token = $this->tokenFor($this->operator(), ['module.starlink.code.request']);

        $this->withToken($token)
            ->postJson(self::URL, $this->body())
            ->assertStatus(403)->assertJsonPath('code', 'token_legacy');
    }

    // ---- 4. session only -------------------------------------------------------

    public function test_a_signed_in_browser_session_cannot_reach_the_sync(): void
    {
        /*
         * The case this whole file exists for.
         *
         * A logged-in user with no bearer token must be refused. If they were
         * not, the Excel route would be a way for any signed-in employee to
         * write account data without the fresh second factor every other
         * account write demands — the exact weakening this boundary was built
         * to avoid.
         */
        $this->account('109');

        $this->assertContains(
            $this->actingAs($this->operator())->postJson(self::URL, $this->body())->getStatusCode(),
            [401, 403],
            'a signed-in session reached the Excel sync',
        );

        $this->assertNull(
            StarlinkAccount::query()->where('account_number', '109')->value('account_name'),
            'a session-only request wrote account data',
        );
    }

    public function test_a_sanctum_stateful_session_cannot_reach_the_sync(): void
    {
        /*
         * The faithful shape of a browser session, and the one that mattered.
         *
         * The SPA authenticates through Sanctum's stateful guard, which
         * attaches a `TransientToken` — and `TransientToken::can()` answers
         * TRUE to every ability. `Sanctum::actingAs()` produces exactly that,
         * so this is the real cookie-session request, not an approximation.
         *
         * Under the middleware's already-resolved-user branch this passed:
         * `tokenCan()` said yes because the transient token says yes to
         * everything, and any signed-in employee could have written account
         * data through a route that carries no fresh-2FA gate. The strict form
         * of the middleware refuses it because there is no bearer token at all.
         */
        $this->account('109');

        $this->assertContains(
            Sanctum::actingAs($this->operator(), ['*'])
                ? $this->postJson(self::URL, $this->body())->getStatusCode()
                : 0,
            [401, 403],
            'a Sanctum stateful session reached the Excel sync',
        );

        $this->assertNull(
            StarlinkAccount::query()->where('account_number', '109')->value('account_name'),
            'a stateful session wrote account data',
        );
    }

    // ---- 5, 6, 7. revoked, expired, disabled -----------------------------------

    public function test_a_revoked_token_is_refused(): void
    {
        $user = $this->operator();
        $token = $this->tokenFor($user, [ExcelAccountSyncService::ABILITY]);
        $user->tokens()->delete();

        $this->withToken($token)
            ->postJson(self::URL, $this->body())
            ->assertStatus(401)->assertJsonPath('code', 'token_missing');
    }

    public function test_an_expired_token_is_refused(): void
    {
        $user = $this->operator();
        $plain = $user->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->subMinute());

        $this->withToken($plain->plainTextToken)
            ->postJson(self::URL, $this->body())
            ->assertStatus(401)->assertJsonPath('code', 'token_expired');
    }

    public function test_a_token_whose_owner_is_disabled_is_refused(): void
    {
        // Disabling somebody has to stop their workbook too, not only their
        // browser.
        $user = $this->operator();
        $token = $this->tokenFor($user, [ExcelAccountSyncService::ABILITY]);
        $user->forceFill(['disabled_at' => now()])->save();
        $this->account('109');

        // Refused at the token gate since RequireTokenAbility checks the
        // owner (401 account_disabled); the service's own disabled check stays
        // behind it as defence in depth.
        $this->withToken($token)
            ->postJson(self::URL, $this->body())
            ->assertStatus(401)->assertJsonPath('code', 'account_disabled');

        $this->assertNull(StarlinkAccount::query()->where('account_number', '109')->value('account_name'));
    }

    // ---- 8. the blast radius ---------------------------------------------------

    public function test_a_valid_excel_token_reaches_no_other_account_route(): void
    {
        $token = $this->tokenFor($this->operator(), [ExcelAccountSyncService::ABILITY]);
        $account = $this->account('109');

        $reads = [
            '/api/accounts/starlink-accounts',
            '/api/accounts/starlink-accounts/'.$account->id,
            '/api/accounts/starlink-accounts/filters',
            '/api/accounts/starlink-accounts-export',
            '/api/accounts/master-data/admin/classifications',
            '/api/accounts/activation-data-entry',
        ];
        foreach ($reads as $url) {
            $this->assertContains(
                $this->withToken($token)->getJson($url)->getStatusCode(),
                [401, 403],
                "an Excel token reached {$url}",
            );
        }

        // And the writes, which is where it would actually hurt.
        $this->assertContains(
            $this->withToken($token)->patchJson('/api/accounts/starlink-accounts/'.$account->id, [
                'account_name' => 'عبر الباب الخطأ',
            ])->getStatusCode(),
            [401, 403],
        );
        $this->assertContains(
            $this->withToken($token)->deleteJson('/api/accounts/starlink-accounts/'.$account->id)->getStatusCode(),
            [401, 403],
        );

        $this->assertNotNull($account->fresh(), 'an Excel token deleted an account');
        $this->assertNull($account->fresh()->account_name);
    }

    // ---- 9. still scoped -------------------------------------------------------

    public function test_a_real_token_is_still_bound_by_the_scope_of_its_owner(): void
    {
        // The ability opens the door; it does not widen what is behind it.
        $other = Classification::create(['name' => 'شركة الفرات']);
        $theirs = StarlinkAccount::createWithNumber(['account_number' => '777']);
        $theirs->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $other->id,
            'account_name' => 'ملك غيرنا',
        ])->saveQuietly();

        $owner = $this->operator();
        // The shipped roles carry `starlink-accounts.view.all`, so without this
        // the actor sees the whole table and the scope branch is never reached.
        $this->withdrawGlobalAccountVisibility($owner);
        $token = $this->tokenFor($owner, [ExcelAccountSyncService::ABILITY]);

        $this->withToken($token)
            ->postJson(self::URL, ['rows' => [['account_number' => '777', 'account_name' => 'اختراق']]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'account_outside_scope');

        $this->assertSame('ملك غيرنا', $theirs->fresh()->account_name);
    }

    // ---- helpers ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function body(): array
    {
        return ['rows' => [['row' => 3, 'account_number' => '109', 'account_name' => 'اسم']]];
    }

    /** @param list<string> $abilities */
    private function tokenFor(User $user, array $abilities): string
    {
        return $user->createToken('excel-sync', $abilities, now()->addDay())->plainTextToken;
    }

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function operator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }
}
