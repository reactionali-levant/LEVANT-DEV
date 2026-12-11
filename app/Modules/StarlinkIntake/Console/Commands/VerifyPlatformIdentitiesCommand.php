<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Read-only check that every intake identity agrees with its platform user.
 *
 * Complements `users:verify-assignments` rather than replacing it. That command
 * asks whether a scoped user holds one usable grant; this one asks whether the
 * compatibility records and the platform users describe the same people — an
 * unlinked sender, a grant that points somewhere other than its allow-list row,
 * a supervisor whose classification and assignment disagree.
 *
 * It is a separate command because it is a separate question with a separate
 * deadline. The additive schema and this tooling can ship while the estate is
 * still half-migrated; what cannot ship until this exits zero is the
 * entity-bound intake flow, which would read these links as authority.
 *
 * **Active records block; historical ones are reported and do not.** A
 * deactivated sender from two years ago has no operational authority and cannot
 * be repaired without inventing facts about somebody who has left — holding a
 * cutover on it would only encourage deleting history to make a check pass.
 * Deleting it is exactly what must not happen, because the submissions it filed
 * and the approvals it granted still name it. The one exception is a conflict
 * that reaches into the present: an inactive record holding a `user_id` that an
 * active record also needs is reported as blocking, because uniqueness is not
 * something a cutover can work around.
 *
 * Writes nothing. Repair is a deliberate act through the management workflow.
 */
final class VerifyPlatformIdentitiesCommand extends Command
{
    protected $signature = 'intake:verify-platform-identities {--json : machine-readable output}';

    protected $description = 'Read-only check that intake senders and supervisors agree with their platform users.';

    /** Reason => the sentence an operator can act on. */
    private const EXPLANATIONS = [
        'not_linked' => 'is not linked to a platform user',
        'user_missing' => 'points at a platform user that no longer exists',
        'user_disabled' => 'is active but its platform user is disabled',
        'role_mismatch' => 'is linked to a user holding a different role',
        'entity_unassigned' => 'is linked but has no entity, so it resolves to no rows',
        'entity_missing' => 'points at an entity that no longer exists',
        'entity_inactive' => 'points at a deactivated entity',
        'classification_inactive' => 'points at a deactivated classification',
        'classification_mismatch' => 'sits in a classification its entity does not belong to',
        'assignment_missing' => 'has a platform user with no scope grant',
        'assignment_duplicate' => 'has a platform user holding more than one scope grant',
        'assignment_mismatch' => 'has a scope grant pointing somewhere other than its own record',
        'classification_unset' => 'has no classification, so its approval authority is undefined',
        'user_linked_twice' => 'shares its platform user with another record of the same type',
        'record_missing' => 'is a supervisor with no compatibility record, so it can read its queue and decide nothing',
    ];

    public function handle(UserAssignmentService $assignments): int
    {
        $blocking = [];
        $historical = [];

        $checks = [...$this->checkSenders(), ...$this->checkSupervisors(), ...$this->checkSupervisorUsers()];

        foreach ($checks as $problem) {
            $problem['explanation'] = self::EXPLANATIONS[$problem['reason']] ?? $problem['reason'];
            $problem['blocking'] ? $blocking[] = $problem : $historical[] = $problem;
        }

        $report = [
            'senders' => IntakeSender::query()->count(),
            'supervisors' => IntakePartySupervisor::query()->count(),
            'problems' => $blocking,
            'historical' => $historical,
            'verified' => $blocking === [],
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info(sprintf(
                'Checked %d sender(s) and %d supervisor(s).',
                $report['senders'], $report['supervisors'],
            ));
            foreach ($blocking as $problem) {
                $this->error(sprintf(
                    '  %s #%d %s [%s]',
                    $problem['type'], $problem['record_id'], $problem['explanation'], $problem['reason'],
                ));
            }
            foreach ($historical as $problem) {
                $this->warn(sprintf(
                    '  inactive %s #%d %s [%s] — reported, not blocking',
                    $problem['type'], $problem['record_id'], $problem['explanation'], $problem['reason'],
                ));
            }
            if ($blocking === []) {
                $this->info('Every active intake identity agrees with its platform user.');
            }
        }

        return $blocking === [] ? self::SUCCESS : self::FAILURE;
    }

