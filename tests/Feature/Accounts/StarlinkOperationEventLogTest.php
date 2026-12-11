<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Workspace\WorkspaceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;

/**
 * «سجل عمليات Starlink» — who may read it, which rows, and every filter.
 *
 * Fixture: an operation on north 101, one on south 201, one on a line LEVANT
 * does not have, and one observation on south 202 — spread over three days
 * and three people, so each filter has a row it must keep and one it must
 * drop.
 */
final class StarlinkOperationEventLogTest extends AccessControlTestCase
{
    private const EVENTS = '/api/accounts/starlink-operations/events';

    private const ACTORS = '/api/accounts/starlink-operations/actors';

    private User $alice;

    private User $bob;

    private User $carol;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->user(User::ROLE_EMPLOYEE);
        $this->alice->forceFill(['name' => 'Alice'])->save();
        $this->bob = $this->user(User::ROLE_EMPLOYEE);
        $this->bob->forceFill(['name' => 'Bob'])->save();
        $this->carol = $this->user(User::ROLE_EMPLOYEE);
        $this->carol->forceFill(['name' => 'Carol'])->save();

        $this->n1->forceFill(['serial_number' => '4PBA00000101'])->saveQuietly();
        $this->s1->forceFill(['serial_number' => '4PBA00000201'])->saveQuietly();

