<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationApprovalService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MySqlActivationConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires disposable MySQL 8.0.46.');
        }
        config()->set('starlink_intake.activation_workflow.enabled', true);
    }

    /**
     * Restated for Activation V2: the queue is gone, so what real MySQL row
     * locks must preserve is the active-job model — one job per account, one
     * active attempt per serial, nothing written to the account row at
     * binding, and an empty pool refusing instead of parking a waiting job.
     */
    public function test_real_row_locks_preserve_the_v2_binding_invariants(): void
    {
        $version = (string) DB::scalar('SELECT VERSION()');
        $this->assertStringStartsWith('8.0.46', $version);
        $this->validSettings();

        // Two simultaneous approvals with distinct serials take the two
        // lowest-id ready accounts, and neither account row is written.
        [$party, $supervisor] = $this->classification('مدارس التزامن الأولى', '710');
        $first = $this->account($party, 'M510', 10);
        $second = $this->account($party, 'M520', 20);
        $unused = $this->account($party, 'M530', 30);
        $submissionA = $this->submission($party, 'MYSQLA001', 'M1HT12345678');
        $submissionB = $this->submission($party, 'MYSQLA002', 'M1HT12345679');

        $results = $this->approveConcurrently([$submissionA->id, $submissionB->id], $supervisor->id);
        $this->assertSame(['approved', 'approved'], $this->statuses($results));
        $allocated = IntakeActivationJob::whereIn('submission_id', [$submissionA->id, $submissionB->id])
            ->orderBy('starlink_account_id')->pluck('starlink_account_id')->all();
        $this->assertSame([$first->id, $second->id], $allocated);
        foreach ([$first, $second, $unused] as $account) {
            $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status, 'binding wrote the account row');
            $this->assertNull($account->fresh()->serial_number);
        }

        // With one ready account, exactly one approval binds it; the loser is
        // refused cleanly and its submission stays approvable — no waiting job.
        [$scarceParty, $scarceSupervisor] = $this->classification('مدارس التزامن الثانية', '711');
        $only = $this->account($scarceParty, 'M610', 10);
        $submissionC = $this->submission($scarceParty, 'MYSQLB001', 'M1HT22345671');
        $submissionD = $this->submission($scarceParty, 'MYSQLB002', 'M1HT22345672');

        $scarceResults = $this->approveConcurrently([$submissionC->id, $submissionD->id], $scarceSupervisor->id);
        $this->assertSame(['approved', 'no_stock'], $this->statuses($scarceResults));
        $scarceJobs = IntakeActivationJob::whereIn('submission_id', [$submissionC->id, $submissionD->id])->get();
        $this->assertCount(1, $scarceJobs);
        $this->assertSame(ActivationStatus::Pending, $scarceJobs->first()->status);
        $this->assertSame($only->id, $scarceJobs->first()->starlink_account_id);
        $this->assertSame(
            0,
            IntakeActivationJob::where('status', ActivationStatus::WaitingForAccount->value)->count(),
            'a waiting job was created for the no-stock case',
        );

        // Replaying the same approval concurrently creates exactly one job.
        [$sameParty, $sameSupervisor] = $this->classification('مدارس نفس الطلب', '712');
        $this->account($sameParty, 'M620', 10);
        $sameSubmission = $this->submission($sameParty, 'MYSQLC001', 'M1HT32345671');
        $sameResults = $this->approveConcurrently([$sameSubmission->id, $sameSubmission->id], $sameSupervisor->id);
        $this->assertSame(['already_handled', 'approved'], $this->statuses($sameResults));
        $this->assertSame(1, IntakeActivationJob::where('submission_id', $sameSubmission->id)->count());

        // Two DIFFERENT submissions carrying the SAME previously unknown
        // serial must not both bind stock: whichever check the timing lands
        // on — the in-flight probe or the unique (identifier_value,
        // active_slot) backstop — exactly one active job exists afterwards.
        [$dupParty, $dupSupervisor] = $this->classification('مدارس نفس السيريال', '714');
        $this->account($dupParty, 'M630', 10);
        $this->account($dupParty, 'M640', 20);
        $submissionE = $this->submission($dupParty, 'MYSQLE001', 'M1HT42345671');
        $submissionF = $this->submission($dupParty, 'MYSQLE002', 'M1HT42345671');

        $dupResults = $this->statuses($this->approveConcurrently([$submissionE->id, $submissionF->id], $dupSupervisor->id));
        $this->assertContains('approved', $dupResults);
        $this->assertSame(1, array_count_values($dupResults)['approved'] ?? 0, 'the same serial bound stock twice');
        $this->assertSame(
            1,
            IntakeActivationJob::where('identifier_value', 'M1HT42345671')->where('active_slot', 1)->count(),
        );

        // A failure after approval/package/job writes rolls the whole
        // transaction back: the only ready account has an invalid mini number.
        [$failureParty, $failureSupervisor] = $this->classification('مدارس التراجع', '713');
        $invalid = $this->account($failureParty, '500', 10); // invalid mini account number
        $failureSubmission = $this->submission($failureParty, 'MYSQLD001', 'M1HT52345671');
        $failure = app(ActivationApprovalService::class)->approve(
            $failureSupervisor,
            $failureSubmission->id,
            ActivationPackage::OneHundredGb,
        );
        $this->assertSame('operational_error', $failure->status);
        $failureSubmission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $failureSubmission->approval_status);
        $this->assertNull($failureSubmission->package);
        $this->assertNull($failureSubmission->approved_at);
        $this->assertSame(0, IntakeActivationJob::where('submission_id', $failureSubmission->id)->count());
        $this->assertSame('جاهز للتفعيل', $invalid->fresh()->service_status);

        // Global relational invariants after every concurrent scenario.
        $duplicateSubmissionJobs = DB::table('intake_activation_jobs')->where('active_slot', 1)
            ->select('submission_id')->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('submission_id')->havingRaw('COUNT(*) > 1')->get()->count();
        $duplicateAccountJobs = DB::table('intake_activation_jobs')->where('active_slot', 1)
            ->whereNotNull('starlink_account_id')->select('starlink_account_id')->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('starlink_account_id')->havingRaw('COUNT(*) > 1')->get()->count();
        $duplicateIdentifierJobs = DB::table('intake_activation_jobs')->where('active_slot', 1)
            ->select('identifier_value')->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('identifier_value')->havingRaw('COUNT(*) > 1')->get()->count();

        $this->assertSame(0, $duplicateSubmissionJobs);
        $this->assertSame(0, $duplicateAccountJobs);
        $this->assertSame(0, $duplicateIdentifierJobs);
        // V2 never writes the retired reservation state.
        $this->assertSame(0, StarlinkAccount::where('allocation_status', AllocationStatus::Reserved->value)->count());
    }

    /** @return array{IntakeParty,IntakePartySupervisor} */
    private function classification(string $name, string $telegramId): array
    {
        $party = IntakeParty::create(['name' => $name]);
        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'name' => 'Supervisor '.$telegramId,
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);

        return [$party, $supervisor];
    }

    private function account(IntakeParty $party, string $number, int $order): StarlinkAccount
    {
        // $order survives in the signature so call sites read unchanged; V2
        // ready stock is ordered by id and the parameter decides nothing.
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini',
            'intake_party_id' => $party->id,
            'service_status' => 'جاهز للتفعيل',
        ])->saveQuietly();

        return $account;
    }

    private function submission(IntakeParty $party, string $reference, string $identifier): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference,
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'holder_name' => 'Ahmad Ali',
            'entity' => 'شركة الاختبار',
            'distribution_place' => 'مستودع دمشق',
            'device_type' => 'mini',
            'sender_telegram_id' => '500',
            'party_id' => $party->id,
            'party_name_snapshot' => $party->name,
            'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
    }

    /** @param list<int> $submissionIds
     * @return list<array<string,mixed>>
     */
    private function approveConcurrently(array $submissionIds, int $supervisorId): array
    {
        $startAt = microtime(true) + 0.8;
        $processes = [];
        $resultFiles = [];
        foreach ($submissionIds as $index => $submissionId) {
            $resultFile = tempnam(sys_get_temp_dir(), 'phase2-mysql-result-');
            $resultFiles[] = $resultFile;
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-activation-approval.php'),
                (string) $submissionId,
                (string) $supervisorId,
                $resultFile,
                (string) $startAt,
            ]));
            $pipes = [];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process, 'Failed to start approval worker '.$index);
            $processes[] = [$process, $pipes];
        }

        $results = [];
        foreach ($processes as $index => [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $this->assertSame(0, $exit, "Worker {$index} failed. stdout={$stdout} stderr={$stderr}");
            $payload = json_decode((string) file_get_contents($resultFiles[$index]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue((bool) ($payload['ok'] ?? false), json_encode($payload));
            $results[] = $payload;
            @unlink($resultFiles[$index]);
        }

        return $results;
    }

    /** @param list<array<string,mixed>> $results
     * @return list<string>
     */
    private function statuses(array $results): array
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        return $statuses;
    }

    private function validSettings(): void
    {
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001',
            'billing_group_topic_id' => 20,
        ])->save();
    }
}
