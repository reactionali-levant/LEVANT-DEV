<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkHelper\Services\Telegram\OpsReportTelegramClient;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * The HTTP surface of direct sync: who may call it, what a client may say,
 * and what they are told.
 */
final class ProviderSyncEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private const SYNC = '/api/starlink/operations/provider-sync';

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        config(['starlink_helper.provider_sync.mode' => 'live', 'starlink_helper.provider_sync.alerts' => false]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- who may call it ------------------------------------------------------

    public function test_no_token_is_refused(): void
    {
        $this->postJson(self::SYNC, $this->payload())->assertStatus(401);

        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_a_code_only_token_is_refused(): void
    {
        $user = $this->operator();
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->postJson(self::SYNC, $this->payload())
            ->assertStatus(403)
            ->assertJsonPath('code', 'token_legacy');
    }

    public function test_a_cookie_session_cannot_stand_in_for_a_paired_extension(): void
    {
        $this->account('1300');

        $response = $this->actingAs($this->operator())->postJson(self::SYNC, $this->payload());

        $this->assertContains($response->status(), [401, 403]);
        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_a_person_without_the_operations_permission_is_refused(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);

        $this->syncAs($supervisor, $this->payload())
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');

        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_off_says_so_and_records_nothing(): void
    {
        config(['starlink_helper.provider_sync.mode' => 'off']);
        $this->account('1300');

        $this->syncAs($this->operator(), $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'provider_sync_disabled');

        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    // ---- what a client may say ----------------------------------------------------

    public function test_a_live_sync_writes_and_answers_in_structure(): void
    {
        $account = $this->account('1300');

        $this->syncAs($this->operator(), $this->payload())
            ->assertOk()
            ->assertJsonPath('outcome', 'safe_provider_update')
            ->assertJsonPath('success', true)
            ->assertJsonPath('mode', 'live')
            ->assertJsonPath('applied', true)
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('account.account_number', '1300')
            ->assertJsonPath('next_action', 'none')
            ->assertJsonStructure(['changed_fields', 'changes', 'warnings', 'task', 'conflict']);

        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
    }

    /**
     * «تغيير الباقة» from the Extension (0.10.4) ends in this sync: Starlink has
     * moved the line 100 GB → the open package, and LEVANT still records 65.
     * The panel reads that as a mismatch; the sync brings LEVANT's recorded
     * plan to Starlink's, and the same evidence then reads as synchronized.
     * The approved request is not this sync's to finish: it is still pending,
     * still approved, still the same move, and still offered as the open one.
     */
    public function test_the_sync_after_a_plan_change_brings_levant_level_and_leaves_the_request_open(): void
    {
        $account = $this->account('1300', ['serial_number' => self::SERIAL, 'financial_value_amount' => '65', 'service_status' => 'فعال']);
        $request = IntakeSubmission::create([
            'reference' => 'PLN4242',
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '880100',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'priority' => 'normal',
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
        $operator = $this->operator();
        $token = $operator->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
        $panel = fn (): TestResponse => $this->withToken($token)->postJson('/api/starlink/operations/account-context', [
            'alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria1300@shamstar.site']],
            'dish_serial_number' => self::SERIAL,
            'product_id' => self::UNLIMITED,
            'product_description' => 'Roam - Unlimited',
        ])->assertOk();

        $before = $panel();
        $this->assertSame('unlimited', $before->json('provider_plan.package'));
        $this->assertSame('100gb', $before->json('account.details.plan.package'), 'the fixture is not a mismatch');

        $this->syncAs($operator, $this->payload())->assertOk()->assertJsonPath('success', true);

        $after = $panel();
        $this->assertSame('unlimited', $after->json('account.details.plan.package'));
        $this->assertSame($after->json('provider_plan.package'), $after->json('account.details.plan.package'), 'still a mismatch after the sync');
        $this->assertSame('130.00', (string) $account->fresh()->financial_value_amount);

        $fresh = $request->fresh();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status, 'the sync finished the request');
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertEquals(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload);
        $this->assertSame('PLN4242', $after->json('account.details.open_plan_change.reference'));
    }

    /** @return array<string,array{string,array<string,mixed>}> */
    public static function derivedKeys(): array
    {
        return [
            'account number at the top' => ['account_number', ['account_number' => '1300']],
            'levent number at the top' => ['levent_account_number', ['levent_account_number' => '1300']],
            'device type inside the terminal' => ['service_line.terminal.device_type', ['service_line' => ['terminal' => [
                'dish_serial_number' => self::SERIAL, 'device_type' => 'mini',
            ]]]],
            'service status inside the subscription' => ['service_line.subscription.service_status', ['service_line' => ['subscription' => [
                'active' => true, 'service_status' => 'فعال',
            ]]]],
            'plan value on the account' => ['account.financial_value_amount', ['account' => ['financial_value_amount' => '130']]],
            'a billing mailbox to write' => ['billing.billing_account', ['billing' => ['billing_account' => 'bg.13']]],
            'a hierarchy id' => ['classification_id', ['classification_id' => 1]],
            'an allocation state' => ['allocation_status', ['allocation_status' => 'available']],
            'an outcome' => ['outcome', ['outcome' => 'exact_match']],
        ];
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('derivedKeys')]
    public function test_a_server_derived_key_is_refused_by_name_and_nothing_runs(string $path, array $overrides): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);

        $this->syncAs($this->operator(), $this->payload($overrides))
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonStructure(['errors' => [$path]]);

        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_another_snapshot_version_is_refused_clearly(): void
    {
        $this->account('1300');

        $this->syncAs($this->operator(), $this->payload(['snapshot_version' => 2]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'provider_sync_snapshot_unsupported')
            ->assertJsonPath('supported_version', ProviderSnapshot::VERSION);
    }

    public function test_a_payload_with_no_version_is_not_read_as_this_one(): void
    {
        $payload = $this->payload();
        unset($payload['snapshot_version']);

        $this->syncAs($this->operator(), $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function malformed(): array
    {
        return [
            'an operation id that is not a uuid' => [['client_operation_id' => 'abc']],
            'a read error carrying a url' => [['read_errors' => [['source' => 'billing', 'reason' => 'https://api.starlink.com/x?token=1']]]],
            'a read error from an unknown source' => [['read_errors' => [['source' => 'cookies', 'reason' => 'x']]]],
            'an identifier with spaces' => [['service_line' => ['terminal' => ['dish_serial_number' => '4PBA 0680']]]],
            'a selected terminal that is missing' => [['service_line' => ['terminal_status' => 'selected', 'terminal' => null]]],
            'a billing day out of range' => [['billing' => ['billing_day_of_month' => 40]]],
            'no observation time' => [['observed_at' => null]],
            'a suspension category in words' => [['suspensions' => ['categories' => ['past due'], 'read_error' => null]]],
            'a suspension read error carrying a url' => [['suspensions' => ['categories' => null, 'read_error' => 'https://x?token=1']]],
        ];
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('malformed')]
    public function test_malformed_evidence_is_refused(array $overrides): void
    {
        $this->account('1300');

        $this->syncAs($this->operator(), $this->payload($overrides))
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_a_snapshot_built_by_the_shipped_extension_module_is_accepted(): void
    {
        /*
         * The two halves' own tests cannot see a field renamed on one side;
         * this can. The shipped `provider-snapshot.js` builds the snapshot under
         * Node, and the real endpoint must read it — a non-active line, a Roam
         * 100GB plan, billing day 13.
         */
        $account = $this->account('1300', [
            'service_status' => 'فعال',
            'financial_value_amount' => '130.00',
            'billing_account' => 'bg.13',
        ]);
        $operation = (string) Str::uuid();

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/ops-provider-snapshot-emit.mjs'))
            .' '.escapeshellarg(base_path('extension')).' '.escapeshellarg($operation).' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        $snapshot = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);

        $this->syncAs($this->operator(), $snapshot)
            ->assertOk()
            ->assertJsonPath('outcome', 'safe_provider_update')
            ->assertJsonPath('warnings', []);

        $fresh = $account->fresh();
        $this->assertSame('إيقاف مؤقت', $fresh->service_status);
        $this->assertSame('65.00', (string) $fresh->financial_value_amount);
        $this->assertSame(self::SERIAL, $fresh->serial_number);
        $this->assertSame('KIT406770602WWC', $fresh->kit_number);
        $this->assertSame('CUSTOMER NAME', $fresh->account_name);
        $this->assertStringStartsWith('2026-09-13', (string) $fresh->getRawOriginal('payment_due_date'));
        $this->assertSame($operation, ProviderSyncRun::query()->sole()->client_operation_id);
    }

    /**
     * The billing hold across both halves: the shipped module reads Starlink's
     * category beside the suspended line (M176's shape), and the real endpoint
     * keeps LEVANT's status and tells the employee why (team lead, 2026-11-14).
     */
    public function test_a_billing_hold_built_by_the_shipped_module_keeps_levant_status(): void
    {
        $account = $this->account('1300', ['service_status' => 'فعال', 'financial_value_amount' => '130.00', 'billing_account' => 'bg.13']);

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/ops-provider-snapshot-emit.mjs'))
            .' '.escapeshellarg(base_path('extension')).' '.escapeshellarg((string) Str::uuid()).' - billing-hold 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
        $snapshot = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['categories' => [1], 'read_error' => null], $snapshot['suspensions']);

        $this->syncAs($this->operator(), $snapshot)->assertOk()
            ->assertJsonPath('warnings', [ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED]);

        $this->assertSame('فعال', $account->fresh()->service_status, 'a billing hold was written as a pause');
        $this->assertSame(
            [StarlinkOperationEvent::OP_EXTERNAL_PLAN_CHANGE, StarlinkOperationEvent::OP_SERVICE_BILLING_SUSPENSION_OBSERVED],
            StarlinkOperationEvent::query()->where('source', StarlinkOperationEvent::SOURCE_PROVIDER_SYNC)->orderBy('id')->pluck('operation')->all(),
        );
    }

    /**
     * A suspension LEVANT cannot confirm, across both halves: the shipped
     * module reads a manual hold (category 3) beside the suspended line, and
     * the real endpoint keeps LEVANT's status — no pause, no service — tells
     * the employee so, and keeps the suspension as its own reading (owner,
     * 2026-11-15). The same read from an extension before 0.22.0, which sends
     * no categories, is the same answer, with the one warning such an
     * extension can word: «تعذّرت قراءة حالة الخدمة — لم تُعدَّل الحالة.»
     */
    public function test_an_unconfirmed_suspension_built_by_the_shipped_module_keeps_levant_status_for_any_extension(): void
    {
        $account = $this->account('1300', ['service_status' => 'فعال', 'financial_value_amount' => '130.00', 'billing_account' => 'bg.13']);

        foreach (['0.22.1' => true, '0.21.6' => false] as $version => $readsCategories) {
            $output = [];
            $exit = 1;
            exec('node '.escapeshellarg(base_path('tests/Support/ops-provider-snapshot-emit.mjs'))
                .' '.escapeshellarg(base_path('extension')).' '.escapeshellarg((string) Str::uuid()).' - manual-hold 2>&1', $output, $exit);
            $this->assertSame(0, $exit, implode("\n", $output));
            $snapshot = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['categories' => [3], 'read_error' => null], $snapshot['suspensions']);
            $snapshot['extension_version'] = $version;
            if (! $readsCategories) {
                unset($snapshot['suspensions']);
            }

            $this->syncAs($this->operator(), $snapshot)->assertOk()
                ->assertJsonPath('warnings', [ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE]);
            $this->assertSame('فعال', $account->fresh()->service_status, "{$version}: an unconfirmed suspension was written as a pause");
        }

        $reading = StarlinkOperationEvent::query()->where('operation', StarlinkOperationEvent::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED)->sole();
        $this->assertSame(['other_category', '3'], [$reading->details['suspension_evidence'] ?? null, $reading->details['suspension_categories'] ?? null]);
        $this->assertSame(0, StarlinkOperationEvent::query()->whereIn('operation', [StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED, StarlinkOperationEvent::OP_EXTERNAL_SERVICE_STATE])->count());
    }

    public function test_the_shipped_modules_correlation_explains_its_own_operation(): void
    {
        /*
         * The correlation crosses three hands — the snapshot module, the
         * worker's rebuild and the server's request — and a name changed on
         * any one of them would leave every change "unexplained". The shipped
         * module carries it; the pause it names explains the stop, and the
         * plan change nobody recorded is still observed.
         */
        $account = $this->account('1300', ['service_status' => 'فعال', 'financial_value_amount' => '130.00']);
        $operator = $this->operator();
        $correlation = (string) Str::uuid();
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), StarlinkOperationEvent::OP_SERVICE_PAUSE, StarlinkOperationEvent::SOURCE_STARLINK_UI,
            StarlinkOperationEvent::RESULT_SUCCESS, account: $account, performedBy: $operator, correlationId: $correlation,
            // The stamps a live Extension sends; an untrusted time explains nothing.
            clientTime: ClientOperationTime::assess($now = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'), $now, CarbonImmutable::now()),
        );

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/ops-provider-snapshot-emit.mjs'))
            .' '.escapeshellarg(base_path('extension')).' '.escapeshellarg((string) Str::uuid())
            .' '.escapeshellarg($correlation).' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
        $snapshot = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($correlation, $snapshot['correlation_id']);

        $this->syncAs($operator, $snapshot)->assertOk()->assertJsonPath('outcome', 'safe_provider_update');

        // The pause explains the stop, so the only outside change is the plan;
        // the stop the sync read is kept as a reading, never as an outside
        // change (#47).
        $this->assertSame(
            [StarlinkOperationEvent::OP_EXTERNAL_PLAN_CHANGE, StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED],
            StarlinkOperationEvent::query()->where('source', StarlinkOperationEvent::SOURCE_PROVIDER_SYNC)->orderBy('id')->pluck('operation')->all(),
        );
    }

    // ---- retries ------------------------------------------------------------------

    public function test_a_resent_operation_replays(): void
    {
        $this->account('1300');
        $user = $this->operator();
        $payload = $this->payload();

        $this->syncAs($user, $payload)->assertOk()->assertJsonPath('replayed', false);
        $this->syncAs($user, $payload)->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('outcome', 'safe_provider_update');
    }

    public function test_a_reused_operation_id_is_refused(): void
    {
        $this->account('1300');
        $user = $this->operator();
        $payload = $this->payload();
        $this->syncAs($user, $payload)->assertOk();

        $payload['service_line']['subscription']['active'] = false;

        $this->syncAs($user, $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'provider_sync_operation_reused');
    }

    // ---- what the person is told ------------------------------------------------------

    /**
     * The Extension rule: an operator syncs an account outside their website
     * scope — and is not told what LEVANT held before.
     *
     * This asserted that such an account read as `account_not_found`. The
     * owner ruled (2026-09-26) that `starlink-operations.use` reaches every
     * account through the Extension, so the sync now runs and writes. What the
     * operator is TOLD stays bounded by their website visibility: the new
     * values (read from Starlink by them) are shown, LEVANT's previous ones
     * are not.
     */
    public function test_an_account_outside_the_website_scope_is_synced_without_its_previous_values(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD INTERNAL NAME']);
        $user = $this->scopedOperator();

        $response = $this->syncAs($user, $this->payload())
            ->assertOk()
            ->assertJsonPath('outcome', 'safe_provider_update')
            ->assertJsonPath('account.account_number', '1300');

        $this->assertSame('CUSTOMER NAME', $account->fresh()->account_name);
        $name = collect($response->json('changes'))->firstWhere('field', 'account_name');
        $this->assertSame(['field' => 'account_name', 'to' => 'CUSTOMER NAME'], $name);
        $this->assertStringNotContainsString('OLD INTERNAL NAME', (string) $response->getContent());

        // The website scope did not move.
        $this->assertFalse(
            app(AccountScopeResolver::class)->apply(StarlinkAccount::query()->whereKey($account->id), $user)->exists(),
        );
    }

    public function test_an_account_inside_the_website_scope_shows_its_previous_values(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD NAME']);
        $user = $this->scopedOperator();
        $this->grantAccount($user, $account);

        $response = $this->syncAs($user, $this->payload())->assertOk();

        $this->assertSame(
            ['field' => 'account_name', 'from' => 'OLD NAME', 'to' => 'CUSTOMER NAME'],
            collect($response->json('changes'))->firstWhere('field', 'account_name'),
        );
    }

    public function test_without_the_operations_permission_nothing_is_synced_even_inside_the_scope(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $user = $this->operator();
        DB::table('platform_user_permissions')->updateOrInsert(
            [
                'user_id' => $user->id,
                'permission_id' => DB::table('platform_permissions')->where('key', PlatformPermissionService::STARLINK_OPERATIONS_USE)->value('id'),
            ],
            ['effect' => PlatformPermissionService::EFFECT_DENY, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );

        $this->syncAs($user, $this->payload())->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->assertSame('OLD', $account->fresh()->account_name);
        $this->assertSame(0, ProviderSyncRun::query()->count());
    }

    public function test_the_other_account_in_a_conflict_is_not_named_outside_the_scope(): void
    {
        $user = $this->scopedOperator();
        $mine = $this->account('1300');
        $this->grantAccount($user, $mine);
        $this->account('987654', ['serial_number' => self::SERIAL]);

        $response = $this->syncAs($user, $this->payload())
            ->assertOk()
            ->assertJsonPath('outcome', 'number_collision')
            ->assertJsonPath('conflict.accounts.0.account_number', null);

        $this->assertStringNotContainsString('987654', (string) $response->getContent());
    }

    public function test_the_other_account_is_named_when_it_is_in_scope(): void
    {
        $this->account('1300');
        $this->account('987654', ['serial_number' => self::SERIAL]);

        $this->syncAs($this->operator(), $this->payload())
            ->assertOk()
            ->assertJsonPath('outcome', 'number_collision')
            ->assertJsonPath('conflict.accounts.0.account_number', '987654');
    }

    public function test_the_plan_value_is_not_shown_to_somebody_who_may_not_read_it(): void
    {
        $this->account('1300', ['financial_value_amount' => '65.00']);
        $user = $this->operator();
        $this->assertFalse(app(AccountCapabilities::class)->canViewSensitive($user), 'fixture: an employee without the financial field');

        $response = $this->syncAs($user, $this->payload())->assertOk();

        $plan = collect($response->json('changes'))->firstWhere('field', 'financial_value_amount');
        $this->assertSame(['field' => 'financial_value_amount'], $plan);
        $this->assertStringNotContainsString('130.00', (string) $response->getContent());
    }

    public function test_capabilities_tell_the_extension_what_this_server_supports(): void
    {
        config(['starlink_helper.provider_sync.mode' => 'shadow', 'starlink_helper.ops_report.full_telegram' => true]);
        $user = $this->operator();
        $token = $user->createToken('ops', [PairingService::TOKEN_ABILITY, PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/starlink/operations/capabilities')
            ->assertOk()
            ->assertJsonPath('provider_sync.mode', 'shadow')
            ->assertJsonPath('provider_sync.snapshot_version', ProviderSnapshot::VERSION)
            ->assertJsonPath('ops_report.full_telegram', true);
    }

    public function test_capabilities_report_off_for_an_unrecognised_mode(): void
    {
        config(['starlink_helper.provider_sync.mode' => 'yes']);
        $user = $this->operator();
        $token = $user->createToken('ops', [PairingService::TOKEN_ABILITY, PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/starlink/operations/capabilities')
            ->assertJsonPath('provider_sync.mode', 'off');
    }

    // ---- alerts ---------------------------------------------------------------------

    public function test_a_finding_is_announced_once_without_values_when_alerts_are_on(): void
    {
        $this->enableAlerts();
        $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);
        $user = $this->operator();
        $payload = $this->payload();

        $this->syncAs($user, $payload)->assertOk()->assertJsonPath('outcome', 'number_collision');
        $this->syncAs($user, $payload)->assertOk()->assertJsonPath('replayed', true);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request): bool {
            $text = (string) ($request->data()['text'] ?? '');

            return str_contains($text, '1300')
                && ! str_contains($text, '1301')
                && ! str_contains($text, self::SERIAL)
                && ! str_contains($text, 'number_collision');
        });
    }

    public function test_a_clean_sync_announces_nothing(): void
    {
        $this->enableAlerts();
        $this->account('1300');

        $this->syncAs($this->operator(), $this->payload())->assertOk()->assertJsonPath('success', true);

        Http::assertNothingSent();
    }

    public function test_alerts_off_announces_nothing(): void
    {
        $this->enableAlerts();
        config(['starlink_helper.provider_sync.alerts' => false]);
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->syncAs($this->operator(), $this->payload())->assertOk()->assertJsonPath('outcome', 'number_mismatch');

        Http::assertNothingSent();
    }

    public function test_a_failed_alert_changes_nothing_about_the_answer(): void
    {
        $this->enableAlerts(status: 500);
        $this->account('1301', ['serial_number' => self::SERIAL]);

        $this->syncAs($this->operator(), $this->payload())->assertOk()->assertJsonPath('outcome', 'number_mismatch');
    }

    // ---- helpers ----------------------------------------------------------------------

    /** @param array<string,mixed> $payload */
    private function syncAs(User $user, array $payload): TestResponse
    {
        $token = $user->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;

        return $this->withToken($token)->postJson(self::SYNC, $payload);
    }

    private function enableAlerts(int $status = 200): void
    {
        config([
            'starlink_helper.provider_sync.alerts' => true,
            'starlink_helper.ops_report.bot_token' => '123456:TEST',
            'starlink_helper.ops_report.chat_id' => '-100123',
        ]);
        $this->app->forgetInstance(OpsReportTelegramClient::class);
        Http::fake(['*' => Http::response(['ok' => $status === 200, 'result' => ['message_id' => 7]], $status)]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->saveQuietly();

        return $user->fresh();
    }

    private function operator(): User
    {
        return $this->user(User::ROLE_EMPLOYEE);
    }

    /** An employee narrowed to one Classification that holds none of the fixtures. */
    private function scopedOperator(): User
    {
        $user = $this->operator();
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', PlatformPermissionService::ACCOUNTS_VIEW_ALL)
            ->delete();

        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'classification_id' => Classification::create(['name' => 'شركة أخرى'])->id,
            'granted_at' => now(),
            'granted_by_user_id' => $user->id,
        ])->save();

        return $user->fresh();
    }

    private function grantAccount(User $user, StarlinkAccount $account): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'starlink_account_id' => $account->id,
            'granted_at' => now(),
            'granted_by_user_id' => $user->id,
        ])->save();
    }
}
