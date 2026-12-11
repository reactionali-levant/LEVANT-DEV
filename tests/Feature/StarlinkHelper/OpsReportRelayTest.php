<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The bot token stops travelling to employees' laptops.
 *
 * `levant-ops-report` posted straight to
 * `api.telegram.org/bot<TOKEN>/sendMessage`, with the token written into
 * `content.js` — a file every employee unzips onto their own disk. Anyone who
 * opened the folder could post to the group as that bot — an exposure accepted
 * only until this relay existed (.claude/rules/chrome-extension.md).
 *
 * The replacement gives the extension an endpoint instead of a credential, and
 * the two properties that makes possible are the ones tested hardest here:
 * **the caller cannot choose the destination**, and **the report body is never
 * copied into the audit trail**.
 */
final class OpsReportRelayTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/starlink/operations/report';

    private const CHAT = '-1001234567890';

    private User $operator;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The limiter is keyed by user id, and the cache outlives the database.
         *
         * `RefreshDatabase` restarts ids at 1 every test, so a test that
         * exhausts `starlink-ops:1` leaves the NEXT test's fresh user holding
         * the same exhausted key — which shows up as an unrelated 429 in a
         * different file entirely. That is exactly what a full-suite run
         * produced before this line existed.
         */
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        config([
            'starlink_helper.ops_report.bot_token' => '111111:AAtest-token-value-that-is-long-enough',
            'starlink_helper.ops_report.chat_id' => self::CHAT,
            'starlink_helper.ops_report.thread_id' => '77',
            'starlink_helper.ops_report.max_length' => 3900,
        ]);

        $this->operator = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->operator->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();
        $this->token = $this->operator->createToken('t', [
            PairingService::TOKEN_ABILITY,
            PairingService::OPERATIONS_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    public function test_unauthenticated_is_refused(): void
    {
        $this->postJson(self::URL, ['message' => 'x'])->assertStatus(401);
    }

    public function test_a_report_is_delivered_to_the_configured_destination(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 4242]])]);

        $this->send('التقرير اليومي')->assertOk()->assertJsonPath('message_id', 4242);

        Http::assertSent(function ($request): bool {
            $this->assertSame(self::CHAT, $request['chat_id'], 'the configured chat was not used');
            $this->assertSame('77', $request['message_thread_id']);
            $this->assertSame('التقرير اليومي', $request['text']);

            return true;
        });
    }

    public function test_the_client_cannot_choose_the_destination(): void
    {
        /*
         * The authority the server-side move exists to take away. A caller able
         * to name a chat could post company operations into any chat this bot
         * can reach — so the parameters are refused outright rather than
         * quietly dropped, and no request is made at all.
         */
        Http::fake();

        foreach (['chat_id', 'thread_id', 'message_thread_id', 'bot_token', 'destination'] as $key) {
            $this->withToken($this->token)
                ->postJson(self::URL, ['message' => 'x', $key => 'anything'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'destination_not_client_selectable');
        }

        Http::assertNothingSent();
    }

    /**
     * The Extension rule reaches the report too.
     *
     * This asserted that a report naming an account outside the operator's
     * website scope was refused before sending. Under the owner's 2026-09-26
     * rule `starlink-operations.use` covers every account through the
     * Extension, so the report attributes itself to the account and goes. The
     * response still carries no account data — only that it was sent.
     */
    public function test_an_account_outside_the_website_scope_is_reported_and_nothing_about_it_is_returned(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]], 200)]);
        $scoped = StarlinkAccount::createWithNumber(['account_number' => '4242']);
        $scoped->forceFill(['serial_number' => '4PBA00004242', 'account_name' => 'SECRET NAME'])->saveQuietly();

        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', 'starlink-accounts.view.all')
            ->delete();

        $response = $this->withToken($this->token)
            ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => '4PBA00004242'])
            ->assertOk()
            ->assertJsonPath('outcome', 'sent');

        $this->assertSame(['outcome', 'message_id'], array_keys($response->json()));
        $this->assertSame(
            (int) $scoped->id,
            (int) AuditEvent::query()->where('action', 'ops_report.sent')->sole()->metadata['account_id'],
        );
    }

    /**
     * The DEVICE identifier resolves; the provider's ACC does not.
     *
     * This test asserted the opposite — that a report naming
     * `ACC-8424247-23264-13` matched once `acc_number` was stored — and that
     * rule has been withdrawn. A device can be TRANSFERRED and its
     * `accountReferenceId` changes when it is, so ACC identified an account
     * only until the device moved.
     *
     * What survives is the shape of the finding, which is the useful part: the
     * refusal is about DATA, not permissions. The actor holds `view.all` and
     * can see the account perfectly well; the row simply does not carry the
     * identifier that was sent. Red and green on data, permissions constant.
     */
    public function test_the_device_identifier_matches_only_when_it_is_stored(): void
    {
        Http::fake();

        $account = StarlinkAccount::createWithNumber(['account_number' => '1036']);
        $dish = '4PBA068083778CT';

        $this->assertTrue(
            app(PlatformPermissionService::class)
                ->allows($this->operator->fresh(), PlatformPermissionService::ACCOUNTS_VIEW_ALL),
        );

        $this->withToken($this->token)
            ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => $dish])
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');
        Http::assertNothingSent();

        // The only change: the estate now records the device's serial.
        $account->forceFill(['serial_number' => $dish])->saveQuietly();

        $this->withToken($this->token)
            ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => $dish])
            ->assertOk()
            ->assertJsonPath('outcome', 'sent');
    }

    /**
     * A transferred device still reports against its own account.
     *
     * The account carries `ACC-OLD`; the provider now reports `ACC-NEW` for the
     * same dish. Sending both proves ACC is carried and ignored.
     */
    public function test_a_transferred_device_still_reports_against_its_account(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 11]])]);

        $account = StarlinkAccount::createWithNumber(['account_number' => '1036']);
        $account->forceFill([
            'serial_number' => '4PBA068083778CT',
            'acc_number' => 'ACC-OLD-1111111-11111-11',
        ])->saveQuietly();

        $this->withToken($this->token)->postJson(self::URL, [
            'message' => 'x',
            'dish_serial_number' => '4PBA068083778CT',
            'account_reference_id' => 'ACC-NEW-2222222-22222-22',
        ])->assertOk();

        $event = AuditEvent::query()->where('action', 'ops_report.sent')->firstOrFail();
        $this->assertSame($account->id, $event->metadata['account_id']);

        // Reporting never rewrites provider metadata.
        $this->assertSame('ACC-OLD-1111111-11111-11', $account->fresh()->acc_number);
    }

    /** Contradictory identifiers are named, not ranked — and nothing is sent. */
    public function test_contradictory_identifiers_refuse_the_report(): void
    {
        Http::fake();

        $serialAccount = StarlinkAccount::createWithNumber(['account_number' => '1036']);
        $serialAccount->forceFill(['serial_number' => '4PBA068083778CT'])->saveQuietly();

        $kitAccount = StarlinkAccount::createWithNumber(['account_number' => '2048']);
        $kitAccount->forceFill(['kit_number' => 'KIT406770602WWC'])->saveQuietly();

        $this->withToken($this->token)->postJson(self::URL, [
            'message' => 'x',
            'dish_serial_number' => '4PBA068083778CT',
            'kit_number' => 'KIT406770602WWC',
        ])->assertStatus(409)->assertJsonPath('code', 'identity_conflict');

        Http::assertNothingSent();
    }

    /**
     * Admin and employee get the identical answer, both ways.
     *
     * The incident was reported as "employees still get it", which invites a
     * scope explanation. Both roles are seeded `starlink-accounts.view.all`, so
     * on the same account they behave the same — and a difference would mean
     * the cause is somewhere this investigation had not looked.
     */
    public function test_admin_and_employee_are_answered_identically(): void
    {
        Http::fake();

        $account = StarlinkAccount::createWithNumber(['account_number' => '2048']);
        $dish = '4PBA111111111AA';

        $tokenFor = function (string $role): string {
            $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN]);
            $user->forceFill(['role' => $role])->saveQuietly();
            RateLimiter::clear('starlink-ops:'.$user->id);

            return $user->createToken('t', [
                PairingService::TOKEN_ABILITY,
                PairingService::OPERATIONS_ABILITY,
            ], now()->addDay())->plainTextToken;
        };

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $role) {
            $this->withToken($tokenFor($role))
                ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => $dish])
                ->assertStatus(404)
                ->assertJsonPath('code', 'account_not_matched');
        }

        $account->forceFill(['serial_number' => $dish])->saveQuietly();

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $role) {
            $this->withToken($tokenFor($role))
                ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => $dish])
                ->assertOk();
        }
    }

    /**
     * A report naming a device the estate does not hold is refused, even while
     * another account is perfectly valid.
     *
     * The server half of the extension defect: `sendReport` used to name the
     * login's first account. Where two accounts exist and only the open one is
     * in the estate, naming the other is a refusal — so a correct billing run
     * still ended in the scope-sounding Arabic refusal.
     */
    public function test_naming_another_device_is_refused_even_when_one_is_valid(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5]])]);

        $open = StarlinkAccount::createWithNumber(['account_number' => '3001']);
        $open->forceFill(['serial_number' => '4PBA00030001'])->saveQuietly();

        $this->withToken($this->token)
            ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => '4PBA00099999'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');
        Http::assertNothingSent();

        // The control: the device actually on screen is accepted.
        $this->withToken($this->token)
            ->postJson(self::URL, ['message' => 'x', 'dish_serial_number' => '4PBA00030001'])
            ->assertOk();
    }

    public function test_an_oversize_report_is_refused_rather_than_truncated(): void
    {
        /*
         * Half an operations report reads exactly like a whole one, and nobody
         * reading it in a chat would know which half was missing.
         */
        Http::fake();

        $this->send(str_repeat('ا', 3901))
            ->assertStatus(422)
            ->assertJsonPath('code', 'ops_report_too_long');

        Http::assertNothingSent();
    }

    public function test_an_empty_report_is_refused(): void
    {
        Http::fake();

        $this->send('')->assertStatus(422)->assertJsonPath('code', 'validation_error');

        Http::assertNothingSent();
    }

    public function test_a_telegram_failure_maps_to_a_stable_code(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 400)]);

        $this->send('تقرير')
            ->assertStatus(502)
            ->assertJsonPath('code', 'ops_report_delivery_failed');
    }

    /**
     * The token leaked through the MESSAGE, not only the exception's string
     * form: a Guzzle connection failure ends with the request URL, and Guzzle
     * redacts user-info only — `/bot<TOKEN>/` sails through. The simulated
     * failure below is that exact shape, plus a second, rotated token that only
     * the shape rule can catch.
     */
    public function test_a_connection_failure_never_logs_the_bot_token(): void
    {
        $secret = '111111:AAtest-token-value-that-is-long-enough';
        $rotated = '222222:BBrotated-token-the-client-does-not-hold';
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 10001 milliseconds '
            .'(see https://curl.haxx.se/libcurl/c/libcurl-errors.html) '
            ."for https://api.telegram.org/bot{$secret}/sendMessage via https://proxy.test/bot{$rotated}/sendMessage",
        ));
        Log::spy();

        $this->send('تقرير فيه 4PBA059189104K8')
            ->assertStatus(502)
            ->assertJsonPath('code', 'ops_report_delivery_failed');

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($secret, $rotated): bool {
            if ($message !== 'starlink.ops_report.exception') {
                return false;
            }
            $logged = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return ! str_contains($logged, $secret)
                && ! str_contains($logged, $rotated)
                && ! str_contains($logged, 'AAtest-token')
                && ! str_contains($logged, '/bot111111')
                // No report body rides along either.
                && ! str_contains($logged, '4PBA059189104K8')
                // …and it is still worth reading at 2am.
                && ($context['category'] ?? null) === 'ConnectionException'
                && str_contains($logged, 'cURL error 28')
                && str_contains($logged, 'api.telegram.org/bot[redacted]/sendMessage');
        })->once();
    }

    public function test_a_missing_configuration_is_named_distinctly(): void
    {
        // "Nobody set the token" and "Telegram rejected us" need different
        // actions; collapsing them would have an operator retrying a send that
        // cannot work.
        config(['starlink_helper.ops_report.bot_token' => '']);
        Http::fake();

        $this->send('تقرير')
            ->assertStatus(502)
            ->assertJsonPath('code', 'ops_report_not_configured');

        Http::assertNothingSent();
    }

    public function test_success_is_audited_without_the_report_body(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
        $account = StarlinkAccount::createWithNumber(['account_number' => '1036']);
        $account->forceFill(['serial_number' => '4PBA00001036'])->saveQuietly();
        $body = 'تقرير سري يحتوي على حالة مالية';

        $this->withToken($this->token)
            ->postJson(self::URL, ['message' => $body, 'dish_serial_number' => '4PBA00001036'])
            ->assertOk();

        $event = AuditEvent::query()->where('action', 'ops_report.sent')->firstOrFail();

        $this->assertSame($this->operator->id, $event->actor_user_id);
        $this->assertSame($account->id, $event->metadata['account_id']);
        $this->assertSame('1036', $event->metadata['account_number']);
        $this->assertSame(mb_strlen($body), $event->metadata['message_length']);
        $this->assertSame(hash('sha256', $body), $event->metadata['message_sha256']);
        $this->assertSame(7, $event->metadata['telegram_message_id']);

        // The two things that must never be there.
        $raw = (string) json_encode($event->metadata, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($body, $raw);
        $this->assertStringNotContainsString('111111:AA', $raw);
    }

    public function test_a_failure_is_audited_too(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 500)]);

        $this->send('تقرير')->assertStatus(502);

        $event = AuditEvent::query()->where('action', 'ops_report.failed')->firstOrFail();
        $this->assertSame('ops_report_delivery_failed', $event->metadata['reason']);
    }

    public function test_the_relay_is_rate_limited(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $limit = max((int) config('starlink_helper.ops_report.per_minute', 6) * 5, 20);
        $last = null;
        for ($i = 0; $i <= $limit; $i++) {
            $last = $this->send('تقرير '.$i);
        }

        $this->assertSame(429, $last?->status(), 'the operations bridge is not rate limited');
    }

    private function send(string $message): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::URL, ['message' => $message]);
    }
}
