<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Console\Commands\MarkProviderServiceSchedulesDueCommand as Command;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MarkProviderServiceSchedulesDueCommandTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'accounts:mark-provider-schedules-due';

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-18T12:00:00Z');
        Cache::forget(Command::EVIDENCE_KEY);
        Cache::forget(Command::SUCCESS_KEY);
        Cache::forget(Command::FAILURE_KEY);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_status_missing_is_read_only_even_when_schedule_table_is_unavailable(): void
    {
        Schema::drop('provider_service_schedules');
        $this->artisan(self::NAME, ['--status' => true])->expectsOutputToContain('"last_success":null')->assertSuccessful();
        $this->assertNull(Cache::get(Command::EVIDENCE_KEY));
    }

    public function test_empty_completed_batch_keeps_task_specific_evidence_and_status_reads_it(): void
    {
        $this->artisan(self::NAME)->assertSuccessful();
        $last = Cache::get(Command::SUCCESS_KEY);
        $this->assertSame('completed', $last['status']);
        $this->assertSame(0, $last['count']);
        $this->assertSame(1000, $last['limit']);
        $this->assertSame('2026-11-18T12:00:00+00:00', $last['completed_at']);
        $this->artisan(self::NAME, ['--status' => true])->expectsOutputToContain('"status":"completed"')->assertSuccessful();
        $this->assertSame($last, Cache::get(Command::SUCCESS_KEY));
        $this->artisan(self::NAME)->assertSuccessful();
        $this->assertSame(0, ProviderServiceSchedule::count());
    }

    public function test_failure_evidence_has_no_exception_message_or_account_data_and_lock_releases(): void
    {
        Schema::drop('provider_service_schedules');
        $this->artisan(self::NAME)->assertFailed();
        $last = Cache::get(Command::FAILURE_KEY);
        $this->assertSame('failed', $last['status']);
        $this->assertNull($last['count']);
        $this->assertSame(['status', 'started_at', 'failed_at', 'error_code', 'count', 'remaining_due_count'], array_keys($last));
        $this->assertStringNotContainsString('SELECT', json_encode($last));
        $lock = Cache::lock(Command::LOCK_KEY, 300);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_dry_run_never_replaces_execution_evidence(): void
    {
        $previous = ['status' => 'completed', 'count' => 12];
        Cache::put(Command::EVIDENCE_KEY, $previous, 60);
        $this->artisan(self::NAME, ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($previous, Cache::get(Command::EVIDENCE_KEY));
    }

    public function test_concurrent_manual_execution_is_skipped_without_overwriting_running_evidence(): void
    {
        $lock = Cache::lock(Command::LOCK_KEY, 300);
        $this->assertTrue($lock->get());
        $last = ['status' => 'running', 'started_at' => '2026-11-18T12:00:00+00:00'];
        Cache::put(Command::EVIDENCE_KEY, $last, 60);
        try {
            $this->artisan(self::NAME)->expectsOutputToContain('already running; skipped')->assertSuccessful();
            $this->assertSame($last, Cache::get(Command::EVIDENCE_KEY));
        } finally {
            $lock->release();
        }
    }

    public function test_schedule_lock_expires_after_five_minutes(): void
    {
        $event = Command::schedule(new Schedule);
        $this->assertSame(5, $event->expiresAt);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        $this->assertSame('* * * * *', $event->expression);
    }

    public function test_slow_older_completion_cannot_replace_newer_success_evidence(): void
    {
        $newer = ['status' => 'completed', 'started_at' => '2026-11-18T12:01:00.000000+00:00', 'count' => 77];
        Cache::put(Command::SUCCESS_KEY, $newer, 60);
        $this->artisan(self::NAME)->assertSuccessful();
        $this->assertSame($newer, Cache::get(Command::SUCCESS_KEY));
    }

    public function test_failure_preserves_last_success_and_status_exposes_both(): void
    {
        $success = ['status' => 'completed', 'started_at' => '2026-11-18T11:59:00.000000+00:00', 'count' => 5];
        Cache::put(Command::SUCCESS_KEY, $success, 60);
        Schema::drop('provider_service_schedules');
        $this->artisan(self::NAME)->assertFailed();
        $this->assertSame($success, Cache::get(Command::SUCCESS_KEY));
        $this->artisan(self::NAME, ['--status' => true])->expectsOutputToContain('"status":"failed"')->assertSuccessful();
    }

    public function test_simulated_database_lock_timeout_records_only_generic_failure(): void
    {
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'provider_service_schedules')) {
                throw new QueryException('sqlite', 'SELECT secret_account_identifier FOR UPDATE', [],
                    new \PDOException('SQLSTATE[HY000]: 1205 Lock wait timeout exceeded secret_payload'));
            }
        });
        $this->artisan(self::NAME)->assertFailed();
        $last = Cache::get(Command::FAILURE_KEY);
        $this->assertSame('batch_failed', $last['error_code']);
        $this->assertNull($last['count']);
        $this->assertNull($last['remaining_due_count']);
        $this->assertStringNotContainsString('secret', json_encode($last));
        $this->assertStringNotContainsString('SQL', json_encode($last));
    }

    public function test_status_omits_corrupt_cached_strings_and_invalid_counts(): void
    {
        Cache::put(Command::SUCCESS_KEY, [
            'status' => 'secret-status', 'started_at' => 'secret-date',
            'count' => -1, 'remaining_due_count' => -2, 'scope' => 'secret-scope',
            'error_code' => 'secret-error', 'unexpected' => 'secret-extra',
        ], 60);
        Artisan::call(self::NAME, ['--status' => true]);
        $output = Artisan::output();
        $this->assertStringNotContainsString('secret', $output);
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('count', $decoded['last_success']);
        $this->assertArrayNotHasKey('remaining_due_count', $decoded['last_success']);
    }

    public function test_expired_owner_cannot_release_successor_lock_or_overwrite_its_evidence(): void
    {
        // Array-cache ownership semantics only, not distributed-cache/MySQL proof.
        $old = Cache::lock(Command::LOCK_KEY, 300);
        $this->assertTrue($old->get());
        CarbonImmutable::setTestNow('2026-11-18T12:06:00Z');
        $successor = Cache::lock(Command::LOCK_KEY, 300);
        $this->assertTrue($successor->get());
        $this->assertFalse($old->release());
        $evidence = ['status' => 'started', 'started_at' => '2026-11-18T12:06:00.000000+00:00'];
        Cache::put(Command::EVIDENCE_KEY, $evidence, 600);
        try {
            $this->artisan(self::NAME)->expectsOutputToContain('already running; skipped')->assertSuccessful();
            $this->assertSame($evidence, Cache::get(Command::EVIDENCE_KEY));
            $this->assertNull(Cache::get(Command::SUCCESS_KEY));
            $this->assertNull(Cache::get(Command::FAILURE_KEY));
        } finally {
            $successor->release();
        }
    }
}
