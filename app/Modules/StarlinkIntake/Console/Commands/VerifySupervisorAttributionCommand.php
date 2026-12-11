<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pre-migration gate for the approval foreign keys.
 *
 * `2026_08_01_000001_protect_supervisor_approval_attribution` turns
 * `intake_submissions.approved_by_supervisor_id` and
 * `rejected_by_supervisor_id` into `ON DELETE RESTRICT`. MySQL will not create
 * a restricting constraint over data that already violates it, so a single
 * submission pointing at a supervisor row that no longer exists fails the
 * migration — halfway through a deployment, with a message about constraint
 * creation rather than about the row that caused it.
 *
 * Under the old `SET NULL` rule such a row could not arise through the
 * application. It can arise from a hand-edited database, a restored partial
 * backup, or a `SET FOREIGN_KEY_CHECKS=0` import. This command finds it first
 * and names the submission.
 *
 * **The two columns are checked independently, and that is the whole point.**
 * The obvious query — one join with `ON v.id IN (approved, rejected)` — is
 * wrong: a submission with a valid approver and a dangling rejecter matches the
 * approver, so `v.id IS NULL` is false and the orphan is missed. Exactly the
 * mixed-validity case a real estate produces. Each column therefore gets its
 * own `NOT EXISTS`, and each is reported on its own line.
 *
 * Read-only. Exits non-zero when anything is orphaned.
 */
final class VerifySupervisorAttributionCommand extends Command
{
    protected $signature = 'intake:verify-supervisor-attribution {--json : machine-readable output}';

    protected $description = 'Read-only check that every submission approval and rejection still names a supervisor that exists.';

    /** Stable reason codes, one per column. */
    public const MISSING_APPROVER = 'approved_supervisor_missing';

    public const MISSING_REJECTER = 'rejected_supervisor_missing';

    private const EXPLANATIONS = [
        self::MISSING_APPROVER => 'is approved by a supervisor record that no longer exists',
        self::MISSING_REJECTER => 'is rejected by a supervisor record that no longer exists',
    ];

    public function handle(): int
    {
        $orphans = [
            ...$this->orphansFor('approved_by_supervisor_id', self::MISSING_APPROVER),
            ...$this->orphansFor('rejected_by_supervisor_id', self::MISSING_REJECTER),
        ];

        // Two rows for one submission is a real answer, not a duplicate: both
        // of its references are dangling and both need resolving.
        usort($orphans, fn (array $a, array $b): int => [$a['submission_id'], $a['field']] <=> [$b['submission_id'], $b['field']]);

        $report = [
            'checked' => DB::table('intake_submissions')
                ->where(function ($q): void {
                    $q->whereNotNull('approved_by_supervisor_id')
                        ->orWhereNotNull('rejected_by_supervisor_id');
                })->count(),
            'orphans' => $orphans,
            'verified' => $orphans === [],
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info(sprintf('Checked %d submission(s) carrying an approval decision.', $report['checked']));
            foreach ($orphans as $orphan) {
                $this->error(sprintf(
                    '  submission #%d %s: %s #%d [%s]',
                    $orphan['submission_id'],
                    self::EXPLANATIONS[$orphan['reason']],
                    $orphan['field'],
                    $orphan['missing_supervisor_id'],
                    $orphan['reason'],
                ));
            }
            if ($orphans === []) {
                $this->info('Every approval and rejection still names a supervisor that exists.');
            } else {
                $this->line('');
                $this->warn('Resolve these before running `php artisan migrate --force`: the RESTRICT');
                $this->warn('constraint cannot be created over a reference that points at nothing.');
            }
        }

        return $orphans === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Dangling references in one column, judged only against that column.
     *
     * @return list<array<string,mixed>>
     */
    private function orphansFor(string $column, string $reason): array
    {
        return DB::table('intake_submissions as s')
            ->whereNotNull("s.{$column}")
            ->whereNotExists(function ($query) use ($column): void {
                $query->select(DB::raw(1))
                    ->from('intake_party_supervisors as v')
                    ->whereColumn('v.id', "s.{$column}");
            })
            ->orderBy('s.id')
            ->get(['s.id', "s.{$column} as missing_supervisor_id"])
            ->map(fn (object $row): array => [
                // Ids and a reason. A submission carries a customer name, a
                // Telegram id, an account number and free-text notes, and an
                // operator repairing foreign keys needs none of them.
                'submission_id' => (int) $row->id,
                'field' => $column,
                'missing_supervisor_id' => (int) $row->missing_supervisor_id,
                'reason' => $reason,
            ])
            ->all();
    }
}
