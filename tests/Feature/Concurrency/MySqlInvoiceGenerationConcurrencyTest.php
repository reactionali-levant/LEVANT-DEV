<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Models\ProviderBillingInvoiceSplitPolicy;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicy;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The three races the invoice month anchor exists to settle.
 *
 * ## Why none of this can be tested in the default suite
 *
 * SQLite serialises writers and compiles `SELECT … FOR UPDATE` to NOTHING, so
 * every assertion below would pass whether or not the lock existed — the most
 * expensive kind of green. Two service calls in one PHP process are worse: they
 * share a connection and a transaction stack, so a row lock taken against
 * yourself returns immediately and there is only ever one writer.
 *
 * So each worker is a real `php` subprocess that spins until an agreed
 * wall-clock instant and then runs at once, against the engine production uses.
 *
 * `DatabaseMigrations` is unusable for the reason the sibling suites record: it
 * wraps each test in a transaction that is rolled back, and an uncommitted
 * transaction is invisible to another connection — the subprocesses would see an
 * empty database. So: migrate once, truncate between tests.
 *
 * ## The three races
 *
 * 1. **A + B, two periods of one month.** Both must resolve the SAME pinned
 *    split and their memberships must be disjoint. If each resolved its own
 *    split, October could be generated as 1-15 by one and 1-10 by the other,
 *    and days 11-15 would be billed to a classification twice.
 *
 * 2. **A + A, one period, unchanged data.** Exactly one revision. Two clicks a
 *    second apart must not mint two financial documents for the same money, and
 *    without serialization both workers read "no batch exists" and both write
 *    Rev 1 — one of them colliding on the unique index, or worse, both
 *    succeeding as Rev 1 and Rev 2.
 *
 * 3. **A policy change against the first generation of the month it governs.**
 *    The subtlest of the three and the one peer review caught. The anchor
 *    outranks a policy forever, so this interleaving:
 *
 *        A: resolve November policy -> 15
 *        B: write November policy   -> 10
 *        A: insert November anchor  -> 15
 *
 *    leaves the settings screen reporting 10 while November invoices 1-15. Each
 *    half is individually correct and the system is not.
 *
 *    This test is what proved a row lock CANNOT close it. The first fix had both
 *    writers take `SELECT … FOR UPDATE` on the anchor, which fails because
 *    InnoDB gap locks are purely inhibitive — they stop inserts into the gap but
 *    coexist with each other, so both workers held it and the stale reader still
 *    wrote its anchor. The mechanism is now a named lock keyed by the month,
 *    which does not depend on the row existing. Only two orderings survive and
 *    both are coherent.
 *
 * Requires MySQL and `DB_DATABASE=starlink_helper_concurrency`; run with
 * `composer test:mysql`. It skips rather than fails elsewhere, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping can
 * never be mistaken for passing.
 */
final class MySqlInvoiceGenerationConcurrencyTest extends TestCase
{
    /** Long enough for every child to boot before any one of them writes. */
    private const PROCESS_START_DELAY = 2.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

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

