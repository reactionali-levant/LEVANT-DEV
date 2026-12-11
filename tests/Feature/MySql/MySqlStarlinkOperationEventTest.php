<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventLog;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\StarlinkHelper\Services\Operations\ExtensionOperationEventService;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * «سجل عمليات Starlink» against the engine production uses.
 *
 * Three things here are the engine's to decide, and SQLite would agree with
 * all of them while MySQL did not:
 *
 *  - **A replay versus a failure.** The recorder treats a duplicate event id
 *    as a replay and nothing else. `insertOrIgnore` was the obvious way to
 *    write that, and on MySQL it is INSERT IGNORE — which also downgrades a
 *    foreign-key violation to a warning and drops the row in silence.
 *  - **An observation written inside the sync's transaction**, beside the
 *    account row locks, with a JSON details column read back.
 *  - **The scoped read**, a `whereIn` over the account-scope subquery.
 *
 * Skips rather than fails elsewhere, and the first test exists so a skipped
 * run can never be mistaken for a passing one.
 */
final class MySqlStarlinkOperationEventTest extends TestCase
{
    use SyncsProviderSnapshots;

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        DB::table('starlink_operation_events')->delete();
        DB::table('provider_sync_runs')->delete();
        DB::table('provider_reconciliation_cases')->delete();
        DB::table('user_scope_grants')->delete();
        DB::table('starlink_accounts')->delete();
        DB::table('classifications')->delete();
        config(['starlink_helper.provider_sync.mode' => 'live', 'starlink_helper.provider_sync.alerts' => false]);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('starlink_operation_events'));
    }

    public function test_the_same_event_twice_is_one_row_and_says_so(): void
    {
        $user = $this->user();
        $id = (string) Str::uuid();

        $first = $this->recorder()->record($id, Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS, performedBy: $user);
        $again = $this->recorder()->record($id, Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS, performedBy: $user);

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, Event::query()->count());
    }

    public function test_a_row_the_database_refuses_is_a_failure_not_a_silent_skip(): void
    {
        $ghost = new StarlinkAccount;
        $ghost->forceFill(['id' => 987654321]);

        // The INSERT itself is refused, by name. Under INSERT IGNORE it would
        // have "succeeded", dropped the row, and only failed later on the read.
        $this->expectException(QueryException::class);

        $this->recorder()->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $ghost, performedBy: $this->user(),
        );
    }

    public function test_a_live_sync_writes_its_observation_in_the_same_commit(): void
    {
        $this->bindFakeSyncAccess();
        $actor = $this->user();
        $account = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT,
            'acc_number' => self::ACC, 'account_name' => 'CUSTOMER NAME',
            'service_status' => 'فعال', 'financial_value_amount' => '130.00',
        ]);

        $this->sync($actor, $this->snapshot(['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => false, 'is_paused' => false,
        ]]]));

        $event = Event::query()->sole();
        $this->assertSame(Event::OP_EXTERNAL_SERVICE_STATE, $event->operation);
        $this->assertSame((int) $account->id, (int) $event->starlink_account_id);
        $this->assertNull($event->performed_by_user_id);
        $this->assertSame((int) $actor->id, (int) $event->observed_by_user_id);
        $this->assertArrayHasKey('sync_operation_id', (array) $event->details);
        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status);
    }

    public function test_a_restricted_reader_gets_only_their_accounts_rows(): void
    {
        $north = Classification::create(['name' => 'شمال']);
        $south = Classification::create(['name' => 'جنوب']);
        $mine = $this->account('101', ['classification_id' => $north->id]);
        $theirs = $this->account('201', ['classification_id' => $south->id]);
        $performer = $this->user();
        foreach ([$mine, $theirs, null] as $account) {
            $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
                account: $account, performedBy: $performer);
        }

        $reader = $this->user();
        $reader->forceFill(['account_scope_mode' => 'restricted'])->save();
        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $reader->id, 'classification_id' => $north->id, 'granted_at' => now()])->save();
        DB::table('platform_user_permissions')->insert([
            'user_id' => $reader->id,
            'permission_id' => DB::table('platform_permissions')->where('key', P::STARLINK_OPERATIONS_AUDIT_VIEW)->value('id'),
            'effect' => P::EFFECT_ALLOW,
            'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $page = app(StarlinkOperationEventLog::class)->page($reader->fresh(), [], 1, 25);

        $this->assertSame(['101'], array_column($page['items'], 'account_number'));
        $this->assertSame(1, $page['meta']['total']);
    }

    public function test_the_replay_fingerprint_holds_on_mysql(): void
    {
        $user = $this->user();
        $service = app(ExtensionOperationEventService::class);
        $event = [
            'event_id' => (string) Str::uuid(), 'operation' => Event::OP_SERVICE_PAUSE, 'source' => Event::SOURCE_EXTENSION,
            'result' => Event::RESULT_SUCCESS, 'details' => ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00+00:00'],
        ];

        $first = $service->report($user, $event);
        $again = $service->report($user, $event);
        $changed = $service->report($user, ['source' => Event::SOURCE_STARLINK_UI] + $event);

        $this->assertInstanceOf(Event::class, $first);
        $this->assertInstanceOf(Event::class, $again);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(ExtensionOperationEventService::ERR_EVENT_REUSED, $changed);
        $this->assertSame(1, Event::query()->count());
        // MySQL's JSON type keeps its own key order; the facts are what matter.
        $this->assertEquals(['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'], Event::query()->sole()->details);
    }

    /**
     * A wildly wrong browser clock, well-formed: the operation is still
     * recorded, at receipt time, and what the client claimed stays readable.
     * MySQL TIMESTAMP holds 1970–2038 only, so the claim is not stored in one
     * — a 1960 or 2999 claim used to fail the INSERT and lose the event.
     *
     * @return array<string,array{string}>
     */
    public static function wildClaims(): array
    {
        return [
            'long before 1970' => ['1960-01-01T12:00:00Z'],
            'the earliest a strict stamp can say' => ['0001-01-01T00:00:00.000Z'],
            'past 2038' => ['2999-06-01T08:30:00.000+03:00'],
            'the last instant a strict stamp can say' => ['9999-12-31T23:59:59.999999Z'],
        ];
    }

    #[DataProvider('wildClaims')]
    public function test_a_wildly_wrong_browser_clock_never_loses_the_event_on_mysql(string $claim): void
    {
        $user = $this->user();
        $body = $this->reportedEvent(['client_occurred_at' => $claim, 'client_sent_at' => $this->iso(CarbonImmutable::now())]);

        $this->postEvent($user, $body)->assertStatus(201)->assertJson(['recorded' => true]);

        $event = Event::query()->sole();
        $this->assertSame(Event::TIME_RECEIVED, $event->occurred_at_source);
        $this->assertTrue($event->occurred_at->equalTo($event->created_at), 'filed at receipt, not at the claim');
        $this->assertSame(ClientOperationTime::canonical($claim), $event->client_occurred_at, 'the claim is kept for diagnosis');

        // An exact replay of the same wild claim is the same event...
        $this->postEvent($user, ['client_sent_at' => $this->iso(CarbonImmutable::now()->addSecond())] + $body)
            ->assertStatus(200)->assertJson(['recorded' => false]);
        // ...and a different claim under the same id is not.
        $this->postEvent($user, ['client_occurred_at' => '2026-09-27T12:00:00.000Z'] + $body)
            ->assertStatus(409)->assertJson(['code' => 'operation_event_reused']);

        $this->assertSame(1, Event::query()->count());
    }

    public function test_a_trusted_2026_operation_time_is_the_events_time_on_mysql(): void
    {
        $user = $this->user();
        $at = CarbonImmutable::now()->subMinutes(30)->startOfSecond();
        $this->postEvent($user, $this->reportedEvent([
            'client_occurred_at' => $this->iso($at), 'client_sent_at' => $this->iso(CarbonImmutable::now()),
        ]))->assertStatus(201);

        $event = Event::query()->sole();
        $this->assertSame(Event::TIME_CLIENT, $event->occurred_at_source);
        $this->assertTrue($event->occurred_at->equalTo($at), 'the trusted client time is the operation time');
        $this->assertSame($this->iso($at), $event->client_occurred_at);
    }

    /**
     * What the Extension's outbox does after an answer it never received:
     * the same id and the SAME body again, through the real endpoint. MySQL
     * must answer it as the event it already holds, not a second row, and must
     * still refuse the id carrying different facts.
     */
    public function test_an_outbox_retry_after_a_lost_answer_is_one_row_on_mysql(): void
    {
        $user = $this->user();
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
        $body = [
            'event_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'operation' => Event::OP_SERVICE_REACTIVATE, 'source' => Event::SOURCE_EXTENSION, 'result' => Event::RESULT_SUCCESS,
            'extension_version' => '0.8.0', 'alias_evidence' => [['source' => 'signed_in_user', 'email' => 'ahmadsyria1300@shamstar.site']],
            'device' => null, 'service_line_id' => 'SL-DF-9862000-72', 'provider_account_reference' => null,
            'product_id' => 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
            'previous_value' => 'وضع الاستعداد (Standby)', 'new_value' => 'فعال — التجوال — غير محدود', 'error_code' => null,
            'details' => ['http_status' => 200, 'schedule' => false, 'verification' => 'verified', 'reactivation_path' => 'standby'],
            'client_occurred_at' => CarbonImmutable::now()->subHours(2)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];

        $this->withToken($token)->postJson('/api/starlink/operations/events', ['client_sent_at' => $this->iso(CarbonImmutable::now())] + $body)
            ->assertStatus(201)->assertJson(['recorded' => true]);
        // The retry reads a new delivery clock; the event is the same.
        $this->withToken($token)->postJson('/api/starlink/operations/events', ['client_sent_at' => $this->iso(CarbonImmutable::now()->addSecond())] + $body)
            ->assertStatus(200)->assertJson(['recorded' => false]);
        $this->withToken($token)->postJson('/api/starlink/operations/events', ['client_occurred_at' => $this->iso(CarbonImmutable::now()->subHour())] + $body)
            ->assertStatus(409)->assertJson(['code' => 'operation_event_reused']);
        $this->withToken($token)->postJson('/api/starlink/operations/events', ['new_value' => 'غير ذلك'] + $body)
            ->assertStatus(409)->assertJson(['code' => 'operation_event_reused']);

        $this->assertSame(1, Event::query()->count());
        $this->assertSame('فعال — التجوال — غير محدود', Event::query()->sole()->new_value);
        $this->assertSame($user->id, Event::query()->sole()->performed_by_user_id);
        $this->assertSame(Event::TIME_CLIENT, Event::query()->sole()->occurred_at_source);
        $this->assertTrue(Event::query()->sole()->occurred_at->lessThan(Event::query()->sole()->created_at->copy()->subHour()), 'filed at arrival instead of when it happened');
    }

    /**
     * The review's case on MySQL: 20:00 browser A schedules a stop and holds
     * it; 20:10 browser B cancels it and is recorded at once; 22:00 A's pause
     * arrives. The cancellation is still the later operation, so the stop the
     * old date brings is recorded, not explained.
     */
    public function test_a_delayed_pause_does_not_outlive_a_cancellation_recorded_before_it_arrived_on_mysql(): void
    {
        [$account, $stopped, $actor] = $this->scheduledScene();

        CarbonImmutable::setTestNow('2026-09-27 20:10:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $account, performedBy: $this->user(), clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime(CarbonImmutable::parse('2026-09-27 20:00:00')));

        $this->assertSame(
            [Event::OP_SERVICE_PAUSE, Event::OP_SERVICE_PAUSE_CANCELLED],
            Event::query()->orderBy('occurred_at')->pluck('operation')->all(),
            'MySQL orders them by what happened',
        );

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($actor, $this->snapshot($stopped));

        $this->assertSame(1, Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS)->count());
        CarbonImmutable::setTestNow();
    }

    /** The reverse: the pause really came later, so it wins however the two arrived. */
    public function test_the_genuinely_later_pause_wins_on_mysql(): void
    {
        [$account, $stopped, $actor] = $this->scheduledScene();

        CarbonImmutable::setTestNow('2026-09-27 20:10:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-09-27 22:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $account, performedBy: $this->user(), clientTime: $this->clientTime(CarbonImmutable::parse('2026-09-27 20:00:00')));

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($actor, $this->snapshot($stopped));

        $this->assertSame(0, Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS)->count());
        CarbonImmutable::setTestNow();
    }

    /** A minute apart, from two clocks: either could have been first, so the stop is recorded. */
    public function test_operations_too_close_to_order_hide_nothing_on_mysql(): void
    {
        [$account, $stopped, $actor] = $this->scheduledScene();

        CarbonImmutable::setTestNow('2026-09-27 20:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $account, performedBy: $this->user(), clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-09-27 20:01:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime());

        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($actor, $this->snapshot($stopped));

        $this->assertSame(1, Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS)->count());
        CarbonImmutable::setTestNow();
    }

    /** @return array{StarlinkAccount, array<string,mixed>, User} */
    private function scheduledScene(): array
    {
        $this->bindFakeSyncAccess();
        $account = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'account_name' => 'CUSTOMER NAME', 'service_status' => 'فعال', 'financial_value_amount' => '130.00',
        ]);
        $stopped = ['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
        ]]];

        return [$account, $stopped, $this->user()];
    }

    /** The Extension's two stamps: when it happened (now unless placed) and this delivery's clock. */
    private function clientTime(?CarbonImmutable $occurredAt = null): ClientOperationTime
    {
        $now = CarbonImmutable::now();

        return ClientOperationTime::assess($this->iso($occurredAt ?? $now), $this->iso($now), $now);
    }

    private function iso(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function reportedEvent(array $overrides = []): array
    {
        return $overrides + [
            'event_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'operation' => Event::OP_SERVICE_PAUSE, 'source' => Event::SOURCE_EXTENSION, 'result' => Event::RESULT_SUCCESS,
            'extension_version' => '0.8.0', 'alias_evidence' => [['source' => 'signed_in_user', 'email' => 'ahmadsyria1300@shamstar.site']],
            'service_line_id' => 'SL-DF-9862000-72', 'details' => ['http_status' => 200, 'is_immediate' => false],
        ];
    }

    /** @param array<string,mixed> $body */
    private function postEvent(User $user, array $body): TestResponse
    {
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson('/api/starlink/operations/events', $body);
    }

    public function test_a_scheduled_pause_explains_its_stop_until_a_cancellation_supersedes_it_on_mysql(): void
    {
        $this->bindFakeSyncAccess();
        $actor = $this->user();
        $account = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'account_name' => 'CUSTOMER NAME', 'service_status' => 'فعال', 'financial_value_amount' => '130.00',
        ]);
        $stopped = ['service_line' => ['subscription' => [
            'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
            'active' => false, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
        ]]];

        CarbonImmutable::setTestNow('2026-09-01 12:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, details: ['is_immediate' => false, 'effective_at' => '2026-09-30T00:00:00Z'],
            clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-09-30 12:00:00');
        $this->sync($actor, $this->snapshot($stopped));
        $this->assertSame(0, Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS)->count(), 'the scheduled stop landing is explained');
        // ... and still kept as what the sync READ: Starlink had the line stopped (#47).
        $this->assertSame(1, Event::query()->where('operation', Event::OP_SERVICE_STOP_OBSERVED)->count());

        // Back to active, a new scheduled pause, cancelled by Starlink's Resume; a stop then is nobody's.
        $account->fresh()->forceFill(['service_status' => 'فعال'])->saveQuietly();
        CarbonImmutable::setTestNow('2026-10-01 12:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, details: ['is_immediate' => false, 'effective_at' => '2026-10-26T00:00:00Z'],
            clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-10-02 12:00:00');
        $this->recorder()->record((string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $account, performedBy: $actor, clientTime: $this->clientTime());
        CarbonImmutable::setTestNow('2026-10-26 12:00:00');
        $this->sync($actor, $this->snapshot($stopped));

        $this->assertSame(1, Event::query()->whereIn('operation', Event::EXTERNAL_OPERATIONS)->count());
        CarbonImmutable::setTestNow();
    }

    private function recorder(): StarlinkOperationEventRecorder
    {
        return app(StarlinkOperationEventRecorder::class);
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_EMPLOYEE])->saveQuietly();

        return $user->fresh();
    }
}
