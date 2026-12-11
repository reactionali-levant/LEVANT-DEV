<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The outbound client's failure behaviour.
 *
 * The Levant Link bot set no timeouts at all, and a Telegram outage that
 * accepted the connection but never answered held a worker for the full
 * 30-second default on every message. These tests pin the replacement: both
 * timeouts applied, retries only for transport trouble, and never a token in a
 * log line.
 */
final class LookupTelegramClientTest extends TestCase
{
    private const TOKEN = '1234567:FAKE-TOKEN-FOR-TESTS-ONLY';

    public function test_both_timeouts_are_applied_to_every_request(): void
    {
        $factory = new RecordingHttpFactory;
        // The fake goes on this factory instance, not the facade's: the client
        // is handed this one, so this is the one that must not reach the network.
        $factory->fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

        $result = $this->clientWithFactory($factory, ['connect_timeout' => 2, 'request_timeout' => 4])
            ->sendMessage('700100', 'hi');

        $this->assertTrue($result->ok);
        // Two separate limits: one bounds "cannot reach Telegram", the other
        // bounds "Telegram accepted the connection and then went quiet". The
        // second is the one that held Levant Link's workers for 30 seconds.
        $this->assertSame([2], $factory->connectTimeouts);
        $this->assertSame([4], $factory->requestTimeouts);
    }

    public function test_a_successful_send_reports_the_message_id(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

        $result = $this->client()->sendMessage('700100', 'hi');

        $this->assertTrue($result->ok);
        $this->assertSame(42, $result->messageId);
        $this->assertSame(1, $result->attempts);
    }

    public function test_a_connection_failure_is_uncertain_and_retried_once(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $result = $this->client(['retry_attempts' => 1, 'retry_delay_ms' => 0])->sendMessage('700100', 'hi');

        $this->assertFalse($result->ok);
        $this->assertTrue($result->uncertain);
        $this->assertSame('transport_uncertain', $result->errorCode);
        // Retried, then given up on — not retried for ever.
        $this->assertSame(2, $result->attempts);
    }

    public function test_retries_are_bounded_by_configuration(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $result = $this->client(['retry_attempts' => 0])->sendMessage('700100', 'hi');

        $this->assertSame(1, $result->attempts, 'retry_attempts=0 must mean a single attempt');
    }

    public function test_a_permanent_telegram_error_is_not_retried(): void
    {
        Http::fake(['*' => Http::response([
            'ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found',
        ], 400)]);

        $result = $this->client(['retry_attempts' => 3, 'retry_delay_ms' => 0])->sendMessage('700100', 'hi');

        $this->assertFalse($result->ok);
        $this->assertFalse($result->uncertain);
        $this->assertSame('400', $result->errorCode);
        // Resending a rejected request just repeats the mistake.
        $this->assertSame(1, $result->attempts);
    }

    public function test_a_rate_limit_from_telegram_is_retried(): void
    {
        Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 429], 429)]);

        $result = $this->client(['retry_attempts' => 1, 'retry_delay_ms' => 0])->sendMessage('700100', 'hi');

        $this->assertTrue($result->uncertain);
        $this->assertSame(2, $result->attempts);
    }

    public function test_a_server_error_from_telegram_is_retried(): void
    {
        Http::fake(['*' => Http::response(['ok' => false], 503)]);

        $result = $this->client(['retry_attempts' => 1, 'retry_delay_ms' => 0])->sendMessage('700100', 'hi');

        $this->assertTrue($result->uncertain);
        $this->assertSame(2, $result->attempts);
    }

    public function test_a_missing_token_fails_without_a_request(): void
    {
        Http::fake();

        $result = $this->client([], token: '')->sendMessage('700100', 'hi');

        $this->assertFalse($result->ok);
        $this->assertSame('missing_token', $result->errorCode);
        Http::assertNothingSent();
    }

    public function test_the_token_never_reaches_a_log_line(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        // An exception whose message quotes the request URL — which carries the
        // token — is exactly how a token leaks into a log.
        Http::fake(fn () => throw new \RuntimeException(
            'cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage',
        ));

        $this->client()->sendMessage('700100', 'hi');

        $this->assertNotEmpty($logged, 'the failure was not logged at all');
        foreach ($logged as $line) {
            $this->assertStringNotContainsString(self::TOKEN, $line);
            $this->assertStringNotContainsString('FAKE-TOKEN', $line);
        }
    }

    public function test_a_thrown_exception_never_escapes_the_client(): void
    {
        Http::fake(fn () => throw new \RuntimeException('anything at all'));

        // Escaping here would fail the webhook, and a failed webhook is a
        // Telegram retry.
        $result = $this->client()->sendMessage('700100', 'hi');

        $this->assertFalse($result->ok);
        $this->assertSame('application_exception', $result->errorCode);
    }

    public function test_an_oversized_error_description_is_truncated(): void
    {
        Http::fake(['*' => Http::response([
            'ok' => false, 'error_code' => 400, 'description' => str_repeat('x', 5000),
        ], 400)]);

        $result = $this->client()->sendMessage('700100', 'hi');

        $this->assertNotNull($result->errorDescription);
        $this->assertLessThanOrEqual(200, mb_strlen($result->errorDescription));
    }

    /** @param array<string,mixed> $http */
    private function client(array $http = [], string $token = self::TOKEN): LookupTelegramClient
    {
        return new LookupTelegramClient(
            $this->app->make(HttpFactory::class),
            $this->config($http, $token),
        );
    }

    /** @param array<string,mixed> $http */
    private function clientWithFactory(HttpFactory $factory, array $http = []): LookupTelegramClient
    {
        return new LookupTelegramClient($factory, $this->config($http, self::TOKEN));
    }

    /**
     * @param  array<string,mixed>  $http
     * @return array<string,mixed>
     */
    private function config(array $http, string $token): array
    {
        return [
            'api_base_url' => 'https://api.telegram.org',
            'bot_token' => $token,
            'http' => $http + [
                'connect_timeout' => 3,
                'request_timeout' => 6,
                'retry_attempts' => 0,
                'retry_delay_ms' => 0,
            ],
        ];
    }
}

/**
 * Records the timeouts the client asks for, then behaves exactly like the real
 * factory. Subclassing beats mocking here: the recorded values are the ones
 * Guzzle would actually receive, and the factory's own fake still applies.
 */
final class RecordingHttpFactory extends HttpFactory
{
    /** @var list<int> */
    public array $connectTimeouts = [];

    /** @var list<int> */
    public array $requestTimeouts = [];

    protected function newPendingRequest()
    {
        return new RecordingPendingRequest($this);
    }
}

final class RecordingPendingRequest extends PendingRequest
{
    public function __construct(private readonly RecordingHttpFactory $recorder)
    {
        parent::__construct($recorder);
    }

    public function connectTimeout($seconds)
    {
        $this->recorder->connectTimeouts[] = (int) $seconds;

        return parent::connectTimeout($seconds);
    }

    public function timeout($seconds)
    {
        $this->recorder->requestTimeouts[] = (int) $seconds;

        return parent::timeout($seconds);
    }
}
