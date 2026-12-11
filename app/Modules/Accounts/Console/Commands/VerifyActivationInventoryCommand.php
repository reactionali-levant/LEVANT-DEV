<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Services\ActivationInventoryReadinessService;
use Illuminate\Console\Command;

/**
 * Read-only: does the estate agree with itself about Activation V2's
 * invariants?
 *
 * Rewritten with the queue's retirement — the old verifier reconciled
 * `محجوز` against `allocation_status`, and both sides of that comparison are
 * gone. What V2 can violate instead:
 *
 *  - **lying stock**: `جاهز للتفعيل` carrying a serial or an activation
 *    history. It reads as issuable and the resolver will never select it, so
 *    a branch waits for stock that was never really there.
 *  - **duplicate serials**: one physical device on two accounts. The
 *    resolver hard-refuses these at request time; this is where somebody
 *    finds them before a requester does.
 *  - **broken in-flight rows**: an active decided-state job with no account.
 *
 * Those three families are the exit-code gate. The rest is reported and does
 * not fail the run: `غير مفعل بعد` without a serial is a staged §8 warning
 * (production rows may legitimately predate serial capture), legacy waiting
 * jobs are the pre-V2 drain queue, and the legacy-status census is the
 * migration's actual work — counts by default, account numbers with
 * `--legacy-detail`, and never rewritten by anything here.
 */
final class VerifyActivationInventoryCommand extends Command
{
    protected $signature = 'accounts:activation-inventory-verify
                            {--json : machine-readable output}
                            {--legacy-detail : list the account numbers behind each legacy status}';

    protected $description = 'Read-only check of the Activation V2 inventory invariants.';

    private const BLOCKING = [
        'ready_with_serial',
        'ready_with_activation_history',
        'duplicate_serial',
        'active_job_without_account',
    ];

    public function handle(ActivationInventoryReadinessService $readiness): int
    {
        $anomalies = $readiness->report()['anomalies'];
        $legacy = $this->legacyStatusCensus();

        $blockers = array_intersect_key($anomalies, array_flip(self::BLOCKING));
        $failing = array_filter($blockers, static fn (int $count): bool => $count > 0);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'anomalies' => $anomalies,
                'legacy_statuses' => $legacy,
                'ok' => $failing === [],
            ], JSON_UNESCAPED_UNICODE));

            return $failing === [] ? self::SUCCESS : self::FAILURE;
        }

        foreach ($anomalies as $name => $count) {
            $line = sprintf('%s: %d', $name, $count);
            $count > 0 && in_array($name, self::BLOCKING, true)
                ? $this->error($line)
                : $this->line($line);
        }

        $this->line('legacy statuses outside the canonical vocabulary:');
        foreach ($legacy as $value => $info) {
            $this->line(sprintf('  %s: %d', $value, $info['count']));
            if ($this->option('legacy-detail')) {
                foreach ($info['accounts'] as $number) {
                    $this->line('    '.$number);
                }
            }
        }

        return $failing === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Every stored value outside the canonical vocabulary, counted, never rewritten.
     *
     * @return array<string, array{count:int, accounts:list<string>}>
     */
    private function legacyStatusCensus(): array
    {
        $census = [];

        StarlinkAccount::query()
            ->whereNotNull('service_status')
            ->where('service_status', '<>', '')
            ->orderBy('account_number')
            ->cursor()
            ->each(function (StarlinkAccount $account) use (&$census): void {
                $value = (string) $account->service_status;
                if (ServiceStatus::match($value) !== null) {
                    return;
                }

                $census[$value] ??= ['count' => 0, 'accounts' => []];
                $census[$value]['count']++;
                $census[$value]['accounts'][] = (string) $account->account_number;
            });

        return $census;
    }
}
