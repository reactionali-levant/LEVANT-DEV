<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

final class ProviderServiceScheduleEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        CarbonImmutable::setTestNow('2026-11-18T12:00:00Z');
        config(['starlink_helper.provider_sync.mode' => 'live', 'starlink_helper.provider_sync.alerts' => false]);
        Http::fake();
        $actor = User::factory()->admin()->create();
        $this->token = $actor->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function submit(?string $end = '2026-12-01T00:00:00Z'): TestResponse
    {
        $payload = $this->payload(['observed_at' => CarbonImmutable::now('UTC')->toISOString()]);
        $payload['service_line']['subscription']['end_date'] = $end;
        $payload['service_line']['subscription']['can_resume_service'] = true;

        return $this->withToken($this->token)->postJson('/api/starlink/operations/provider-sync', $payload);
    }

    public function test_live_import_and_later_cancellation_never_imply_a_stop_or_payment(): void
    {
        $account = $this->account('1300');
        $this->submit()->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('service_end_schedule.state', 'scheduled')
            ->assertJsonPath('service_end_schedule.kind', 'provider_service_end');
        $this->assertSame('scheduled', ProviderServiceSchedule::sole()->state);
        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
        $this->assertSame(0, StarlinkOperationEvent::where('operation', StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED)->count());
        $this->assertSame(0, ReactivationPaymentFollowUp::count());
        CarbonImmutable::setTestNow('2026-11-18T12:00:02Z');
        $this->submit(null)->assertOk()->assertJsonPath('service_end_schedule.state', 'cancelled');
        $this->assertSame('cancelled', ProviderServiceSchedule::sole()->state);
        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
        $this->assertSame(0, ReactivationPaymentFollowUp::count());
        Http::assertNothingSent();
    }

    public function test_shadow_endpoint_never_imports_schedule(): void
    {
        $this->account('1300');
        config(['starlink_helper.provider_sync.mode' => 'shadow']);
        $this->submit()->assertOk()->assertJsonPath('mode', 'shadow')->assertJsonMissingPath('service_end_schedule');
        $this->assertSame(0, ProviderServiceSchedule::count());
    }

    public function test_conflicting_identity_never_imports_schedule(): void
    {
        $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);
        $this->submit()->assertOk()->assertJsonPath('outcome', 'number_collision')->assertJsonMissingPath('service_end_schedule');
        $this->assertSame(0, ProviderServiceSchedule::count());
    }

    public function test_operational_access_denial_never_imports_schedule(): void
    {
        $this->account('1300');
        $this->bindFakeSyncAccess();
        $this->operableAccountIds = [];
        $this->submit()->assertOk()->assertJsonPath('outcome', 'account_not_found')->assertJsonMissingPath('service_end_schedule');
        $this->assertSame(0, ProviderServiceSchedule::count());
    }

    /** Sanitized shape from the authorized 1047 capture, not a global provider policy. */
    public function test_scoped_resume_shape_cancels_and_recancel_restores_but_missing_is_unread(): void
    {
        $account = $this->account('1300');
        $end = '2026-12-12T00:00:00+00:00';
        $this->submitEvidence(['end_date' => $end, 'can_resume_service' => true])->assertOk()
            ->assertJsonPath('service_end_schedule.state', 'scheduled');
        CarbonImmutable::setTestNow('2026-11-18T12:00:01Z');
        $this->submitEvidence([])->assertOk()->assertJsonMissingPath('service_end_schedule');
        $this->assertSame('scheduled', ProviderServiceSchedule::sole()->state);
        CarbonImmutable::setTestNow('2026-11-18T12:00:02Z');
        $this->submitEvidence(['end_date' => null, 'can_resume_service' => false])->assertOk()
            ->assertJsonPath('service_end_schedule.state', 'cancelled');
        $this->assertFalse(ProviderServiceSchedule::sole()->can_resume_service);
        CarbonImmutable::setTestNow('2026-11-18T12:00:03Z');
        $this->submitEvidence(['end_date' => $end, 'can_resume_service' => true])->assertOk()
            ->assertJsonPath('service_end_schedule.state', 'scheduled');
        $this->assertSame('2026-12-12T00:00:00+00:00', ProviderServiceSchedule::sole()->effective_at->toIso8601String());
        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
        $this->assertSame(0, StarlinkOperationEvent::where('operation', StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED)->count());
        $this->assertSame(0, ReactivationPaymentFollowUp::count());
    }

    public function test_standby_is_not_schedule_fulfilment_but_actual_inactive_read_is(): void
    {
        $this->account('1300');
        $end = '2026-12-12T00:00:00+00:00';
        $this->submitEvidence(['end_date' => $end])->assertOk();
        CarbonImmutable::setTestNow('2026-11-18T12:00:01Z');
        $this->submitEvidence(['end_date' => $end, 'is_standby' => true])->assertOk()
            ->assertJsonMissingPath('service_end_schedule');
        $this->assertSame('scheduled', ProviderServiceSchedule::sole()->state);
        $this->assertNull(ProviderServiceSchedule::sole()->confirmed_at);
        $this->assertSame(0, StarlinkOperationEvent::where('operation', StarlinkOperationEvent::OP_SERVICE_STOP_OBSERVED)->count());
        CarbonImmutable::setTestNow('2026-11-18T12:00:02Z');
        $this->submitEvidence(['end_date' => $end, 'active' => false])->assertOk()
            ->assertJsonPath('service_end_schedule.state', 'fulfilled');
        $this->assertNotNull(ProviderServiceSchedule::sole()->confirmed_at);
        $this->assertSame(0, ReactivationPaymentFollowUp::count());
    }

    private function submitEvidence(array $subscription): TestResponse
    {
        $payload = $this->payload(['observed_at' => CarbonImmutable::now('UTC')->toISOString()]);
        $payload['service_line']['subscription'] = array_replace($payload['service_line']['subscription'], [
            'active' => true, 'is_paused' => false, 'is_suspended' => false,
            'is_standby' => false, 'is_standby_pending' => false,
        ], $subscription);

        return $this->withToken($this->token)->postJson('/api/starlink/operations/provider-sync', $payload);
    }
}
