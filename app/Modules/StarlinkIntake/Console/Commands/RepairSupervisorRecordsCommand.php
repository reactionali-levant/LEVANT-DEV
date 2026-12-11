<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Give a classification supervisor the compatibility record their account was
 * never given.
 *
 * The accounts this repairs were provisioned for the web with no Telegram chat
 * id, back when that meant no `intake_party_supervisors` row was written at
 * all. They look finished — role, assignment, a queue they can read — and every
 * decision is refused, permanently. There was no repair route in any surface,
 * because `linkExistingUser`, `linkTelegram` and the admin create route all
 * start from a record.
 *
 * Provisioning no longer produces this state. This is only for the accounts
 * that already have.
 *
 * Dry by default; `--apply` is the only thing that writes. Idempotent: a second
 * run finds nothing left to do. Creates rather than adopts — see
 * `SupervisorIdentityService::ensureCompatibilityRow()` for why matching an
 * existing unlinked record is a person's decision and not this command's.
 *
 * Exits non-zero when a supervisor still cannot be repaired, so a deploy check
 * can fail on it rather than print a warning nobody reads.
 */
final class RepairSupervisorRecordsCommand extends Command
{
    protected $signature = 'intake:repair-supervisor-records
        {--apply : create the missing records; without it nothing is written}
        {--json : machine-readable output}';

    protected $description = 'Create the missing compatibility record for supervisors who cannot decide without one.';

    /** Reason => the sentence the operator can act on. */
    private const EXPLANATIONS = [
        'assignment_missing' => 'has no scope grant — assign a classification first',
        'assignment_duplicate' => 'holds more than one scope grant — leave exactly one',
        'assignment_invalid' => 'holds a grant that names no classification',
        'classification_inactive' => 'is assigned to a deactivated classification — reactivate it first',
        'supervisor_record_conflict' => 'shares its Telegram chat with an existing record — link that one instead',
        'account_disabled' => 'is disabled — reactivate the account first',
        'role_conflict' => 'no longer holds the supervisor role',
    ];

    public function handle(SupervisorIdentityService $supervisors): int
    {
        $apply = (bool) $this->option('apply');

        $stranded = User::query()
            ->where('role', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->whereNull('disabled_at')
            ->whereNotIn('id', IntakePartySupervisor::query()->whereNotNull('user_id')->select('user_id'))
            ->orderBy('id')
            ->get();

        $repaired = [];
        $blocked = [];

        foreach ($stranded as $user) {
            if (! $apply) {
                $repaired[] = ['user_id' => $user->id, 'record_id' => null];

                continue;
            }

            try {
                $record = $supervisors->ensureCompatibilityRow($user);
                $repaired[] = ['user_id' => $user->id, 'record_id' => $record->id];
            } catch (InvalidArgumentException $e) {
                $reason = $e->getMessage();
                $blocked[] = [
                    'user_id' => $user->id,
                    'reason' => $reason,
                    'explanation' => self::EXPLANATIONS[$reason] ?? $reason,
                ];
            }
        }

        $report = [
            'mode' => $apply ? 'apply' : 'dry-run',
            'supervisors_without_a_record' => $stranded->count(),
            'repaired' => $apply ? count($repaired) : 0,
            'would_repair' => $apply ? 0 : count($repaired),
            'blocked' => $blocked,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info(sprintf(
                '%d supervisor(s) hold no compatibility record and cannot decide.',
                $stranded->count(),
            ));
            foreach ($repaired as $row) {
                $row['record_id'] === null
                    ? $this->line(sprintf('  user #%d would be given a record', $row['user_id']))
                    : $this->line(sprintf('  user #%d linked to supervisor #%d', $row['user_id'], $row['record_id']));
            }
            foreach ($blocked as $row) {
                $this->error(sprintf('  user #%d %s [%s]', $row['user_id'], $row['explanation'], $row['reason']));
            }
            if (! $apply && $stranded->isNotEmpty()) {
                $this->comment('Nothing was written. Re-run with --apply.');
            }
            if ($stranded->isEmpty()) {
                $this->info('Every active supervisor holds a record they can decide with.');
            }
        }

        return $blocked === [] ? self::SUCCESS : self::FAILURE;
    }
}
