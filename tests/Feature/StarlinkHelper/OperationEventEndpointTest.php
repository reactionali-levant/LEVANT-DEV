<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\StarlinkHelper\Services\Operations\OperationEventFingerprint;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;

/**
 * `POST /api/starlink/operations/events` — one Starlink operation, recorded
 * against the person holding the token.
 *
 * The fixtures put account 201 in the south; the employee is restricted to the
 * north. Recording an operation on 201 is the Extension rule at work — they
 * may operate it — and nothing here widens what they may SEE.
 */
final class OperationEventEndpointTest extends AccessControlTestCase
{
    private const EVENTS = '/api/starlink/operations/events';

    private const SERIAL = '4PBA00000201';

    private const SL = 'SL-DF-9862000-72';

    private const ACC = 'ACC-DF-1111000-46';

    private const PRODUCT = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    private const B50 = 'cy-consumer-local-priority-50gb-data-block';

    private const B500 = 'cy-consumer-local-priority-500gb-data-block';

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->s1->forceFill(['serial_number' => self::SERIAL, 'account_name' => 'SOUTH CUSTOMER'])->saveQuietly();

        // Somebody else exists first, so "the performer" cannot be satisfied
        // by whoever happens to be the first user.
        $this->user(User::ROLE_ADMIN);
        $this->employee = $this->user(User::ROLE_EMPLOYEE);
        $this->employee->forceFill(['account_scope_mode' => 'restricted'])->save();
    }

    // ---- who may report ---------------------------------------------------------

    public function test_no_token_is_refused(): void
    {
        $this->postJson(self::EVENTS, $this->event())->assertStatus(401);

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_code_only_token_is_refused(): void
    {
        $token = $this->employee->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->postJson(self::EVENTS, $this->event())
            ->assertStatus(403)->assertJsonPath('code', 'token_legacy');

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_cookie_session_cannot_stand_in_for_a_paired_extension(): void
    {
        $response = $this->actingAs($this->employee)->postJson(self::EVENTS, $this->event());

        $this->assertContains($response->status(), [401, 403]);
        $this->assertSame(0, Event::query()->count());
    }

    public function test_without_the_operations_permission_nothing_is_recorded(): void
    {
        $this->rowOverride($this->employee, P::STARLINK_OPERATIONS_USE, P::EFFECT_DENY);

        $this->report($this->employee, $this->event())
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->assertSame(0, Event::query()->count());
    }

    // ---- what is recorded ---------------------------------------------------------

    public function test_an_extension_pause_is_recorded_against_the_employee(): void
    {
        $response = $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE,
            'previous_value' => 'فعال',
            'new_value' => 'إيقاف مؤقت',
            'details' => ['http_status' => 200, 'is_immediate' => false],
        ]))->assertCreated()->assertJsonPath('recorded', true);

        // The reply confirms the event and nothing about the account.
        $this->assertSame(['event_id', 'recorded'], array_keys((array) $response->json()));

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_SERVICE_PAUSE, $event->operation);
        $this->assertSame(Event::SOURCE_EXTENSION, $event->source);
        $this->assertSame(Event::RESULT_SUCCESS, $event->result);
        $this->assertSame((int) $this->employee->id, (int) $event->performed_by_user_id);
        $this->assertNull($event->observed_by_user_id);
        // Outside the employee's website scope, and resolved anyway.
        $this->assertSame((int) $this->s1->id, (int) $event->starlink_account_id);
        $this->assertSame('201', $event->account_number);
        $this->assertSame('SOUTH CUSTOMER', $event->account_name);
        $this->assertSame(self::SERIAL, $event->serial_number);
        $this->assertSame(self::SL, $event->service_line_id);
        $this->assertSame(self::ACC, $event->acc_number);
        $this->assertSame('فعال', $event->previous_value);
        $this->assertSame('إيقاف مؤقت', $event->new_value);
        $this->assertSame('0.7.0', $event->extension_version);
        $this->assertSame(['http_status' => 200, 'is_immediate' => false], $event->details);
    }

    public function test_a_failed_extension_pause_is_recorded_as_a_failure(): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE,
            'result' => Event::RESULT_FAILURE,
            'error_code' => 'provider_refused',
            'details' => ['http_status' => 403, 'provider_error_codes' => ['MFA_PROTECTED_ENDPOINT']],
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame(Event::RESULT_FAILURE, $event->result);
        $this->assertSame('provider_refused', $event->error_code);
        $this->assertSame(['http_status' => 403, 'provider_error_codes' => ['MFA_PROTECTED_ENDPOINT']], $event->details);
        $this->assertSame((int) $this->employee->id, (int) $event->performed_by_user_id);
    }

    /** @return array<string,array{string,string}> */
    public static function reactivations(): array
    {
        return [
            'verified' => [Event::RESULT_SUCCESS, 'verified'],
            'accepted, not verified' => [Event::RESULT_VERIFICATION_UNKNOWN, 'failed'],
            'refused by Starlink' => [Event::RESULT_FAILURE, 'not_read'],
        ];
    }

    #[DataProvider('reactivations')]
    public function test_an_extension_reactivation_is_recorded_with_its_outcome(string $result, string $verification): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_REACTIVATE,
            'result' => $result,
            'product_id' => self::PRODUCT,
            'details' => ['http_status' => 200, 'schedule' => false, 'verification' => $verification],
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_SERVICE_REACTIVATE, $event->operation);
        $this->assertSame($result, $event->result);
        $this->assertSame(self::PRODUCT, $event->product_id);
        $this->assertSame(['http_status' => 200, 'schedule' => false, 'verification' => $verification], $event->details);
    }

    public function test_a_pause_made_on_starlinks_own_page_is_recorded_against_the_employee(): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE,
            'source' => Event::SOURCE_STARLINK_UI,
            'details' => ['http_status' => 200, 'is_immediate' => true],
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame(Event::SOURCE_STARLINK_UI, $event->source);
        $this->assertSame((int) $this->employee->id, (int) $event->performed_by_user_id);
        $this->assertNull($event->observed_by_user_id);
    }

    public function test_a_matching_reactivation_on_starlinks_own_page_is_recorded(): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_REACTIVATE,
            'source' => Event::SOURCE_STARLINK_UI,
            'product_id' => self::PRODUCT,
            'details' => ['http_status' => 200, 'schedule' => false],
        ]))->assertCreated();

        $this->assertSame(Event::OP_SERVICE_REACTIVATE, Event::query()->sole()->operation);
    }

    public function test_the_device_names_the_account_when_no_login_was_read(): void
    {
        $this->report($this->employee, $this->event(['alias_evidence' => []]))->assertCreated();

        $this->assertSame((int) $this->s1->id, (int) Event::query()->sole()->starlink_account_id);
    }

    public function test_an_operation_on_a_line_levent_does_not_have_is_still_recorded(): void
    {
        $this->report($this->employee, $this->event([
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria999@shamstar.site']],
            'device' => ['dish_serial_number' => '4PBA99999999'],
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertNull($event->starlink_account_id);
        $this->assertNull($event->account_number);
        $this->assertSame('4PBA99999999', $event->serial_number);
        $this->assertSame(self::SL, $event->service_line_id);
    }

    public function test_271_is_never_m271(): void
    {
        $plain = $this->account('271', $this->southPlace);
        $mini = $this->account('M271', $this->southPlace);

        $this->report($this->employee, $this->event([
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsham271@shamstar.site']],
            'device' => null,
        ]))->assertCreated();

        $this->assertSame((int) $mini->id, (int) Event::query()->sole()->starlink_account_id);
        $this->assertNotSame((int) $plain->id, (int) Event::query()->sole()->starlink_account_id);
    }

    // ---- what a client may not say ------------------------------------------------

    /** @return array<string,array{array<string,mixed>}> */
    public static function derived(): array
    {
        return [
            'the account' => [['account_number' => '101']],
            'the account id' => [['starlink_account_id' => 1]],
            'the performer' => [['performed_by_user_id' => 1]],
            'the observer' => [['observed_by_user_id' => 1]],
            'the time' => [['occurred_at' => '2026-01-01T00:00:00Z']],
        ];
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('derived')]
    public function test_a_server_decided_key_is_refused_and_nothing_is_recorded(array $overrides): void
    {
        $this->report($this->employee, $this->event($overrides))
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonValidationErrors([array_key_first($overrides)], 'errors');

        $this->assertSame(0, Event::query()->count());
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function forbiddenShapes(): array
    {
        return [
            'an external state observation' => [['operation' => Event::OP_EXTERNAL_SERVICE_STATE]],
            'an external plan observation' => [['operation' => Event::OP_EXTERNAL_PLAN_CHANGE]],
            // Only a live sync READS a line stopped; a client claiming it would be
            // inventing the evidence a reactivation payment rests on (#47).
            'a stop reading' => [['operation' => Event::OP_SERVICE_STOP_OBSERVED]],
            'the sync source' => [['source' => Event::SOURCE_PROVIDER_SYNC]],
            'the observed result' => [['result' => Event::RESULT_OBSERVED]],
            'an unknown detail key' => [['details' => ['http_status' => 200, 'raw_response' => '{"content":1}']]],
            'an unknown device key' => [['device' => ['dish_serial_number' => self::SERIAL, 'cookie' => 'x']]],
            'a display value with markup' => [['new_value' => '<script>']],
            'an event id that is not a uuid' => [['event_id' => 'not-a-uuid']],
        ];
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('forbiddenShapes')]
    public function test_what_only_the_server_records_or_the_contract_does_not_name_is_refused(array $overrides): void
    {
        $this->report($this->employee, $this->event($overrides))
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, Event::query()->count());
    }

    public function test_secrets_sent_alongside_are_never_persisted(): void
    {
        $secrets = [
            'cookie' => 'session=SECRETCOOKIE123',
            'authorization' => 'Bearer SECRETBEARER456',
            'token' => 'SECRETTOKEN789',
            'password' => 'SECRETPASSWORD000',
            'verification_code' => '918273',
            'raw_response' => '{"content":{"SECRETBODY":true}}',
            'headers' => ['X-Secret' => 'SECRETHEADER111'],
        ];

        $this->report($this->employee, $this->event($secrets))->assertCreated();

        $row = json_encode(DB::table('starlink_operation_events')->get()->all(), JSON_UNESCAPED_UNICODE);
        foreach (['SECRETCOOKIE123', 'SECRETBEARER456', 'SECRETTOKEN789', 'SECRETPASSWORD000', '918273', 'SECRETBODY', 'SECRETHEADER111'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $row);
        }
        // The control: the row that WAS written is the event.
        $this->assertStringContainsString(self::SERIAL, (string) $row);
    }

    // ---- idempotency --------------------------------------------------------------

    public function test_the_same_event_again_is_not_a_second_row(): void
    {
        $event = $this->event();

        $this->report($this->employee, $event)->assertCreated()->assertJsonPath('recorded', true);
        $this->report($this->employee, $event)->assertOk()->assertJsonPath('recorded', false);

        $this->assertSame(1, Event::query()->count());
    }

    public function test_an_event_id_somebody_else_used_is_refused(): void
    {
        $event = $this->event();
        $this->report($this->employee, $event)->assertCreated();

        $colleague = $this->user(User::ROLE_EMPLOYEE);
        $this->report($colleague, $event)->assertStatus(409)->assertJsonPath('code', 'operation_event_reused');
        $this->report($this->employee, ['operation' => Event::OP_DATA_SHARING_CHANGE] + $event)
            ->assertStatus(409)->assertJsonPath('code', 'operation_event_reused');

        $this->assertSame((int) $this->employee->id, (int) Event::query()->sole()->performed_by_user_id);
    }

    /**
     * A reused id with ANY changed fact is not a replay (finding A).
     *
     * It used to be answered 200 whenever the person, operation and result
     * matched, and the second event — another account, source, product — was
     * silently lost.
     *
     * @return array<string,array{array<string,mixed>}>
     */
    public static function changedFacts(): array
    {
        return [
            'the account evidence' => [['alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria202@shamstar.site']]]],
            'the device' => [['device' => ['dish_serial_number' => '4PBA99999999']]],
            'the source' => [['source' => Event::SOURCE_STARLINK_UI]],
            'the product' => [['product_id' => 'cy-standby-mode']],
            'the correlation' => [['correlation_id' => '6c1f0a4e-1b2c-4d3e-8f90-a1b2c3d4e5f6']],
            'immediacy alone' => [['details' => ['is_immediate' => true]]],
            'the effective date alone' => [['details' => ['effective_at' => '2026-11-26T00:00:00+00:00']]],
            'the http status alone' => [['details' => ['http_status' => 202]]],
            'a value' => [['new_value' => 'إيقاف مؤقت']],
            'the error code' => [['error_code' => 'provider_refused']],
            'the service line' => [['service_line_id' => 'SL-DF-9862999-72']],
            'the ACC' => [['provider_account_reference' => 'ACC-DF-1111999-46']],
            'the extension version' => [['extension_version' => '0.8.1']],
            'the operation time' => [['client_occurred_at' => '2026-09-27T12:00:00.000Z']],
            // A data-block change's facts (0.21.0) are part of what it SAYS.
            'the change path' => [['details' => ['change_path' => Event::CHANGE_PATH_BULK_RESERVED]]],
            'the current-cycle flag' => [['details' => ['apply_to_current_month' => true]]],
            'the target blocks' => [['details' => ['data_blocks' => [['product_id' => self::B50, 'count' => 2]]]]],
        ];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('changedFacts')]
    public function test_the_same_id_with_a_changed_fact_is_refused_and_the_first_event_stands(array $change): void
    {
        $event = $this->event(['details' => ['http_status' => 200, 'is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00+00:00']]);
        $this->report($this->employee, $event)->assertCreated();

        // One fact at a time: a changed detail keeps the others as they were.
        if (isset($change['details'])) {
            $change['details'] += $event['details'];
        }
        $this->report($this->employee, $change + $event)
            ->assertStatus(409)->assertJsonPath('code', 'operation_event_reused');

        $stored = Event::query()->sole();
        $this->assertSame('201', $stored->account_number);
        $this->assertSame(Event::SOURCE_EXTENSION, $stored->source);
        $this->assertSame(64, strlen((string) $stored->client_digest));
    }

    public function test_a_true_retry_is_a_replay_even_with_its_logins_reordered(): void
    {
        // The control for the refusals above: the same facts, sent again.
        $event = $this->event([
            'alias_evidence' => [
                ['source' => 'auth_user', 'email' => 'ahmadsyria201@shamstar.site'],
                ['source' => 'auth_rp_user', 'email' => 'AhmadSyria201@shamstar.site'],
            ],
        ]);
        $this->report($this->employee, $event)->assertCreated();

        $event['alias_evidence'] = array_reverse($event['alias_evidence']);
        $this->report($this->employee, $event)->assertOk()->assertJsonPath('recorded', false);

        $this->assertSame(1, Event::query()->count());
    }

    public function test_a_scheduled_pause_keeps_its_effective_date_in_utc(): void
    {
        $this->report($this->employee, $this->event([
            'details' => ['is_immediate' => false, 'effective_at' => '2026-10-26T03:00:00+03:00'],
        ]))->assertCreated();

        $this->assertSame(['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'], Event::query()->sole()->details);
    }

    public function test_an_effective_date_that_is_not_a_timestamp_is_refused(): void
    {
        $this->report($this->employee, $this->event(['details' => ['effective_at' => 'next month']]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_cancelled_scheduled_stop_is_recorded_as_its_own_operation(): void
    {
        $this->report($this->employee, $this->event([
            'operation' => Event::OP_SERVICE_PAUSE_CANCELLED,
            'source' => Event::SOURCE_STARLINK_UI,
            'details' => ['http_status' => 200],
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_SERVICE_PAUSE_CANCELLED, $event->operation);
        $this->assertSame((int) $this->employee->id, (int) $event->performed_by_user_id);
        $this->assertNull($event->observed_by_user_id);
    }

    // ---- when it happened ------------------------------------------------------------
    //
    // The outbox may deliver hours late. The operation is filed at its own
    // time when LEVANT can trust the client's clock, and the arrival stays
    // visible beside it.

    public function test_an_operation_delivered_two_hours_late_is_filed_at_its_own_time(): void
    {
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->report($this->employee, $this->event([
            'client_occurred_at' => '2026-09-27T20:00:00.000Z',
            'client_sent_at' => '2026-09-27T22:00:00.250Z',
        ]))->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame('2026-09-27 20:00:00', $event->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame(Event::TIME_CLIENT, $event->occurred_at_source);
        $this->assertSame('2026-09-27 22:00:00', $event->created_at->format('Y-m-d H:i:s'), 'the arrival is diagnosable');
        $this->assertSame('2026-09-27T20:00:00.000Z', $event->client_occurred_at, 'the claim, as canonical UTC text');
        CarbonImmutable::setTestNow();
    }

    public function test_a_retry_with_the_same_operation_time_is_a_replay_whatever_its_delivery_clock(): void
    {
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $event = $this->event(['client_occurred_at' => '2026-09-27T20:00:00.000Z', 'client_sent_at' => '2026-09-27T21:59:59.000Z']);
        $this->report($this->employee, $event)->assertCreated();

        // The outbox's next attempt: the same event, a new delivery-clock reading.
        CarbonImmutable::setTestNow('2026-09-27 22:30:00');
        $this->report($this->employee, ['client_sent_at' => '2026-09-27T22:30:00.000Z'] + $event)
            ->assertOk()->assertJsonPath('recorded', false);

        $this->assertSame(1, Event::query()->count());
        $this->assertSame('2026-09-27 20:00:00', Event::query()->sole()->occurred_at->format('Y-m-d H:i:s'));
        CarbonImmutable::setTestNow();
    }

    public function test_the_same_id_with_a_changed_operation_time_is_refused(): void
    {
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $event = $this->event(['client_occurred_at' => '2026-09-27T20:00:00.000Z', 'client_sent_at' => '2026-09-27T22:00:00.000Z']);
        $this->report($this->employee, $event)->assertCreated();

        foreach (['2026-09-27T20:00:00.001Z', '2026-09-27T19:00:00.000Z'] as $moved) {
            $this->report($this->employee, ['client_occurred_at' => $moved] + $event)
                ->assertStatus(409)->assertJsonPath('code', 'operation_event_reused');
        }
        // The same instant in another zone is the same time, not a changed one.
        $this->report($this->employee, ['client_occurred_at' => '2026-09-27T23:00:00.000+03:00'] + $event)->assertOk();

        $this->assertSame('2026-09-27 20:00:00', Event::query()->sole()->occurred_at->format('Y-m-d H:i:s'));
        CarbonImmutable::setTestNow();
    }

    /** @return array<string,array{?string,?string,string}> occurred, sent (LEVANT's clock reads 22:00:00), source */
    public static function clientTimes(): array
    {
        return [
            'trusted: a clock one minute out' => ['2026-09-27T20:00:00.000Z', '2026-09-27T22:01:00.000Z', Event::TIME_CLIENT],
            'trusted: seven days and 23 hours old' => ['2026-09-19T23:00:00.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_CLIENT],
            'no operation time at all' => [null, '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
            'no delivery clock to check it against' => ['2026-09-27T20:00:00.000Z', null, Event::TIME_RECEIVED],
            'a clock three minutes fast' => ['2026-09-27T20:00:00.000Z', '2026-09-27T22:03:00.000Z', Event::TIME_RECEIVED],
            'a clock a day slow' => ['2026-09-26T20:00:00.000Z', '2026-09-26T22:00:00.000Z', Event::TIME_RECEIVED],
            'an operation after its own delivery' => ['2026-09-27T22:00:30.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
            'older than the outbox keeps anything' => ['2026-09-19T21:59:00.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
            'a day that does not exist' => ['2026-02-31T20:00:00.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
            'a clock in 1960' => ['1960-01-01T12:00:00.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
            'a clock in 2999' => ['2999-01-01T00:00:00.000Z', '2026-09-27T22:00:00.000Z', Event::TIME_RECEIVED],
        ];
    }

    #[DataProvider('clientTimes')]
    public function test_a_client_time_is_trusted_only_inside_the_window(?string $occurred, ?string $sent, string $source): void
    {
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->report($this->employee, $this->event(['client_occurred_at' => $occurred, 'client_sent_at' => $sent]))
            ->assertCreated(); // never refused for a wrong clock: the operation is kept either way

        $event = Event::query()->sole();
        $this->assertSame($source, $event->occurred_at_source);
        $expected = $source === Event::TIME_CLIENT ? ClientOperationTime::parse($occurred)?->format('Y-m-d H:i:s') : '2026-09-27 22:00:00';
        $this->assertSame($expected, $event->occurred_at->format('Y-m-d H:i:s'));
        CarbonImmutable::setTestNow();
    }

    /** @return array<string,array{string}> */
    public static function malformedTimes(): array
    {
        return [
            'no T' => ['2026-09-27 20:00:00'],
            'no seconds' => ['2026-09-27T20:00Z'],
            'no zone' => ['2026-09-27T20:00:00'],
            'a sentence' => ['yesterday evening'],
        ];
    }

    #[DataProvider('malformedTimes')]
    public function test_a_time_that_is_not_strict_iso_8601_is_refused(string $value): void
    {
        $this->report($this->employee, $this->event(['client_occurred_at' => $value]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->report($this->employee, $this->event(['client_sent_at' => $value]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, Event::query()->count());
    }

    // ---- 0.21.0: a Priority line's blocks changed on Starlink's own editor ------------

    public function test_a_data_block_change_on_starlinks_own_page_is_recorded_with_its_path_flag_and_target(): void
    {
        $this->report($this->employee, $this->dataBlockChange())->assertCreated();

        $event = Event::query()->sole();
        $this->assertSame([Event::OP_DATA_BLOCK_CHANGE, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS, self::SL],
            [$event->operation, $event->source, $event->result, $event->service_line_id]);
        $this->assertSame((int) $this->employee->id, (int) $event->performed_by_user_id);
        // Kept whole — product ids and counts, nothing cut at 64 characters.
        $this->assertSame([
            'http_status' => 200,
            'change_path' => Event::CHANGE_PATH_RECURRING_DATA,
            'apply_to_current_month' => true,
            'data_blocks' => [['product_id' => self::B50, 'count' => 2], ['product_id' => self::B500, 'count' => 0]],
        ], $event->details);
    }

    public function test_the_monthly_path_unverified_is_recorded_as_such(): void
    {
        $this->report($this->employee, $this->dataBlockChange([
            'result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['http_status' => 200, 'change_path' => Event::CHANGE_PATH_BULK_RESERVED, 'apply_to_current_month' => false,
                'data_blocks' => [['product_id' => self::B50, 'count' => 2]]],
        ]))->assertCreated();

        $this->assertSame([Event::RESULT_VERIFICATION_UNKNOWN, Event::CHANGE_PATH_BULK_RESERVED], [Event::query()->sole()->result, Event::query()->sole()->details['change_path']]);
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function malformedDataBlockDetails(): array
    {
        $block = ['product_id' => 'cy-consumer-local-priority-50gb-data-block', 'count' => 2];

        return [
            'an unknown path' => [['change_path' => 'top_up']],
            'a flag that is not a boolean' => [['apply_to_current_month' => 'yes']],
            'blocks that are not a list of blocks' => [['data_blocks' => 'cy-a × 2']],
            'more blocks than any base offers' => [['data_blocks' => array_fill(0, 9, $block)]],
            'a product id that is not one' => [['data_blocks' => [['product_id' => '../../x', 'count' => 1]]]],
            'more than Starlink sells of one size' => [['data_blocks' => [['product_id' => $block['product_id'], 'count' => 41]]]],
            'a negative count' => [['data_blocks' => [['product_id' => $block['product_id'], 'count' => -1]]]],
            'a block carrying anything else' => [['data_blocks' => [$block + ['price' => 65]]]],
            'a block missing its count' => [['data_blocks' => [['product_id' => $block['product_id']]]]],
        ];
    }

    /** @param array<string,mixed> $details */
    #[DataProvider('malformedDataBlockDetails')]
    public function test_a_malformed_data_block_detail_is_refused_and_nothing_is_recorded(array $details): void
    {
        $event = $this->dataBlockChange();
        $event['details'] = $details + $event['details'];
        $this->report($this->employee, $event)->assertStatus(422)->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_retried_data_block_change_is_a_replay_and_one_with_another_target_is_refused(): void
    {
        $event = $this->dataBlockChange();
        $this->report($this->employee, $event)->assertCreated();
        $this->report($this->employee, $event)->assertOk()->assertJsonPath('recorded', false);

        $event['details']['data_blocks'] = [['product_id' => self::B50, 'count' => 3]];
        $this->report($this->employee, $event)->assertStatus(409)->assertJsonPath('code', 'operation_event_reused');
        $this->assertSame(2, Event::query()->sole()->details['data_blocks'][0]['count']);
    }

    public function test_an_event_recorded_before_the_data_block_facts_keeps_its_digest(): void
    {
        // The digest LEVANT stored for this pause before 0.21.0 (computed by
        // that version of OperationEventFingerprint). Were it to move, the
        // outbox's replay of an event recorded before the deploy would be
        // refused as a reused id.
        $this->assertSame('9c330cd51b23bf0a227683280a4486fd13714e0727b2b1b48b511eb3ce9d2c89', OperationEventFingerprint::of([
            'operation' => 'service_pause', 'source' => 'extension_action', 'result' => 'success', 'correlation_id' => '6C1F0A4E-1B2C-4D3E-8F90-A1B2C3D4E5F6',
            'extension_version' => '0.7.0', 'client_occurred_at' => '2026-09-27T12:00:00.000Z',
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria201@shamstar.site']], 'device' => ['dish_serial_number' => '4PBA00000001'],
            'service_line_id' => 'SL-DF-9862000-72', 'provider_account_reference' => 'ACC-DF-1111000-46',
            'details' => ['http_status' => 200, 'is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
        ]));
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function dataBlockChange(array $overrides = []): array
    {
        return $overrides + $this->event([
            'operation' => Event::OP_DATA_BLOCK_CHANGE,
            'source' => Event::SOURCE_STARLINK_UI,
            'details' => ['http_status' => 200, 'change_path' => Event::CHANGE_PATH_RECURRING_DATA, 'apply_to_current_month' => true,
                'data_blocks' => [['product_id' => self::B50, 'count' => 2], ['product_id' => self::B500, 'count' => 0]]],
        ]);
    }

    public function test_replacement_audit_keeps_proof_and_serializes_distinct_operation(): void
    {
        $details = ['replacement_create_accepted' => true, 'replacement_delete_accepted' => true,
            'replacement_readback_verified' => true, 'replacement_recovered' => false];
        $payload = $this->event(['operation' => Event::OP_BILLING_CONTACT_REPLACE, 'details' => $details,
            'previous_value' => 'bg-1-01@shamstar.site', 'new_value' => 'bg-2-01@shamstar.site']);
        $this->report($this->employee, $payload)->assertCreated();
        $event = Event::query()->sole();
        $this->assertSame(Event::OP_BILLING_CONTACT_REPLACE, $event->operation);
        $this->assertSame(Event::RESULT_SUCCESS, $event->result);
        $this->assertSame($details, $event->toArray()['details']);
        $this->assertSame('bg-1-01@shamstar.site', $event->previous_value);
        $reader = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($reader, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);
        $page = app(\App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventLog::class)->page($reader, [], 1, 25);
        $this->assertSame(Event::OP_BILLING_CONTACT_REPLACE, $page['items'][0]['operation']);
        $this->assertSame($details, $page['items'][0]['details']);
        $this->report($this->employee, $payload)->assertOk()->assertJsonPath('recorded', false);
        $changed = $payload;
        $changed['result'] = Event::RESULT_VERIFICATION_UNKNOWN;
        $changed['details']['replacement_recovered'] = true;
        $this->report($this->employee, $changed)->assertStatus(409);
    }

    public function test_replacement_cannot_claim_success_from_recovered_or_incomplete_proof(): void
    {
        $proof = ['replacement_create_accepted' => true, 'replacement_delete_accepted' => true,
            'replacement_readback_verified' => true, 'replacement_recovered' => false];
        foreach (array_keys($proof) as $key) {
            $details = $proof;
            $details[$key] = ! $details[$key];
            $this->report($this->employee, $this->event([
                'operation' => Event::OP_BILLING_CONTACT_REPLACE, 'details' => $details,
            ]))->assertStatus(422)->assertJsonValidationErrors('result');
        }
        $this->report($this->employee, $this->event(['operation' => Event::OP_BILLING_CONTACT_REPLACE]))->assertStatus(422);
        $this->report($this->employee, $this->event(['operation' => Event::OP_BILLING_CONTACT_REPLACE,
            'source' => Event::SOURCE_STARLINK_UI, 'details' => $proof]))->assertStatus(422)->assertJsonValidationErrors('source');
        $this->assertSame(0, Event::query()->count());
        $proof['replacement_recovered'] = true;
        $this->report($this->employee, $this->event(['operation' => Event::OP_BILLING_CONTACT_REPLACE,
            'result' => Event::RESULT_VERIFICATION_UNKNOWN, 'details' => $proof]))->assertCreated();
        $this->assertSame(Event::RESULT_VERIFICATION_UNKNOWN, Event::query()->sole()->result);
    }

    public function test_replacement_evidence_is_part_of_the_replay_fingerprint(): void
    {
        $data = $this->event(['operation' => Event::OP_BILLING_CONTACT_REPLACE,
            'result' => Event::RESULT_VERIFICATION_UNKNOWN,
            'details' => ['replacement_create_accepted' => true, 'replacement_delete_accepted' => false,
                'replacement_readback_verified' => true, 'replacement_recovered' => true]]);
        $base = OperationEventFingerprint::of($data);
        foreach (array_keys($data['details']) as $key) {
            $changed = $data;
            $changed['details'][$key] = ! $changed['details'][$key];
            $this->assertNotSame($base, OperationEventFingerprint::of($changed), $key);
        }
    }

    // ---- helpers ----------------------------------------------------------------

    /** @param array<string,mixed> $payload */
    private function report(User $user, array $payload): TestResponse
    {
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson(self::EVENTS, $payload);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function event(array $overrides = []): array
    {
        return $overrides + [
            'event_id' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'operation' => Event::OP_SERVICE_PAUSE,
            'source' => Event::SOURCE_EXTENSION,
            'result' => Event::RESULT_SUCCESS,
            'extension_version' => '0.7.0',
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria201@shamstar.site']],
            'device' => ['dish_serial_number' => self::SERIAL],
            'service_line_id' => self::SL,
            'provider_account_reference' => self::ACC,
        ];
    }
}
