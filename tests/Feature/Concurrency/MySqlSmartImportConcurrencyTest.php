<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\AccountImportJournalEntry;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The unified importer under real contention, on the engine production runs.
 *
 * ## Why this file exists at all
 *
 * The inventory importer had a suite like this and it was deleted with it. That
 * left Smart Import's concurrency design — a processing claim, per-chunk
 * transactions, `last_completed_chunk` checkpoints, `lockForUpdate` on the batch
 * and on every account in a chunk — asserted by nothing but reading. The whole
 * design is about what two writers do to each other, and a single-process test
 * cannot produce two writers.
 *
 * ## Why it cannot be done in-process
 *
 * Two service calls in one PHP process share a connection, a transaction stack
 * and an identity map. `lockForUpdate` against yourself returns immediately; a
 * lost update cannot happen because there is one writer. Every test here spawns
 * real `php` subprocesses (`tests/Support/run-smart-import.php`) that spin until
 * an agreed wall-clock instant and then run at once.
 *
 * ## Why MySQL and not the default suite
 *
 * SQLite serialises writers, so the defects would be unreproducible and the
 * tests would pass without proving anything — the most expensive kind of green.
 * Row-level locking, deadlock detection and what one transaction sees of
 * another are engine behaviour.
 *
 * `DatabaseMigrations` rather than `RefreshDatabase`: the latter wraps each test
 * in a transaction that is rolled back, and an uncommitted transaction is
 * invisible to another connection — the subprocesses would see an empty
 * database.
 *
 * Requires MySQL and `DB_DATABASE=starlink_helper_concurrency`; run with
 * `composer test:mysql`. It skips rather than fails elsewhere, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping can
 * never be mistaken for passing.
 */
