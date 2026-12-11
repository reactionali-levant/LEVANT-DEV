<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Platform\Auth\Models\RecoveryCode;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * A single-use 2FA code under genuine concurrency, on MySQL.
 *
 * A TOTP step, a recovery code and an enrolment confirmation are each spent by
 * ONE conditional UPDATE, so of several requests carrying the same code at the
 * same instant exactly one wins. SQLite takes turns on one connection and
 * cannot show that — a select-then-save passes there too. Separate OS
 * processes released together, three rounds each.
 *
 * The workers run on the real clock (a frozen test clock does not cross a
 * process), so each round marks an OLDER step spent rather than travelling, and
 * the code they race with is the current one.
 */
final class MySqlTwoFactorSingleUseConcurrencyTest extends TestCase
{
    use EnrolsTwoFactor;

    private const PROCESS_START_DELAY = 1.5;

    private const WORKERS = 4;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $user;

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

        $this->user = User::factory()->create();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_one_totp_code_raced_signs_in_once(): void
    {
        $secret = $this->enrol();

        foreach (range(1, 3) as $round) {
            UserTwoFactor::query()->where('user_id', $this->user->id)
                ->update(['last_totp_step' => intdiv(time(), TotpService::PERIOD) - 2]);
            $code = $this->totpCodeFor($secret);

            $statuses = $this->race(array_fill(0, self::WORKERS, ['totp', ['user' => $this->user->id, 'code' => $code]]));

            $this->assertSame(['accepted', 'refused', 'refused', 'refused'], $statuses, "round {$round}");
        }
    }

    public function test_one_recovery_code_raced_is_spent_once(): void
    {
        $this->enrol();

        foreach (range(1, 3) as $round) {
            $code = app(TwoFactorService::class)->regenerateRecoveryCodes($this->user)[0];

            $statuses = $this->race(array_fill(0, self::WORKERS, ['recovery', ['user' => $this->user->id, 'code' => $code]]));

            $this->assertSame(['accepted', 'refused', 'refused', 'refused'], $statuses, "round {$round}");
            $this->assertSame(1, RecoveryCode::query()->where('user_id', $this->user->id)->whereNotNull('used_at')->count());
        }
    }

    public function test_one_enrolment_raced_is_confirmed_once(): void
    {
        foreach (range(1, 3) as $round) {
            app(TwoFactorService::class)->disable($this->user);
            $secret = app(TwoFactorService::class)->beginSetup($this->user)['secret'];
            $code = $this->totpCodeFor($secret);

            $statuses = $this->race(array_fill(0, self::WORKERS, ['confirm', ['user' => $this->user->id, 'code' => $code]]));

            $this->assertSame(['accepted', 'refused', 'refused', 'refused'], $statuses, "round {$round}");
            $this->assertSame(
                TwoFactorService::RECOVERY_CODE_COUNT,
                RecoveryCode::query()->where('user_id', $this->user->id)->count(),
                'one set of recovery codes',
            );
            $this->assertNotNull(UserTwoFactor::query()->where('user_id', $this->user->id)->value('last_totp_step'));
        }
    }

    private function enrol(): string
    {
        $service = app(TwoFactorService::class);
        $secret = $service->beginSetup($this->user)['secret'];
        $this->assertNotNull($service->confirmSetup($this->user, $this->totpCodeFor($secret)));

        return $secret;
    }

    /**
     * @param  list<array{0:string,1:array<string,mixed>}>  $workers
     * @return list<string>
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
     * @param  array<string,mixed>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'tfa-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-two-factor.php'),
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

    /** @param  array{0:resource,1:array<int,resource>,2:string}  $worker */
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
