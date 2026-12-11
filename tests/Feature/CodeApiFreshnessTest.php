<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\VerificationCodeExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Mailbox\FakeMailboxReader;
use Tests\TestCase;

/**
 * `fresh_within_seconds` on POST /api/starlink/latest-code — the sign-in
 * assist's guarantee that the code it types into Starlink belongs to THIS
 * sign-in.
 *
 * The scan used to return the newest verification email among the last five,
 * whenever it arrived. A code from the previous attempt, or from yesterday, was
 * an ordinary answer — which is how the account inventory met codes Starlink
 * rejected. Asked with a window, the scan skips anything older, and the answer
 * echoes the window so a client can tell it was applied.
 */
final class CodeApiFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-10-25 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]), ['*']);
    }

    public function test_the_window_reaches_the_scan_and_is_echoed(): void
    {
        $now = CarbonImmutable::parse(self::NOW, 'UTC')->getTimestamp();

        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', $now - 40)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '246810'));
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', [
            'alias_or_email'       => 'foo600@example.test',
            'source'               => 'extension',
            'fresh_within_seconds' => 40,
        ])
            ->assertOk()
            ->assertJson(['success' => true, 'code' => '246810', 'fresh_within_seconds' => 40]);

        // The request is archived like any other code request.
        $this->assertDatabaseHas('code_request_logs', [
            'email'  => 'foo600@example.test',
            'source' => 'extension',
            'status' => 'found',
        ]);
    }

    public function test_without_a_window_nothing_changes_and_the_echo_says_so(): void
    {
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '135790'));
        $this->app->instance(MailCodeService::class, $mock);

        $response = $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600'])
            ->assertOk()
            ->assertJson(['success' => true, 'code' => '135790']);

        $this->assertArrayHasKey('fresh_within_seconds', $response->json());
        $this->assertNull($response->json('fresh_within_seconds'));
    }

    /** @return array<string, array{mixed}> */
    public static function malformedWindows(): array
    {
        return [
            'zero'          => [0],
            'negative'      => [-5],
            'over the cap'  => [901],
            'a fraction'    => [1.5],
            'text'          => ['soon'],
            'with a unit'   => ['10s'],
        ];
    }

    /**
     * A window the server silently dropped would be the stale code it exists
     * to stop, so a malformed one is refused and the mailbox is never opened.
     */
    #[DataProvider('malformedWindows')]
    public function test_a_malformed_window_is_refused_and_the_mailbox_is_not_opened(mixed $window): void
    {
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600', 'fresh_within_seconds' => $window])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fresh_within_seconds']);
    }

    public function test_the_largest_window_is_accepted(): void
    {
        $mock = Mockery::mock(MailCodeService::class);
        $mock->shouldReceive('fetchLatest')->once()->andReturn(new CodeResult(status: CodeResult::STATUS_NOT_FOUND));
        $this->app->instance(MailCodeService::class, $mock);

        $this->postJson('/api/starlink/latest-code', ['alias_or_email' => 'm600', 'fresh_within_seconds' => 900])
            ->assertOk()
            ->assertJson(['status' => 'not_found', 'fresh_within_seconds' => 900]);
    }

    // ---- through the real scan -----------------------------------------------

    public function test_a_code_older_than_the_window_is_not_returned(): void
    {
        $reader = $this->mailbox([$this->codeEmail('111222', -120)]);

        $this->ask(30)->assertOk()->assertJson(['success' => false, 'status' => 'not_found', 'code' => null]);
        // Control: the same mailbox, asked without a window, still answers —
        // the refusal above is the window, not a broken fake.
        $this->ask(null)->assertOk()->assertJson(['success' => true, 'code' => '111222']);
        $this->assertContains('fetchSmartBody', $reader->calls);
    }

    public function test_the_fresh_code_wins_over_an_older_one_behind_it(): void
    {
        $this->mailbox([
            $this->codeEmail('111222', -300),
            $this->codeEmail('333444', -4),
            ['subject' => 'Weekly digest', 'from' => 'news@example.com', 'udate' => $this->at(-1), 'raw' => 'Order 999999'],
        ]);

        $this->ask(20)->assertOk()->assertJson(['success' => true, 'code' => '333444']);
    }

    public function test_a_newer_stale_code_is_skipped_rather_than_ending_the_scan(): void
    {
        // Two codes inside the scan, both too old: nothing is returned, and the
        // one fresh enough — had there been one — is the only possible answer.
        $this->mailbox([
            $this->codeEmail('555666', -400),
            $this->codeEmail('777888', -90),
        ]);

        $this->ask(60)->assertOk()->assertJson(['status' => 'not_found', 'code' => null]);
        $this->ask(100)->assertOk()->assertJson(['code' => '777888']);
    }

    public function test_a_message_without_an_arrival_time_is_not_trusted_inside_a_window(): void
    {
        $this->mailbox([
            ['subject' => 'Your Starlink verification code', 'from' => 'no-reply@starlink.com', 'udate' => null, 'raw' => 'Your code is 909090.'],
        ]);

        $this->ask(30)->assertOk()->assertJson(['status' => 'not_found', 'code' => null]);
        $this->ask(null)->assertOk()->assertJson(['code' => '909090']);
    }

    public function test_a_code_exactly_at_the_window_edge_is_fresh(): void
    {
        $this->mailbox([$this->codeEmail('121212', -30)]);

        $this->ask(30)->assertOk()->assertJson(['code' => '121212']);
        $this->ask(29)->assertOk()->assertJson(['code' => null]);
    }

    // ---- helpers ---------------------------------------------------------------

    private function ask(?int $window): \Illuminate\Testing\TestResponse
    {
        $body = ['alias_or_email' => 'foo600@example.test', 'source' => 'extension'];
        if ($window !== null) {
            $body['fresh_within_seconds'] = $window;
        }

        return $this->postJson('/api/starlink/latest-code', $body);
    }

    private function at(int $offsetSeconds): int
    {
        return CarbonImmutable::parse(self::NOW, 'UTC')->getTimestamp() + $offsetSeconds;
    }

    /** @return array{subject:string, from:string, udate:int, raw:string} */
    private function codeEmail(string $code, int $offsetSeconds): array
    {
        return [
            'subject' => 'Your Starlink verification code',
            'from'    => 'no-reply@starlink.com',
            'udate'   => $this->at($offsetSeconds),
            'raw'     => "Your code is {$code} and expires soon.",
        ];
    }

    /** @param list<array<string, mixed>> $messages oldest first */
    private function mailbox(array $messages): FakeMailboxReader
    {
        $reader = new FakeMailboxReader($messages);
        $this->app->bind(MailboxReaderContract::class, static fn (): MailboxReaderContract => $reader);
        $this->app->instance(MailCodeService::class, new MailCodeService(
            [
                'host' => 'imap.test', 'port' => 993, 'encryption' => 'ssl',
                'mailbox' => 'INBOX', 'fixed_password' => 'x',
                'open_timeout' => 5, 'read_timeout' => 5, 'scan_recent_count' => 5,
            ],
            new VerificationCodeExtractor([
                'sender_keywords'  => ['starlink'],
                'subject_keywords' => ['verification'],
                'code_pattern'     => '/\b(\d{6})\b/',
            ]),
            $this->app,
        ));

        return $reader;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