    // ---- senders ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function checkSenders(): array
    {
        $problems = [];
        $seenUserIds = [];

        foreach (IntakeSender::query()->orderBy('id')->cursor() as $sender) {
            $active = (bool) $sender->is_active;
            $add = function (string $reason) use (&$problems, $sender, $active): void {
                $problems[] = $this->problem('sender', $sender->id, $reason, $active, [
                    'classification_id' => $sender->classification_id,
                    'entity_id' => $sender->entity_id,
                    'user_id' => $sender->user_id,
                ]);
            };

            if ($sender->user_id === null) {
                $add('not_linked');

                continue;
            }

            // Uniqueness reaches into the present whether the record is active
            // or not, so this one blocks either way.
            if (isset($seenUserIds[$sender->user_id])) {
                $problems[] = $this->problem('sender', $sender->id, 'user_linked_twice', true, [
                    'user_id' => $sender->user_id,
                ]);
            }
            $seenUserIds[$sender->user_id] = true;

            $user = User::query()->find($sender->user_id);
            if ($user === null) {
                $add('user_missing');

                continue;
            }
            if ($user->role !== User::ROLE_SENDER) {
                $add('role_mismatch');
            }
            if ($active && $user->isDisabled()) {
                $add('user_disabled');
            }

            if ($sender->entity_id === null) {
                $add('entity_unassigned');

                continue;
            }

            $entity = Entity::query()->with('classification')->find($sender->entity_id);
            if ($entity === null) {
                $add('entity_missing');

                continue;
            }
            if ($active && ! $entity->is_active) {
                $add('entity_inactive');
            }
            if ($active && $entity->classification !== null && ! $entity->classification->is_active) {
                $add('classification_inactive');
            }
            if ($sender->classification_id !== null
                && (int) $entity->classification_id !== (int) $sender->classification_id) {
                $add('classification_mismatch');
            }

            foreach ($this->grantProblems($user, 'entity_id', (int) $sender->entity_id) as $reason) {
                $add($reason);
            }
        }

        return $problems;
    }

    // ---- supervisors ----------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function checkSupervisors(): array
    {
        $problems = [];
        $seenUserIds = [];

        foreach (IntakePartySupervisor::query()->orderBy('id')->cursor() as $supervisor) {
            $active = (bool) $supervisor->is_active;
            $add = function (string $reason) use (&$problems, $supervisor, $active): void {
                $problems[] = $this->problem('supervisor', $supervisor->id, $reason, $active, [
                    'classification_id' => $supervisor->classification_id,
                    'user_id' => $supervisor->user_id,
                ]);
            };

            if ($supervisor->classification_id === null) {
                $add('classification_unset');
            }
            if ($supervisor->user_id === null) {
                $add('not_linked');

                continue;
            }

            if (isset($seenUserIds[$supervisor->user_id])) {
                $problems[] = $this->problem('supervisor', $supervisor->id, 'user_linked_twice', true, [
                    'user_id' => $supervisor->user_id,
                ]);
            }
            $seenUserIds[$supervisor->user_id] = true;

            $user = User::query()->find($supervisor->user_id);
            if ($user === null) {
                $add('user_missing');

                continue;
            }
            if ($user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
                $add('role_mismatch');
            }
            if ($active && $user->isDisabled()) {
                $add('user_disabled');
            }
            if ($supervisor->classification_id !== null) {
                foreach ($this->grantProblems($user, 'classification_id', (int) $supervisor->classification_id) as $reason) {
                    $add($reason);
                }
            }
        }

        return $problems;
    }

    /**
     * Supervisors who have no record at all.
     *
     * Both checks above start from `IntakePartySupervisor` and walk outwards to
     * the user, so a supervisor with **no** record was invisible to this
     * command — it could report every kind of broken link and never the one
     * where the link does not exist. That is what let a supervisor reach
     * production able to read a queue and decide nothing in it, with the
     * command reporting a clean estate the whole time.
     *
     * A check that cannot fail is not a check. `intake:repair-supervisor-records`
     * is the fix; this is what makes it visible.
     *
     * @return list<array<string,mixed>>
     */
    private function checkSupervisorUsers(): array
    {
        $linked = IntakePartySupervisor::query()->whereNotNull('user_id')->pluck('user_id')->all();

        $stranded = User::query()
            ->where('role', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->whereNull('disabled_at')
            ->whereNotIn('id', $linked === [] ? [0] : $linked)
            ->orderBy('id')->get();

        return $stranded->map(fn (User $user): array => $this->problem(
            'supervisor user', $user->id, 'record_missing', true, ['user_id' => $user->id],
        ))->all();
    }

    // ---- shared -----------------------------------------------------------------------

    /**
     * Whether the user's single grant points at this record's own target.
     *
     * `users:verify-assignments` already judges whether the grant is usable in
     * itself; what it cannot know is which record the grant is supposed to
     * agree with. That is the question here.
     *
     * @return list<string>
     */
    private function grantProblems(User $user, string $column, int $expectedId): array
    {
        /** @var Collection<int,UserScopeGrant> $grants */
        $grants = UserScopeGrant::query()->where('user_id', $user->id)->get();

        if ($grants->isEmpty()) {
            return ['assignment_missing'];
        }
        if ($grants->count() > 1) {
            return ['assignment_duplicate'];
        }

        return (int) $grants->first()->{$column} === $expectedId ? [] : ['assignment_mismatch'];
    }

    /**
     * One problem line: ids and a reason, never a name, email or chat id.
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function problem(string $type, int $recordId, string $reason, bool $blocking, array $extra = []): array
    {
        return [
            'type' => $type,
            'record_id' => $recordId,
            'reason' => $reason,
            'blocking' => $blocking,
        ] + $extra;
    }
}
