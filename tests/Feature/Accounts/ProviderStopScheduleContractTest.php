<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkHelper\Http\Requests\SyncProviderSnapshotRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

final class ProviderStopScheduleContractTest extends TestCase
{
    public function test_optional_schedule_evidence_preserves_presence_and_digest(): void
    {
        $make = static fn (array $sub) => ProviderSnapshot::fromValidated(['service_line' => ['subscription' => $sub]]);
        $old = $make([]);
        foreach (['bad', '2026-12-18', '2026-02-30T00:00:00Z', '2026-12-18T00:00:00'] as $bad) {
            $snapshot = $make(['end_date' => $bad]);
            self::assertArrayNotHasKey('end_date', $snapshot->subscription);
            self::assertSame($old->digest(), $snapshot->digest());
        }
        $absent = $make(['end_date' => null, 'can_resume_service' => false]);
        self::assertArrayHasKey('end_date', $absent->subscription);
        self::assertNull($absent->subscription['end_date']);
        self::assertFalse($absent->subscription['can_resume_service']);
        self::assertNotSame($old->digest(), $absent->digest());
        $utc = $make(['end_date' => '2026-12-18T00:00:00Z']);
        $offset = $make(['end_date' => '2026-12-18T03:00:00+03:00']);
        self::assertSame('2026-12-18T00:00:00.000000Z', $utc->subscription['end_date']);
        self::assertSame($utc->digest(), $offset->digest());
        self::assertArrayNotHasKey('can_resume_service', $utc->subscription);
    }

    public function test_request_rejects_undated_or_malformed_schedule_evidence(): void
    {
        $key = 'service_line.subscription.end_date';
        $rules = [$key => SyncProviderSnapshotRequest::evidenceRules()[$key]];
        foreach (['bad', '2026-12-18', '2026-02-30T00:00:00Z', '2026-12-18T00:00:00'] as $bad) {
            self::assertTrue(Validator::make(['service_line' => ['subscription' => ['end_date' => $bad]]], $rules)->fails(), $bad);
        }
        foreach ([null, '2026-12-18T03:00:00+03:00'] as $valid) {
            self::assertFalse(Validator::make(['service_line' => ['subscription' => ['end_date' => $valid]]], $rules)->fails());
        }
        self::assertFalse(Validator::make([], $rules)->fails());
    }
}
