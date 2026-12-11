<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «تحويل الطلب» → «تغيير الباقة» under the request's row lock, on MySQL.
 *
 * The pair a conversion writes must be derived AFTER the lock is granted —
 * from the account as it is when nothing else holds the request — and held to
 * the pair the Operator's preview showed. SQLite takes turns on one
 * connection and cannot show it. Here the test holds the request row on its
 * own connection, a conversion runs in another OS process and waits on that
 * lock, and the test changes the account before letting go.
 *
 * A derivation moved in front of the lock reads the plan the preview showed,
 * passes the comparison, and writes a change the account no longer means:
 * the first test fails on exactly that.
 */
final class MySqlPlanChangeConversionConcurrencyTest extends TestCase
{
    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private IntakeOperator $operator;

    private IntakeSubmission $request;

    private StarlinkAccount $account;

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
        $this->truncateEverything();

        $classification = Classification::create(['name' => 'شركة الشام']);
        $user = User::factory()->create(['telegram_chat_id' => '882300']);
        $this->operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '882300', 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$classification->id]);
        IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'المشرف',
            'telegram_id' => '882200',
            'is_active' => true,
        ]);

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'financial_value_amount' => '65.00',
            'classification_id' => $classification->id,
        ])->saveQuietly();

        $this->request = IntakeSubmission::create([
            'reference' => 'RACEP1', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '882100', 'status' => 'pending', 'approval_status' => 'not_required',
            'priority' => 'normal', 'payload' => ['problem' => 'بطء'], 'classification_id' => $classification->id,
            'owner_operator_id' => $this->operator->id,
        ]);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_the_pair_is_derived_after_the_lock_from_the_account_as_it_then_is(): void
    {
        DB::beginTransaction();
        try {
            // Match the real sync/completion lock order: account before request.
            DB::select('SELECT id FROM starlink_accounts WHERE id = ? FOR UPDATE', [$this->account->id]);
            DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$this->request->id]);
            // The preview showed 100 GB → open; the worker carries that.
            $worker = $this->spawn('unlimited');
            $this->awaitLockWait();

            // A live sync lands while the conversion waits.
            DB::update('UPDATE starlink_accounts SET financial_value_amount = ? WHERE id = ?', ['130.00', $this->account->id]);
        } finally {
            DB::commit();
        }

        $this->assertSame('intent_changed', $this->collect($worker), 'a pair derived before the lock was written');
        $this->assertSame('fault', $this->request->fresh()->command);
        $this->assertSame(['problem' => 'بطء'], $this->request->fresh()->payload);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    public function test_control_an_unchanged_account_converts_once_the_lock_is_free(): void
    {
        DB::beginTransaction();
        try {
            // Match the real sync/completion lock order: account before request.
            DB::select('SELECT id FROM starlink_accounts WHERE id = ? FOR UPDATE', [$this->account->id]);
            DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$this->request->id]);
            $worker = $this->spawn('unlimited');
            $this->awaitLockWait();
        } finally {
            DB::commit();
        }

        $this->assertSame('converted', $this->collect($worker));
        $fresh = $this->request->fresh();
        $this->assertSame('plan_change', $fresh->command);
        // By key: MySQL re-sorts a JSON object's keys on storage.
        $this->assertEquals(['current_package' => '100gb', 'target_package' => 'unlimited'], $fresh->payload);
    }

    public function test_a_completion_staged_while_the_conversion_waits_wins_and_nothing_converts(): void
    {
        DB::beginTransaction();
        try {
            // Match the real sync/completion lock order: account before request.
            DB::select('SELECT id FROM starlink_accounts WHERE id = ? FOR UPDATE', [$this->account->id]);
            DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$this->request->id]);
            $worker = $this->spawn('unlimited');
            $this->awaitLockWait();

            // What `CompletionCardService::open()` writes under the same lock.
            (new IntakeCompletionDraft)->forceFill([
                'submission_id' => $this->request->id,
                'operator_telegram_id' => '882300',
                'target_status' => IntakeSubmission::STATUS_DONE,
            ])->save();
        } finally {
            DB::commit();
        }

        $this->assertSame('draft_staged', $this->collect($worker));
        $this->assertSame('fault', $this->request->fresh()->command);
        $this->assertSame(0, IntakeSubmissionConversion::query()->count());
    }

    // ---- helpers -------------------------------------------------------------

    /** Until another session waits on a row lock, or ten seconds pass. */
    private function awaitLockWait(): void
    {
        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            if ((int) DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits')->n > 0) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('the conversion never waited on the request lock');
    }

    /** @return array{0:resource,1:array<int,resource>,2:string} */
    private function spawn(?string $expectedTarget): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'conversion-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-request-conversion.php'),
            json_encode([
                'operator' => $this->operator->id,
                'submission' => $this->request->id,
                'revision' => 0,
                'target' => 'plan_change',
                'reason' => 'نفدت بيانات الأولوية',
                'expected' => $expectedTarget,
            ], JSON_THROW_ON_ERROR),
            $resultFile,
        ]));
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            // The child loads `.env`, which names the developer's own
            // database. These override it so it writes where the test reads.
            ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database')] + getenv(),
        );
        $this->assertIsResource($process);

        return [$process, $pipes, $resultFile];
    }

    /** @param array{0:resource,1:array<int,resource>,2:string} $worker */
    private function collect(array $worker): string
    {
        [$process, $pipes, $resultFile] = $worker;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $raw = (string) file_get_contents($resultFile);
        @unlink($resultFile);
        $this->assertNotSame('', $raw, "the worker wrote no result. stdout={$stdout} stderr={$stderr}");
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue((bool) ($result['ok'] ?? false), $raw);

        return (string) $result['status'];
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