        $this->at('2026-09-20 09:00:00', fn () => $this->operation(Event::OP_SERVICE_PAUSE, $this->alice, $this->n1));
        $this->at('2026-09-21 10:30:00', fn () => $this->operation(Event::OP_SERVICE_REACTIVATE, $this->bob, $this->s1, Event::RESULT_FAILURE, Event::SOURCE_STARLINK_UI));
        $this->at('2026-09-22 11:00:30', fn () => $this->operation(Event::OP_DATA_SHARING_CHANGE, $this->alice, null));
        $this->at('2026-09-22 15:00:00', fn () => app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_EXTERNAL_PLAN_CHANGE, Event::SOURCE_PROVIDER_SYNC, Event::RESULT_OBSERVED,
            account: $this->s2, observedBy: $this->carol, previousValue: '130.00', newValue: '65.00',
            productId: 'cy-consumer-subscription-roam-100-0526',
        ));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- who may read ------------------------------------------------------------

    public function test_an_administrator_reads_it_by_role(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->getJson(self::EVENTS)->assertOk()->assertJsonPath('meta.total', 4);
        $this->getJson(self::ACTORS)->assertOk();
    }

    public function test_an_ordinary_employee_may_not(): void
    {
        $this->login($this->alice);

        $this->getJson(self::EVENTS)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->getJson(self::ACTORS)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_the_permission_can_be_given_to_one_person(): void
    {
        $this->rowOverride($this->alice, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->login($this->alice);

        $this->getJson(self::EVENTS)->assertOk();
    }

    public function test_the_permission_can_be_withheld_from_one_administrator(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($admin, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_DENY);
        $this->login($admin);

        $this->getJson(self::EVENTS)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_billing_can_never_hold_it(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        $this->rowOverride($billing, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);

        $this->login($billing);
        $this->getJson(self::EVENTS)->assertStatus(403);
    }

    public function test_operating_is_not_reading(): void
    {
        $this->assertTrue($this->allows($this->alice, P::STARLINK_OPERATIONS_USE));
        $this->assertFalse($this->allows($this->alice, P::STARLINK_OPERATIONS_AUDIT_VIEW));
    }

    public function test_a_session_without_verified_two_factor_is_refused(): void
    {
        $this->actingAs($this->user(User::ROLE_ADMIN));

        $this->assertContains($this->getJson(self::EVENTS)->status(), [401, 403, 409]);
    }

    public function test_the_menu_offers_the_page_exactly_to_whoever_may_read_it(): void
    {
        $keys = fn (User $user): array => array_column(app(WorkspaceService::class)->for($user->fresh())['navigation'], 'key');

        $this->assertContains('starlink_operations_log', $keys($this->user(User::ROLE_ADMIN)));
        $this->assertNotContains('starlink_operations_log', $keys($this->bob));

        $this->rowOverride($this->bob, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->assertContains('starlink_operations_log', $keys($this->bob));

        $admin = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($admin, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_DENY);
        $this->assertNotContains('starlink_operations_log', $keys($admin));
    }

    // ---- which rows --------------------------------------------------------------

    public function test_a_restricted_reader_sees_only_their_accounts_and_no_unmatched_line(): void
    {
        $reader = $this->user(User::ROLE_EMPLOYEE);
        $reader->forceFill(['account_scope_mode' => 'restricted'])->save();
        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $reader->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();
        $this->rowOverride($reader, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);

        $this->login($reader);
        $response = $this->getJson(self::EVENTS)->assertOk()->assertJsonPath('meta.total', 1);

        $this->assertSame(['101'], array_column((array) $response->json('items'), 'account_number'));
        $this->assertSame(['Alice'], array_column((array) $this->getJson(self::ACTORS)->json('actors'), 'name'));
    }

    public function test_an_unrestricted_reader_sees_the_unmatched_line_too(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $numbers = array_column((array) $this->getJson(self::EVENTS)->json('items'), 'account_number');
        $this->assertContains(null, $numbers);
    }

    // ---- what a row shows ----------------------------------------------------------

    public function test_a_row_names_the_performer_and_the_observer_separately(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));
        $items = collect((array) $this->getJson(self::EVENTS)->json('items'))->keyBy('operation');

        $pause = $items[Event::OP_SERVICE_PAUSE];
        $this->assertSame('Alice', $pause['performed_by']['name']);
        $this->assertNull($pause['observed_by']);
        // An operation somebody performed through the Extension is not an external change.
        $this->assertFalse($pause['external_change']);
        $this->assertSame('101', $pause['account_number']);
        $this->assertSame('4PBA00000101', $pause['serial_number']);

        $observed = $items[Event::OP_EXTERNAL_PLAN_CHANGE];
        // Made outside LEVANT: the page reads `external_change` to say the
        // performer is unknown and name Carol only as who DETECTED it.
        $this->assertTrue($observed['external_change']);
        $this->assertNull($observed['performed_by']);
        $this->assertSame('Carol', $observed['observed_by']['name']);
        $this->assertSame(['130.00', '65.00'], [$observed['previous_value'], $observed['new_value']]);
        $this->assertFalse($observed['values_hidden']);
    }

    public function test_plan_amounts_are_hidden_from_a_reader_who_may_not_see_financial_values(): void
    {
        $this->rowOverride($this->alice, P::STARLINK_OPERATIONS_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->rowOverride($this->alice, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_DENY);
        $this->login($this->alice);

        $observed = collect((array) $this->getJson(self::EVENTS)->json('items'))->firstWhere('operation', Event::OP_EXTERNAL_PLAN_CHANGE);
        $this->assertNull($observed['previous_value']);
        $this->assertNull($observed['new_value']);
        $this->assertTrue($observed['values_hidden']);
        // The control: a row that is not financial keeps its values.
        $this->assertNotNull(collect((array) $this->getJson(self::EVENTS)->json('items'))->firstWhere('operation', Event::OP_SERVICE_PAUSE)['previous_value']);
    }

    // ---- filters and pages ---------------------------------------------------------

    public function test_newest_first_and_paged_on_the_server(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $first = $this->getJson(self::EVENTS.'?per_page=3')->assertOk()
            ->assertJsonPath('meta.total', 4)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.per_page', 3);
        $this->assertSame(
            [Event::OP_EXTERNAL_PLAN_CHANGE, Event::OP_DATA_SHARING_CHANGE, Event::OP_SERVICE_REACTIVATE],
            array_column((array) $first->json('items'), 'operation'),
        );
        $second = $this->getJson(self::EVENTS.'?per_page=3&page=2')->assertOk();
        $this->assertSame([Event::OP_SERVICE_PAUSE], array_column((array) $second->json('items'), 'operation'));

        $this->getJson(self::EVENTS.'?per_page=101')->assertStatus(422);
    }

    /** @return array<string,array{string,list<string>}> */
    public static function filters(): array
    {
        return [
            'a day' => ['from=2026-09-21&to=2026-09-21', [Event::OP_SERVICE_REACTIVATE]],
            'from a minute' => ['from=2026-09-22T11:00', [Event::OP_EXTERNAL_PLAN_CHANGE, Event::OP_DATA_SHARING_CHANGE]],
            'to a minute' => ['to=2026-09-22T10:59', [Event::OP_SERVICE_REACTIVATE, Event::OP_SERVICE_PAUSE]],
            'to a minute includes that minute' => ['to=2026-09-22T11:00', [Event::OP_DATA_SHARING_CHANGE, Event::OP_SERVICE_REACTIVATE, Event::OP_SERVICE_PAUSE]],
            'the account number' => ['account_number=201', [Event::OP_SERVICE_REACTIVATE]],
            'the serial, any case' => ['serial=4pba00000101', [Event::OP_SERVICE_PAUSE]],
            'the operation' => ['operation='.Event::OP_DATA_SHARING_CHANGE, [Event::OP_DATA_SHARING_CHANGE]],
            'the result' => ['result='.Event::RESULT_FAILURE, [Event::OP_SERVICE_REACTIVATE]],
            'the source' => ['source='.Event::SOURCE_PROVIDER_SYNC, [Event::OP_EXTERNAL_PLAN_CHANGE]],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('filters')]
    public function test_each_filter_narrows_to_its_rows(string $query, array $expected): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->assertSame($expected, array_column((array) $this->getJson(self::EVENTS.'?'.$query)->assertOk()->json('items'), 'operation'));
    }

    /**
     * An operation the Extension's outbox delivered two hours late sits at the
     * hour it was done — in the list, in the order and in the filters — and
     * the arrival is still there for whoever asks why it came late.
     */
    public function test_the_page_shows_orders_and_filters_by_operation_time_not_arrival(): void
    {
        $by = $this->user(User::ROLE_EMPLOYEE);
        $iso = static fn (string $t): string => CarbonImmutable::parse($t)->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->at('2026-09-25 21:00:00', fn () => app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_REACTIVATE, Event::SOURCE_EXTENSION, Event::RESULT_SUCCESS, performedBy: $by,
            clientTime: ClientOperationTime::assess($iso('2026-09-25 21:00:00'), $iso('2026-09-25 21:00:00'), CarbonImmutable::now()),
        ));
        // Done at 20:00, delivered at 22:00: the last to ARRIVE.
        $this->at('2026-09-25 22:00:00', fn () => app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS, performedBy: $by,
            clientTime: ClientOperationTime::assess($iso('2026-09-25 20:00:00'), $iso('2026-09-25 22:00:00'), CarbonImmutable::now()),
        ));
        $this->login($this->user(User::ROLE_ADMIN));

        $day = (array) $this->getJson(self::EVENTS.'?from=2026-09-25&to=2026-09-25')->assertOk()->json('items');
        $this->assertSame([Event::OP_SERVICE_REACTIVATE, Event::OP_SERVICE_PAUSE_CANCELLED], array_column($day, 'operation'), 'ordered by arrival');

        $late = $day[1];
        $this->assertTrue(CarbonImmutable::parse($late['occurred_at'])->equalTo(CarbonImmutable::parse('2026-09-25 20:00:00')));
        $this->assertTrue(CarbonImmutable::parse($late['received_at'])->equalTo(CarbonImmutable::parse('2026-09-25 22:00:00')));
        $this->assertSame(Event::TIME_CLIENT, $late['occurred_at_source']);

        $this->assertSame([Event::OP_SERVICE_PAUSE_CANCELLED], array_column(
            (array) $this->getJson(self::EVENTS.'?from=2026-09-25T19:30&to=2026-09-25T20:30')->assertOk()->json('items'), 'operation'));
        $this->assertSame([], (array) $this->getJson(self::EVENTS.'?from=2026-09-25T21:30&to=2026-09-25T23:59')->assertOk()->json('items'),
            'the filter read the arrival');
    }

    public function test_the_employee_filter_finds_a_performer_and_an_observer(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->assertSame(
            [Event::OP_DATA_SHARING_CHANGE, Event::OP_SERVICE_PAUSE],
            array_column((array) $this->getJson(self::EVENTS.'?user_id='.$this->alice->id)->json('items'), 'operation'),
        );
        $this->assertSame(
            [Event::OP_EXTERNAL_PLAN_CHANGE],
            array_column((array) $this->getJson(self::EVENTS.'?user_id='.$this->carol->id)->json('items'), 'operation'),
        );
        $this->assertSame(['Alice', 'Bob', 'Carol'], array_column((array) $this->getJson(self::ACTORS)->json('actors'), 'name'));
    }

    public function test_the_account_number_is_matched_exactly(): void
    {
        $this->at('2026-09-23 09:00:00', fn () => $this->operation(Event::OP_SERVICE_PAUSE, $this->alice, $this->account('M201', $this->southPlace)));
        $this->login($this->user(User::ROLE_ADMIN));

        $this->assertSame(['201'], array_column((array) $this->getJson(self::EVENTS.'?account_number=201')->json('items'), 'account_number'));
    }

    public function test_a_cancelled_scheduled_stop_is_listed_and_filtered_as_its_own_operation(): void
    {
        $this->at('2026-09-23 10:00:00', fn () => app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_PAUSE_CANCELLED, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $this->n1, performedBy: $this->alice,
        ));
        $this->login($this->user(User::ROLE_ADMIN));

        $response = $this->getJson(self::EVENTS.'?operation='.Event::OP_SERVICE_PAUSE_CANCELLED)->assertOk();
        $this->assertSame([Event::OP_SERVICE_PAUSE_CANCELLED], array_column((array) $response->json('items'), 'operation'));
        $this->assertContains(Event::OP_SERVICE_PAUSE_CANCELLED, (array) $response->json('operations'));
        $this->assertSame('Alice', $response->json('items.0.performed_by.name'));
        $this->assertNull($response->json('items.0.observed_by'));
    }

    /**
     * A sync READING the line stopped is listed as what it is: nobody's
     * operation, never «changed outside LEVANT» — `provider_reading`, not
     * `external_change` — with the person who read it as the observer (#47).
     */
    public function test_a_stop_reading_is_listed_as_a_reading_never_as_an_outside_change(): void
    {
        $this->at('2026-09-23 10:00:00', fn () => app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_SERVICE_STOP_OBSERVED, Event::SOURCE_PROVIDER_SYNC, Event::RESULT_OBSERVED,
            account: $this->n1, observedBy: $this->carol, newValue: 'إيقاف مؤقت',
        ));
        $this->login($this->user(User::ROLE_ADMIN));

        $response = $this->getJson(self::EVENTS.'?operation='.Event::OP_SERVICE_STOP_OBSERVED)->assertOk();
        $this->assertSame([Event::OP_SERVICE_STOP_OBSERVED], array_column((array) $response->json('items'), 'operation'));
        $this->assertContains(Event::OP_SERVICE_STOP_OBSERVED, (array) $response->json('operations'));
        $this->assertTrue($response->json('items.0.provider_reading'));
        $this->assertFalse($response->json('items.0.external_change'));
        $this->assertNull($response->json('items.0.performed_by'));
        $this->assertSame('Carol', $response->json('items.0.observed_by.name'));

        // The control: an outside change is still one, and is not a reading.
        $observed = collect((array) $this->getJson(self::EVENTS)->json('items'))->firstWhere('operation', Event::OP_EXTERNAL_PLAN_CHANGE);
        $this->assertTrue($observed['external_change']);
        $this->assertFalse($observed['provider_reading']);
    }

    public function test_an_unknown_filter_value_is_refused_rather_than_ignored(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->getJson(self::EVENTS.'?operation=delete_everything')->assertStatus(422);
        $this->getJson(self::EVENTS.'?result=maybe')->assertStatus(422);
        $this->getJson(self::EVENTS.'?from=yesterday-ish')->assertStatus(422);
    }

    // ---- helpers ----------------------------------------------------------------

    private function at(string $when, callable $work): void
    {
        CarbonImmutable::setTestNow($when);
        $work();
        CarbonImmutable::setTestNow();
    }

    private function operation(string $operation, User $by, ?StarlinkAccount $account, string $result = Event::RESULT_SUCCESS, string $source = Event::SOURCE_EXTENSION): void
    {
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), $operation, $source, $result,
            account: $account, performedBy: $by,
            previousValue: 'فعال', newValue: 'إيقاف مؤقت',
        );
    }
}
