<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * «تغيير الباقة»: the server's execution claim under genuine concurrency, on
 * MySQL — the defect this round fixes.
 *
 * 0.10.4 guarded the Starlink write with a key in each browser's own storage,
 * read then written: two tabs both read it free and both sent the change. The
 * claim replaced it — the request row lock, then a decision, then
 * `UNIQUE (submission_id, active_slot)`. SQLite takes turns on one connection
 * and cannot show any of it, so the claims here run as separate OS processes
 * released together, or one waits on a lock this test holds while the
 * request changes underneath it.
 */
final class MySqlPlanChangeExecutionConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private array $claimOverrides = [];

    private User $first;

    private User $second;

    private StarlinkAccount $account;

    private IntakeSubmission $request;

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
        $this->first = User::factory()->create();
        $this->second = User::factory()->create();
        foreach ([$this->first, $this->second] as $actor) {
            $actor->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
            UserScopeGrant::forceCreate(['user_id' => $actor->id,
                'classification_id' => $classification->id, 'granted_at' => now()]);
        }
        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'financial_value_amount' => '65.00',
            'classification_id' => $classification->id,
        ])->saveQuietly();
        $this->request = IntakeSubmission::create([
            'reference' => 'RACEX1', 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '883100', 'status' => 'pending', 'approval_status' => 'approved',
            'priority' => 'normal', 'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
            'classification_id' => $classification->id,
        ]);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_dynamic_claim_sees_subscription_approval_revoked_while_waiting_for_its_lock(): void
    {
        $products = [];
        $plans = [];
        foreach ([100, 200] as $gb) {
            $plan = CommercialPlan::forceCreate(['key' => 'race-'.$gb, 'name_ar' => 'باقة '.$gb,
                'data_allowance_gb' => $gb, 'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
            $product = ProviderProduct::forceCreate(['product_id' => 'reviewed-race-'.$gb,
                'region_code' => 'CY', 'product_type' => 'subscription_plan', 'data_allowance_gb' => $gb,
                'classified_by_user_id' => $this->first->id, 'classified_at' => now()]);
            CommercialPlanProductMap::create(['commercial_plan_id' => $plan->id,
                'provider_product_id' => $product->id, 'region_code' => 'CY', 'direction' => 'both']);
            $products[] = $product;
            $plans[] = $plan;
        }
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plans[1]->id,
            'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 11500,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
        $this->account->forceFill(['commercial_plan_id' => $plans[0]->id])->saveQuietly();
        $this->request->forceFill(['payload' => [
            'current_plan_id' => $plans[0]->id, 'target_plan_id' => $plans[1]->id,
            'current_plan_name' => $plans[0]->name_ar, 'target_plan_name' => $plans[1]->name_ar,
            'commercial_selection' => ['plan_id' => $plans[1]->id, 'price_id' => $price->id, 'currency' => 'USD',
                'sell_price_minor' => 11500, 'minor_unit_exponent' => 2, 'plan_change_timing' => 'immediate'],
        ]])->save();
        $this->claimOverrides = ['current' => null, 'target' => null, 'current_plan_id' => $plans[0]->id, 'target_plan_id' => $plans[1]->id,
            'current_product' => $products[0]->product_id, 'target_product' => $products[1]->product_id,
            'service_line_id' => 'SL-RACE-1', 'subscription_reference_id' => 'SUB-RACE-1',
            'eligibility' => ['observed_at' => now()->toISOString(), 'timing' => 'immediate', 'effective_at' => null,
                'active' => true, 'is_paused' => false, 'is_suspended' => false, 'pending_product_id' => null, 'delayed_product_id' => null]];
        DB::beginTransaction();
        try {
            DB::table('provider_products')->where('id', $products[1]->id)->lockForUpdate()->first();
            $worker = $this->spawn($this->first, microtime(true));
            $this->awaitLockWait();
            DB::table('provider_products')->where('id', $products[1]->id)->update(['classified_at' => null, 'classified_by_user_id' => null]);
        } finally {
            DB::commit();
        }
        $this->assertStringStartsWith('plan_change_not_claimable:', $this->collect($worker));
        $this->assertSame(0, IntakePlanChangeExecution::count());
    }

    /** Two tabs of ONE Operator, both past their preflight, released together: one grant. */
    public function test_two_tabs_of_one_operator_racing_get_exactly_one_grant(): void
    {
        foreach (range(1, 3) as $round) {
            $this->resetExecutions();
            $statuses = $this->race([$this->first, $this->first]);

            $this->assertSame(['granted', 'plan_change_execution_exists:in_progress'], $statuses, "round {$round}");
            $this->assertSame(1, IntakePlanChangeExecution::query()->count(), "round {$round}");
            $this->assertSame(1, IntakePlanChangeExecution::query()->where('active_slot', 1)->count(), "round {$round}");
        }
    }

    /** Two Operators, two machines, the same approved request: one grant. */
    public function test_two_operators_racing_get_exactly_one_grant(): void
    {
        foreach (range(1, 3) as $round) {
            $this->resetExecutions();
            $statuses = $this->race([$this->first, $this->second]);

            $this->assertSame(['granted', 'plan_change_execution_exists:in_progress'], $statuses, "round {$round}");
            $this->assertSame(1, IntakePlanChangeExecution::query()->count(), "round {$round}");
        }
    }

    /**
     * Lock, then decide: a claim that waited on the request lock decides on
     * the request as it is once the lock is free. Here an Operator finished
     * the request while the claim waited — the claim must see it and grant
     * nothing. A claim that read the request before the lock would grant a
     * write for a request that is already done.
     */
    public function test_a_claim_waiting_on_the_request_lock_sees_what_committed_meanwhile(): void
    {
        foreach ([
            'finished' => ['status' => 'done'],
            'converted' => ['command' => 'fault', 'command_revision' => 1, 'payload' => json_encode(['problem' => 'بطء'])],
            'approval withdrawn' => ['approval_status' => 'rejected'],
            // Re-filed against another device: the page's account no longer owns it.
            'refiled' => ['identifier_value' => '272'],
        ] as $case => $change) {
            $this->resetExecutions();
            DB::table('intake_submissions')->where('id', $this->request->id)->update([
                'status' => 'pending', 'command' => 'plan_change', 'command_revision' => 0, 'approval_status' => 'approved', 'identifier_value' => '271',
                'payload' => json_encode(['current_package' => '100gb', 'target_package' => 'unlimited']),
            ]);

            DB::beginTransaction();
            try {
                DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$this->request->id]);
                $worker = $this->spawn($this->first, microtime(true));
                $this->awaitLockWait();
                DB::table('intake_submissions')->where('id', $this->request->id)->update($change);
            } finally {
                DB::commit();
            }

            $this->assertStringStartsWith('plan_change_not_claimable:', $this->collect($worker), "{$case}: a claim was granted on a request that changed while it waited");
            $this->assertSame(0, IntakePlanChangeExecution::query()->count(), $case);
        }
    }

    /** Control: nothing changed while it waited — granted once the lock is free. */
    public function test_control_an_unchanged_request_is_granted_once_the_lock_is_free(): void
    {
        DB::beginTransaction();
        try {
            DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$this->request->id]);
            $worker = $this->spawn($this->first, microtime(true));
            $this->awaitLockWait();
        } finally {
            DB::commit();
        }

        $this->assertSame('granted', $this->collect($worker));
        $this->assertSame(1, IntakePlanChangeExecution::query()->count());
    }

    /** The schema itself: one holding execution per request, and a slot that always matches its state. */
    public function test_the_schema_holds_one_execution_per_request_and_ties_the_slot_to_the_state(): void
    {
        $row = fn (array $over = []): array => $over + [
            'public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $this->request->id, 'submission_reference' => 'RACEX1', 'command_revision' => 0,
            'current_package' => '100gb', 'target_package' => 'unlimited', 'starlink_account_id' => $this->account->id,
            'account_number' => '271', 'executed_by_user_id' => $this->first->id, 'state' => 'claimed', 'active_slot' => 1,
            'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(2), 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('intake_plan_change_executions')->insert($row());

        foreach ([
            'a second holder' => $row(['state' => 'verification_unknown']),
            'a refusal holding the slot' => $row(['state' => 'refused']),
            'a holder without the slot' => $row(['state' => 'verified', 'active_slot' => null]),
            'an invented state' => $row(['state' => 'retrying', 'active_slot' => null]),
        ] as $case => $bad) {
            try {
                DB::table('intake_plan_change_executions')->insert($bad);
                $this->fail("{$case} was accepted");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        // Control: a refusal frees the slot, and history beside it is unlimited.
        DB::table('intake_plan_change_executions')->insert($row(['state' => 'refused', 'active_slot' => null]));
        $this->assertSame(2, IntakePlanChangeExecution::query()->count());
    }

    // ---- helpers -------------------------------------------------------------

    private function resetExecutions(): void
    {
        // DELETE, not TRUNCATE: MySQL refuses to truncate a table another one
        // references, and `activation_data_entry_tasks.plan_change_execution_id`
        // does since 2026-10-22. No item exists in these rounds.
        DB::table('intake_plan_change_executions')->delete();
    }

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
        $this->fail('the claim never waited on the request lock');
    }

    /**
     * @param  list<User>  $users  one claim per user, released together
     * @return list<string> sorted statuses
     */
    private function race(array $users): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $spawned = array_map(fn (User $user): array => $this->spawn($user, $startAt), $users);
        $statuses = array_map(fn (array $worker): string => $this->collect($worker), $spawned);
        sort($statuses);

        return $statuses;
    }

    /** @return array{0:resource,1:array<int,resource>,2:string} */
    private function spawn(User $user, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'plan-claim-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-plan-change-claim.php'),
            json_encode($this->claimOverrides + [
                'user' => $user->id,
                'account' => $this->account->id,
                'reference' => 'RACEX1',
                'revision' => 0,
                'current' => '100gb',
                'target' => 'unlimited',
                // Known ids for the pair (0.10.8): the race is over the
                // request, never the products.
                'current_product' => 'cy-consumer-subscription-roam-100-0526',
                'target_product' => 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
            ], JSON_THROW_ON_ERROR),
            $resultFile,
            (string) $startAt,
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
        $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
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