        $this->truncateEverything();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guard: every test here skips on the wrong driver, so a
        // misconfigured run would report success while proving nothing.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertGreaterThanOrEqual(8, (int) (string) DB::scalar('SELECT VERSION()'));
    }

    // ---- race 1: the two periods of one month --------------------------------

    public function test_two_periods_of_one_month_share_a_split_and_stay_disjoint(): void
    {
        $month = '2026-09';
        $early = $this->entry($month.'-08');
        $earlyEdge = $this->entry($month.'-15');
        $late = $this->entry($month.'-16');
        $lateEdge = $this->entry($month.'-30');

        [$a, $b] = $this->generateConcurrently([[$month, 'a'], [$month, 'b']]);

        $this->assertTrue($a['ok'], 'period A failed: '.($a['error'] ?? ''));
        $this->assertTrue($b['ok'], 'period B failed: '.($b['error'] ?? ''));

        // One anchor, one split, whichever order they ran in.
        $this->assertSame($a['invoice_month_id'], $b['invoice_month_id'], 'the two periods anchored different months');
        $this->assertSame($a['split_day_used'], $b['split_day_used'], 'the two periods used different splits');
        $this->assertSame(1, ProviderBillingInvoiceMonth::query()->count());

        // Disjoint membership is the financial invariant: an entry in both files
        // is a classification billed twice for one payment.
        $shared = array_intersect($a['entry_ids'], $b['entry_ids']);
        $this->assertSame([], $shared, 'an entry appeared in both periods');

        $this->assertSame([$early->id, $earlyEdge->id], $a['entry_ids']);
        $this->assertSame([$late->id, $lateEdge->id], $b['entry_ids']);

        // And together they cover the month exactly — no payment fell in the gap.
        $covered = array_merge($a['entry_ids'], $b['entry_ids']);
        sort($covered);
        $this->assertSame([$early->id, $earlyEdge->id, $late->id, $lateEdge->id], $covered);
    }

    // ---- race 2: the same period, twice, unchanged ---------------------------

    public function test_two_generations_of_one_unchanged_period_produce_one_revision(): void
    {
        $month = '2026-09';
        $this->entry($month.'-08');
        $this->entry($month.'-09');

        [$first, $second] = $this->generateConcurrently([[$month, 'a'], [$month, 'a']]);

        $this->assertTrue($first['ok'], 'worker one failed: '.($first['error'] ?? ''));
        $this->assertTrue($second['ok'], 'worker two failed: '.($second['error'] ?? ''));

        // Exactly one document for this money, and it is Rev 1.
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count(), 'a phantom revision was created');
        $this->assertSame($first['batch_id'], $second['batch_id'], 'the two workers wrote different batches');
        $this->assertSame(1, $first['revision']);
        $this->assertSame(1, $second['revision']);

        // One of them created it; the other reused it. Which one is the race's
        // business, but exactly one may claim creation.
        $created = array_filter([$first['created'], $second['created']]);
        $this->assertCount(1, $created, 'both workers claimed to have created the revision');

        // The reuser must also report that a predecessor existed, or the UI
        // would render the first invoice of the month as late additions.
        $reuser = $first['created'] ? $second : $first;
        $this->assertTrue($reuser['has_previous_revision']);
        $this->assertSame(2, $reuser['entry_count']);
    }

    // ---- race 3: a policy change against the first generation -----------------

    /**
     * The interleaving peer review caught, and the invariant it must satisfy.
     *
     * Whoever wins, the final state must have ONE answer for the month. What is
     * forbidden is a policy row saying 10 while a newly created anchor says 15,
     * because the anchor governs and the operator was told the change applied.
     */
    public function test_a_split_change_and_a_first_generation_cannot_disagree(): void
    {
        // The month a change made NOW would govern — derived the same way the
        // service derives it, so the two workers are talking about one month.
        $month = InvoicePeriodPolicy::nextEffectiveMonth();

        $this->assertSame(0, ProviderBillingInvoiceMonth::query()->count(), 'the month was anchored before the race');

        $outcomes = [];

        /*
         * Repeated across a spread of start offsets rather than run once.
         *
         * One execution of a timing race proves almost nothing: it shows the
         * defect did not reproduce on that interleaving, which is also what a
         * broken guard looks like on a lucky run. Nudging the split-change
         * worker either side of the generation samples both orderings, and the
         * invariant is asserted on every one of them.
         */
        foreach ([-0.05, 0.0, 0.05, 0.0, -0.05, 0.05] as $offset) {
            $this->resetRaceState();
            $this->entry($month.'-08');

            [$generated, $changed] = $this->runConcurrently([
                $this->generationCommand($month, 'a'),
                [...$this->splitChangeCommand(10), $offset],
            ]);

            // A month rollover mid-run would leave the two workers on different
            // months and the test would prove nothing rather than fail honestly.
            $this->assertSame($month, InvoicePeriodPolicy::nextEffectiveMonth(), 'the clock rolled into a new month mid-test');

            $this->assertTrue($generated['ok'], 'generation failed: '.($generated['error'] ?? ''));
            $this->assertTrue($changed['ok'], 'the split change neither applied nor refused: '.($changed['error'] ?? ''));

            $anchor = ProviderBillingInvoiceMonth::query()->where('billing_month', $month)->sole();
            $policy = ProviderBillingInvoiceSplitPolicy::query()->where('effective_from_month', $month)->first();

            if ($changed['refused']) {
                // Generation won: the month was anchored first, so the change
                // was declined rather than written as a row governing nothing.
                $this->assertNull($policy, 'a policy was written for a month already anchored');
                $this->assertSame(15, (int) $anchor->split_day);
                $outcomes[] = 'generation';
            } else {
                // The policy won: it committed first, so the anchor resolved it.
                $this->assertNotNull($policy, 'the change reported success but wrote nothing');
                $this->assertSame(10, (int) $policy->split_day);
                $this->assertSame(10, (int) $anchor->split_day, 'the anchor ignored a policy that committed before it');
                $outcomes[] = 'policy';
            }

            // The invariant, stated independently of who won: the split the
            // month is invoiced under is the split the data says it should be.
            $this->assertSame(
                (int) $anchor->split_day,
                $policy === null ? 15 : (int) $policy->split_day,
                'the policy and the anchor disagree about this month',
            );

            // And the generated period actually used it.
            $this->assertSame((int) $anchor->split_day, $generated['split_day_used']);
            $this->assertSame(
                InvoicePeriod::a($month, (int) $anchor->split_day)->end->toDateString(),
                $generated['period_end'],
            );
        }

        /*
         * The distribution is REPORTED, not asserted. Requiring both orderings
         * would make this test fail on a machine whose timing happens to favour
         * one, which is a property of the hardware rather than of the lock. What
         * matters is that the invariant held on every interleaving that did
         * occur; the count is printed so a run that only ever saw one ordering
         * is visible rather than silently weaker than it looks.
         */
        $this->addToAssertionCount(1);
        fwrite(STDERR, sprintf(
            "\n  [race 3] %d iterations — generation won %d, policy won %d\n",
            count($outcomes),
            count(array_filter($outcomes, static fn (string $o): bool => $o === 'generation')),
            count(array_filter($outcomes, static fn (string $o): bool => $o === 'policy')),
        ));
    }

    /** Everything race 3 writes, so each iteration starts from nothing. */
    private function resetRaceState(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([
            'provider_billing_invoice_batch_items',
            'provider_billing_invoice_batches',
            'provider_billing_invoice_months',
            'provider_billing_invoice_split_policies',
            'provider_billing_entries',
        ] as $table) {
            DB::statement('TRUNCATE TABLE `'.$table.'`');
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    public function test_a_split_change_alone_writes_a_policy_and_no_anchor(): void
    {
        /*
         * The control for the race above. If the refusal branch fired for some
         * unrelated reason — a crashed child, a misread month — the race test
         * would still pass by taking the "generation won" path. This proves the
         * change succeeds when nothing is racing it.
         */
        [$changed] = $this->runConcurrently([$this->splitChangeCommand(10)]);

        $this->assertTrue($changed['ok'], 'the lone split change failed: '.($changed['error'] ?? ''));
        $this->assertFalse($changed['refused'], 'a change was refused with nothing to conflict with');

        $month = InvoicePeriodPolicy::nextEffectiveMonth();
        $this->assertSame(10, (int) ProviderBillingInvoiceSplitPolicy::query()
            ->where('effective_from_month', $month)->value('split_day'));
        $this->assertSame(0, ProviderBillingInvoiceMonth::query()->count(), 'a policy change anchored a month');
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * @param  list<array{0:string,1:string}>  $periods  [billingMonth, periodIndex]
     * @return list<array<string,mixed>>
     */
    private function generateConcurrently(array $periods): array
    {
        return $this->runConcurrently(array_map(
            fn (array $period): array => $this->generationCommand($period[0], $period[1]),
            $periods,
        ));
    }

    /** @return array{0:string,1:list<string>} script path and its arguments */
    private function generationCommand(string $month, string $index): array
    {
        return ['tests/Support/run-invoice-generation.php', [$month, $index]];
    }

    /** @return array{0:string,1:list<string>} */
    private function splitChangeCommand(int $splitDay): array
    {
        return ['tests/Support/run-invoice-split-change.php', [(string) $splitDay]];
    }

    /**
     * @param  list<array{0:string,1:list<string>,2?:float}>  $commands  script, args, start offset
     * @return list<array<string,mixed>>
     */
    private function runConcurrently(array $commands): array
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];

        foreach ($commands as $command) {
            [$script, $arguments] = $command;
            /*
             * An optional per-worker offset, in seconds. Both workers firing at
             * the identical instant samples ONE interleaving, and a race test
             * that only ever sees one ordering cannot tell "the invariant holds"
             * from "the other ordering never happened".
             */
            $offset = $command[2] ?? 0.0;
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'invoice-cc-');

            $command = implode(' ', array_map('escapeshellarg', array_merge(
                [PHP_BINARY, base_path($script), (string) $actor->id],
                $arguments,
                [$resultFile, (string) ($startAt + $offset)],
            )));

            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                // The child loads `.env`, which names the developer's own
                // database. These override it so it writes where the test reads.
                [
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => config('database.connections.mysql.database'),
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

    private function entry(string $paidOn): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-'.Str::random(8),
            'billing_account' => 'bg.6',
            'amount_usd' => '115.00',
            'billing_month' => CarbonImmutable::parse($paidOn)->format('Y-m'),
            'billing_period_month' => CarbonImmutable::parse($paidOn)->format('Y-m'),
            'due_date' => $paidOn,
            'paid_on' => $paidOn,
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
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
