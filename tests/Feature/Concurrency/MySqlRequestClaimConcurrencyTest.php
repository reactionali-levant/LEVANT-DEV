<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRequestOffer;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestOfferCards;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * «📌 حجز الطلب» under genuine concurrency, on MySQL.
 *
 * SQLite takes turns on one connection, so it cannot show that the request
 * row lock and the compare-and-set on `owner_operator_id` — not the order the
 * test happened to run things in — are what give a request exactly one owner
 * when two Operators press at the same instant. These run as separate OS
 * processes released together.
 */
final class MySqlRequestClaimConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    private const ROUNDS = 5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private Classification $classification;

    private IntakeOperator $first;

    private IntakeOperator $second;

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
        $this->app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->first = $this->operator('882101');
        $this->second = $this->operator('882102');
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_two_operators_claiming_at_once_have_exactly_one_winner(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $request = $this->offered("RACEC{$round}");

            $statuses = $this->race([
                ['claim', ['operator' => $this->first->id, 'submission' => $request->id]],
                ['claim', ['operator' => $this->second->id, 'submission' => $request->id]],
            ]);

            $this->assertSame(['claimed', 'taken'], $statuses, "round {$round}");
            $owner = (int) $request->fresh()->owner_operator_id;
            $this->assertContains($owner, [(int) $this->first->id, (int) $this->second->id], "round {$round}");
            $loser = $owner === (int) $this->first->id ? $this->second : $this->first;

            $claimed = $this->auditsFor('intake.request.claimed', $request);
            $this->assertCount(1, $claimed, "round {$round}: one claim");
            $this->assertSame($owner, (int) $claimed[0]->metadata['operator_id'], "round {$round}: the audit names the owner");
            $refused = $this->auditsFor('intake.request.claim_refused', $request);
            $this->assertCount(1, $refused, "round {$round}: one refusal");
            $this->assertSame((int) $loser->id, (int) $refused[0]->metadata['operator_id']);

            // Only the winner's card is theirs; the loser's left their phone.
            $this->assertSame(IntakeRequestOffer::STATE_CLAIMED, $this->offerState($owner, $request), "round {$round}");
            $this->assertSame(IntakeRequestOffer::STATE_RETIRED, $this->offerState((int) $loser->id, $request), "round {$round}");
        }
    }

    public function test_a_double_click_by_one_operator_claims_once(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $request = $this->offered("RACED{$round}");
            $claim = ['claim', ['operator' => $this->first->id, 'submission' => $request->id]];

            $this->assertSame(['already_yours', 'claimed'], $this->race([$claim, $claim]), "round {$round}");
            $this->assertSame((int) $this->first->id, (int) $request->fresh()->owner_operator_id);
            $this->assertCount(1, $this->auditsFor('intake.request.claimed', $request), "round {$round}");
            $this->assertCount(0, $this->auditsFor('intake.request.claim_refused', $request), "round {$round}");
        }
    }

    /**
     * The owner is switched off while another Operator presses the claim card
     * of an earlier offer. Whichever locks the row first decides, and the two
     * never interleave: either the release ran first and the press claimed the
     * released request, or the press was refused and the release left it
     * unowned. Never a release that undoes a claim made meanwhile.
     */
    public function test_a_release_and_a_claim_at_once_never_lose_an_owner_mid_flight(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $request = $this->offered("RACER{$round}");
            IntakeSubmission::query()->whereKey($request->id)->update(['owner_operator_id' => $this->first->id]);

            $statuses = $this->race([
                ['release', ['operator' => $this->first->id]],
                ['claim', ['operator' => $this->second->id, 'submission' => $request->id]],
            ]);

            $owner = $request->fresh()->owner_operator_id;
            $this->assertCount(1, $this->auditsFor('intake.request.ownership_released', $request), "round {$round}");
            if ($owner === null) {
                $this->assertSame(['released:1', 'taken'], $statuses, "round {$round}");
                $this->assertCount(0, $this->auditsFor('intake.request.claimed', $request));
            } else {
                $this->assertSame((int) $this->second->id, (int) $owner, "round {$round}");
                $this->assertSame(['claimed', 'released:1'], $statuses, "round {$round}");
                $this->assertCount(1, $this->auditsFor('intake.request.claimed', $request));
            }
        }
    }

    /**
     * The owner finishes the request while they are switched off. Whichever
     * locks the row first decides: finished, it keeps its owner as history and
     * nothing is released; released first, the completion is refused — it is
     * no longer theirs. Never a finished request that lost its owner.
     */
    public function test_a_release_and_the_owners_completion_at_once_never_strip_a_finished_request(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $request = $this->offered("RACEF{$round}");
            IntakeSubmission::query()->whereKey($request->id)->update(['owner_operator_id' => $this->first->id]);

            $statuses = $this->race([
                ['release', ['operator' => $this->first->id]],
                ['complete', ['operator' => $this->first->id, 'submission' => $request->id]],
            ]);

            $fresh = $request->fresh();
            if ($fresh->status === IntakeSubmission::STATUS_NOT_DONE) {
                $this->assertSame(['completed', 'released:0'], $statuses, "round {$round}");
                $this->assertSame((int) $this->first->id, (int) $fresh->owner_operator_id, "round {$round}: a finished request lost its owner");
                $this->assertCount(0, $this->auditsFor('intake.request.ownership_released', $request), "round {$round}");
            } else {
                $this->assertSame(['refused', 'released:1'], $statuses, "round {$round}");
                $this->assertSame(IntakeSubmission::STATUS_PENDING, $fresh->status);
                $this->assertNull($fresh->owner_operator_id, "round {$round}");
            }
        }
    }

    // ---- harness ----------------------------------------------------------------------

    private function operator(string $chat): IntakeOperator
    {
        $user = User::factory()->create();
        $user->forceFill(['telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);

        return $operator->fresh();
    }

    /** An unowned request, with both Operators' claim cards recorded. */
    private function offered(string $reference): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '882100', 'status' => 'pending', 'approval_status' => 'not_required',
            'priority' => 'normal', 'payload' => ['problem' => 'لا يقلع'], 'classification_id' => $this->classification->id,
        ]);
        app(RequestOfferCards::class)->offerToEligible($request->fresh());
        $this->assertSame(2, IntakeRequestOffer::query()->where('submission_id', $request->id)->count());

        return $request->fresh();
    }

    /** @return list<AuditEvent> */
    private function auditsFor(string $action, IntakeSubmission $request): array
    {
        return AuditEvent::query()->where('action', $action)->get()
            ->filter(fn (AuditEvent $event): bool => (int) ($event->metadata['submission_id'] ?? 0) === (int) $request->id)
            ->values()->all();
    }

    private function offerState(int $operatorId, IntakeSubmission $request): string
    {
        return (string) IntakeRequestOffer::query()->where('submission_id', $request->id)->where('operator_id', $operatorId)->sole()->state;
    }

    /**
     * @param  list<array{0:string,1:array<string,int|string>}>  $workers
     * @return list<string> the workers' statuses, sorted
     */
    private function race(array $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $spawned = array_map(fn (array $worker): array => $this->spawn($worker[0], $worker[1], $startAt), $workers);
        $statuses = array_map(fn (array $worker): string => $this->collect($worker), $spawned);
        sort($statuses);

        return $statuses;
    }

    /**
     * @param  array<string,int|string>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'claim-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-request-claim.php'),
            $mode, json_encode($arguments, JSON_THROW_ON_ERROR), $resultFile, (string) $startAt,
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