final class MySqlSmartImportConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.2;

    /**
     * The schema is built once for the whole class, not once per test.
     *
     * `RefreshDatabase` is unusable here: it wraps each test in a transaction
     * that is rolled back, and an uncommitted transaction is invisible to
     * another connection — the subprocesses would see an empty database.
     *
     * `DatabaseMigrations` commits, which is right, but it also rolls the
     * migrations back in teardown, and one of them refuses to roll back while
     * `available` accounts exist without an `intake_party_id` — a guard that is
     * correct in production and fatal here, since these tests exist to create
     * exactly those rows. It also re-migrated per test, which cost seven minutes
     * for seven tests.
     *
     * So: migrate once, truncate between tests.
     */
    private static bool $migrated = false;

    /**
     * Tables whose contents come from migrations, not from a test.
     *
     * The permission catalogue and the role grants are reference data written
     * by migrations, so truncating them leaves `bootstrapGrant` unable to find
     * the key it is asked for — which is how the first version of this cleanup
     * turned every test into `invalid_target_or_permission`. Per-user grants are
     * not here: those belong to test users and must go.
     */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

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

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    /**
     * Empty every table, foreign keys temporarily set aside.
     *
     * Truncation rather than deletion so auto-increment ids restart: an account
     * id that carries over between tests would let a stale journal row point at
     * a live account, and the failure would look like a concurrency defect.
     */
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

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guards. Every other test here skips on the wrong driver, so
        // a misconfigured run reports "OK, some tests were skipped" and looks
        // like success. This one states the engine out loud.
        $this->assertSame('mysql', DB::getDriverName());

        // Major version rather than a prefix. The first attempt pinned "8." and
        // failed against the 9.3 on this machine — a test that breaks when the
        // engine is newer than the day it was written is a maintenance tax, not
        // a guarantee. What matters is that row-level locking and `SELECT ...
        // FOR UPDATE` behave as these tests assume, which is true from 8 on.
        $version = (string) DB::scalar('SELECT VERSION()');
        $this->assertGreaterThanOrEqual(8, (int) $version, "expected MySQL 8 or later, got {$version}");
    }

    // -- 1. one batch, two workers ------------------------------------------------

    public function test_applying_one_batch_twice_at_once_runs_it_once(): void
    {
        $reference = $this->preview([['700', 'أول'], ['800', 'ثانٍ']]);

        $results = $this->runConcurrently([['apply', $reference], ['apply', $reference]]);

        // One wins. The other is refused by the claim, or — if it arrives after
        // the winner has finished — returns the stored result. Both are correct;
        // what must never happen is two runs writing.
        $applied = array_filter($results, static fn (array $r): bool => $r['ok']);
        $this->assertNotEmpty($applied, 'no worker completed: '.json_encode($results, JSON_UNESCAPED_UNICODE));

        $this->assertSame(2, StarlinkAccount::query()->count(), 'the file has two rows and must produce two accounts');
        $this->assertSame(
            2,
            AccountImportJournalEntry::query()->count(),
            'a second worker wrote its own journal entries — the batch was applied twice',
        );

        $this->assertSame(1, AccountImportBatch::query()->where('reference', $reference)->count());
    }

    // -- 2. two batches, one account ------------------------------------------------

    public function test_two_batches_touching_one_account_do_not_lose_an_update(): void
    {
        $this->existing('700');

        $first = $this->preview([['700', 'من الأول']]);
        $second = $this->preview([['700', 'من الثاني']]);

        $results = $this->runConcurrently([['apply', $first], ['apply', $second]]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a batch failed: '.json_encode($result, JSON_UNESCAPED_UNICODE));
        }

        // The account ends up with one of the two names — which one is a race and
        // not the point. The point is that both journals record the value they
        // actually replaced, so either rollback restores a real previous state.
        $account = StarlinkAccount::query()->where('account_number', 'like', '%700')->firstOrFail();
        $this->assertContains($account->account_name, ['من الأول', 'من الثاني']);

        // Updates only. The fixture was itself created by an import, so the
        // account already carries an `inserted` entry — counting every entry
        // made this expect two and find three.
        $entries = AccountImportJournalEntry::query()
            ->where('starlink_account_id', $account->id)
            ->where('operation', AccountImportJournalEntry::OP_UPDATED)
            ->get();
        $this->assertCount(2, $entries, 'both batches must have journalled their own write');

        foreach ($entries as $entry) {
            $this->assertArrayHasKey(
                'account_name',
                $entry->previous_state ?? [],
                'a journal entry recorded no previous value, so its rollback would restore nothing',
            );
        }
    }

    // -- 3. an import racing an activation ---------------------------------------------

    /**
     * Only a RUNNING activation withholds the columns it writes back.
     *
     * This test used to mark the account `allocation_status = Activated` and
     * expect the import to be refused those columns — the old rule, under which
     * any activation HISTORY froze identity for good. That rule was replaced
     * (`ActivationOwnedAccountFields::strip()`: a finished activation freezes
     * nothing, the workbook stays authoritative), so the old setup now applies
     * the file's name and the assertion failed on MySQL alone, where this suite
     * runs. The hazard that remains is a job open right now, so the account is
     * given one, the way the workflow opens it.
     */
    public function test_an_import_cannot_take_a_field_a_running_activation_owns(): void
    {
        $account = $this->existing('700');
        $account->forceFill([
            'account_name' => 'اسم التفعيل',
            'serial_number' => 'SER-ACTIVATION',
            'allocation_status' => AllocationStatus::Activated->value,
        ])->save();
        $this->openActivationOn($account);

        $reference = $this->previewRaw(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال,حساب الفوترة\n"
            ."700,اسم من الملف,شركة الشام,المدير محمد,مدرسة الزهور,SER-FILE,BILL-9\n",
        );

        $this->runConcurrently([['apply', $reference]]);

        $fresh = $account->fresh();
        $this->assertSame('اسم التفعيل', $fresh->account_name);
        $this->assertSame('SER-ACTIVATION', $fresh->serial_number);
        $this->assertSame(AllocationStatus::Activated, $fresh->allocation_status);
        $this->assertSame('BILL-9', $fresh->billing_account, 'the estate data still applied');

        $result = AccountImportBatch::query()->where('reference', $reference)->value('result_summary');
        $this->assertArrayHasKey('withheld', is_array($result) ? $result : [], 'and the withholding was reported');
    }

    // -- 4. a checkpoint survives a retry ------------------------------------------------

    public function test_a_batch_resumed_after_a_checkpoint_does_not_reapply_committed_rows(): void
    {
        $reference = $this->preview([['700', 'أول'], ['800', 'ثانٍ'], ['900', 'ثالث']]);

        $this->runConcurrently([['apply', $reference]]);
        $this->assertSame(3, StarlinkAccount::query()->count());

        $journalled = AccountImportJournalEntry::query()->count();

        // A second apply of a finished batch returns the stored result. The
        // assertion is that it writes nothing — a re-application would insert
        // duplicates or journal a second time, and either would make the
        // rollback wrong.
        $this->runConcurrently([['apply', $reference]]);

        $this->assertSame(3, StarlinkAccount::query()->count(), 'rows were applied a second time');
        $this->assertSame($journalled, AccountImportJournalEntry::query()->count());
    }

    // -- 5. allocation orders stay unique --------------------------------------------------

    /**
     * Restated for Activation V2, reversing the old boundary deliberately: a
     * stock file no longer issues queue positions — there is no queue. What
     * two concurrent stock imports must guarantee instead is that every row
     * lands and NOT ONE allocation order is written, because a position
     * appearing here again would mean the retired allocator grew back.
     */
    public function test_concurrent_stock_imports_issue_no_allocation_orders(): void
    {
        $first = $this->previewRaw($this->stockFile(['700', '800']));
        $second = $this->previewRaw($this->stockFile(['900', '950']));

        $results = $this->runConcurrently([['apply', $first], ['apply', $second]]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a batch failed: '.json_encode($result, JSON_UNESCAPED_UNICODE));
        }

        $this->assertSame(4, StarlinkAccount::query()->count(), 'a concurrent stock row was lost');
        $this->assertSame(
            0,
            StarlinkAccount::query()->whereNotNull('allocation_order')->count(),
            'an import issued a queue position after the queue retired',
        );
    }

    // -- 6. a worker that dies after claiming ------------------------------------------------

    public function test_a_batch_whose_worker_died_can_be_taken_over_and_finished(): void
    {
        $reference = $this->preview([['700', 'أول'], ['800', 'ثانٍ']]);

        // A crashed worker leaves the batch `processing` with its claim still on
        // it. Simulated by writing that state directly, because killing a
        // subprocess mid-transaction would roll it back and leave nothing to
        // recover from — the state under test is the one that outlives the
        // process, not the process dying.
        AccountImportBatch::query()->where('reference', $reference)->update([
            'status' => 'processing',
            'processing_claim_id' => 'dead-worker-claim',
            'processing_started_at' => now()->subHours(2),
            'last_completed_chunk' => 0,
        ]);

        $results = $this->runConcurrently([['apply', $reference]]);

        $this->assertTrue($results[0]['ok'], 'a stale claim was not recoverable: '.json_encode($results[0]));
        $this->assertSame(2, StarlinkAccount::query()->count());

        $batch = AccountImportBatch::query()->where('reference', $reference)->firstOrFail();
        $this->assertContains($batch->status, ['completed', 'partial']);
        $this->assertNull($batch->processing_claim_id, 'the claim must be released');
    }

    // -- helpers -------------------------------------------------------------------------------

    /**
     * @param  list<array{0:string,1:string}>  $rows
     */
    private function preview(array $rows): string
    {
        return $this->previewRaw(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            .implode('', array_map(
                static fn (array $r): string => $r[0].','.$r[1].",شركة الشام,المدير محمد,مدرسة الزهور\n",
                $rows,
            )),
        );
    }

    /** @param list<string> $numbers */
    private function stockFile(array $numbers): string
    {
        return "رقم الحساب,التصنيف,الجهة,مكان التوزيع,حالة خدمة المخزون\n"
            .implode('', array_map(
                static fn (string $n): string => $n.',شركة الشام,المدير محمد,مدرسة الزهور,'
                    .InventoryServiceStatus::INACTIVE."\n",
                $numbers,
            ));
    }

    private function previewRaw(string $body): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cc-');
        file_put_contents($path, $body);

        return (string) app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch']->reference;
    }

    /**
     * The control for the test above: the same activated history with no job
     * open freezes nothing, so a blanket refusal could not pass both.
     */
    public function test_a_finished_activation_withholds_nothing(): void
    {
        $account = $this->existing('701');
        $account->forceFill([
            'account_name' => 'اسم التفعيل',
            'serial_number' => 'SER-ACTIVATION',
            'allocation_status' => AllocationStatus::Activated->value,
            'activated_at' => now(),
        ])->save();

        $reference = $this->previewRaw(
            "رقم الحساب,اسم الحساب,التصنيف,الجهة,مكان التوزيع,السيريال,حساب الفوترة\n"
            ."701,اسم من الملف,شركة الشام,المدير محمد,مدرسة الزهور,SER-FILE,BILL-9\n",
        );

        $this->runConcurrently([['apply', $reference]]);

        $fresh = $account->fresh();
        $this->assertSame('اسم من الملف', $fresh->account_name);
        $this->assertSame('SER-FILE', $fresh->serial_number);
        $this->assertSame('BILL-9', $fresh->billing_account);
    }

    /** An activation job open on the account, as `activeActivationJob` finds it. */
    private function openActivationOn(StarlinkAccount $account): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQMY'.substr(md5((string) $account->id), 0, 3),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'holder_name' => 'عميل',
            'device_type' => 'standard',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id,
            'status' => 'pending',
            'approval_status' => 'approved',
            'package' => '100gb',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_id' => $this->classification->id,
            'classification_name_snapshot' => 'شركة الشام',
            'device_type' => 'standard',
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id),
            'customer_name' => 'عميل',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
            'status' => 'pending',
        ]);

        $this->assertNotNull($account->fresh()->activeActivationJob, 'precondition: a job is open on the account');
    }

    private function existing(string $number): StarlinkAccount
    {
        $reference = $this->preview([[$number, 'أصلي']]);
        $this->runConcurrently([['apply', $reference]]);

        return StarlinkAccount::query()->where('account_number', 'like', '%'.$number)->firstOrFail();
    }

    /**
     * Run each call in its own process, all starting at the same instant.
     *
     * @param  list<array{0:string,1:string}>  $calls
     * @return list<array<string,mixed>>
     */
    private function runConcurrently(array $calls): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $actorId = (string) $this->actor()->id;
        $processes = [];

        foreach ($calls as [$mode, $reference]) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'cc-result-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-smart-import.php'),
                $mode, $reference, $actorId, $resultFile, (string) $startAt,
            ]));

            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                // The subprocess loads `.env`, which names the developer's own
                // database. These override it — Laravel's Dotenv does not
                // overwrite variables already in the environment — so the child
                // reads the same database the test is writing to.
                //
                // The per-actor apply cap is raised from its default of 1
                // because every worker here runs as the batches' owner, and
                // that cap is a DIFFERENT rule from the ones this file exists
                // to test. Left at 1, these tests pass only by winning a race
                // against it: whichever worker claims `processing` first locks
                // the other out, so the suite went green or red depending on
                // machine load rather than on whether the locks work. Raising
                // it here lets the concurrency actually happen, which is the
                // only way the batch-level idempotency guard below is exercised
                // at all.
                [
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => config('database.connections.mysql.database'),
                    'ACCOUNTS_SMART_IMPORT_MAX_ACTIVE_PER_ACTOR' => '2',
                ] + getenv(),
            );

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes, $resultFile];
        }

        $results = [];
        foreach ($processes as [$process, $pipes, $resultFile]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $raw = (string) file_get_contents($resultFile);
            @unlink($resultFile);

            $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
            $results[] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    private function actor(): User
    {
        $existing = User::query()->where('email', 'concurrency@import.test')->first();
        if ($existing !== null) {
            return $existing;
        }

        $user = User::factory()->create([
            'email' => 'concurrency@import.test',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ]);

        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, $permission, new GrantExplicitPermissionCommand,
            );
        }

        return $user->fresh();
    }
}
