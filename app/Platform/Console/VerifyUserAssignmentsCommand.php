<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\User;
use App\Modules\Accounts\Services\UserAssignmentService;
use Illuminate\Console\Command;

/**
 * Read-only check that every scoped user has a usable assignment.
 *
 * A classification supervisor must hold exactly one classification grant; a
 * sender must hold one or more entity grants, every one of them usable.
 * Everything else — none, a supervisor with several, the wrong level, a
 * deleted or deactivated target, a live entity under a dead classification —
 * resolves to an empty scope at runtime. That fails closed, which is correct,
 * but it is indistinguishable from "this person has no data" when somebody
 * reports that their pages are blank. This command names the cause.
 *
 * Run it after a role change, after an import that deactivates hierarchy
 * records, and as part of a deployment check. Non-zero exit means at least one
 * user is misconfigured.
 *
 * It writes nothing. Repairing an assignment is a deliberate act performed
 * through the management workflow, not something a verifier should guess at.
 */
final class VerifyUserAssignmentsCommand extends Command
{
    protected $signature = 'users:verify-assignments {--json : machine-readable output}';

    protected $description = 'Read-only check that every supervisor and sender holds a usable scope assignment.';

    /** Reason => the sentence an operator can act on. */
    private const EXPLANATIONS = [
        UserAssignmentService::MISSING => 'has no scope assignment at all',
        UserAssignmentService::DUPLICATE => 'holds more than one scope grant',
        UserAssignmentService::WRONG_LEVEL => 'is assigned at the wrong hierarchy level',
        UserAssignmentService::TARGET_MISSING => 'is assigned to a record that no longer exists',
        UserAssignmentService::TARGET_INACTIVE => 'is assigned to a deactivated record',
        UserAssignmentService::PARENT_INACTIVE => 'is assigned to an entity whose classification is deactivated',
    ];

    public function handle(UserAssignmentService $assignments): int
    {
        $problems = [];
        $checked = 0;

        User::query()
            ->whereIn('role', array_keys(User::ROLE_ASSIGNMENT_COLUMN))
            ->orderBy('id')
            ->each(function (User $user) use ($assignments, &$problems, &$checked): void {
                $checked++;
                foreach ($assignments->problemsFor($user) as $reason) {
                    $problems[] = [
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'role' => $user->role,
                        'disabled' => $user->isDisabled(),
                        'reason' => $reason,
                        'explanation' => self::EXPLANATIONS[$reason] ?? $reason,
                    ];
                }
            });

        $report = [
            'checked' => $checked,
            'problems' => $problems,
            'verified' => $problems === [],
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info(sprintf('Checked %d scoped user(s).', $checked));
            foreach ($problems as $problem) {
                $this->error(sprintf(
                    '  user #%d (%s, %s) %s [%s]',
                    $problem['user_id'], $problem['email'], $problem['role'],
                    $problem['explanation'], $problem['reason'],
                ));
            }
            if ($problems === []) {
                $this->info('Every scoped user holds exactly one usable assignment.');
            }
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
