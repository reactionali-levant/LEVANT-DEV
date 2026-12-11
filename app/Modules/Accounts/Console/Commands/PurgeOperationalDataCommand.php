<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;

/**
 * Empty the accounts table and the hierarchy above it, before a real import.
 *
 * Four tables, in the only order the foreign keys allow: accounts, then
 * distribution places, then entities — with senders moved out of the way first,
 * because `intake_senders.entity_id` is RESTRICT and one sender is enough to
 * refuse the whole delete.
 *
 * **Dry by default.** It prints what it would destroy and what is standing in
 * the way, and writes nothing. `--force` is the only thing that deletes, and on
 * production it still asks.
 *
 * Two things it deliberately does NOT do:
 *
 *  - **Classifications are left alone.** They were not asked for, and every
 *    classification supervisor's approval authority is scoped to one. Deleting
 *    them would take the supervisors' assignments with them.
 *  - **A sender linked to a platform user is never deleted.** That row is a
 *    person, and `IntakeSender` refuses to delete one for the same reason a
 *    supervisor record is never deleted: its id is what the identity link
 *    hangs off. It is detached from its entity and deactivated instead, so the
 *    entity can go and the person can be reassigned rather than rebuilt.
 *
 * And one it refuses: an account named by an activation job. That job is
 * workflow history, the foreign key is RESTRICT, and deleting the row it points
 * at is not "clearing test data".
 */
final class PurgeOperationalDataCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'accounts:purge-operational-data
        {--force : actually delete; without it nothing is written}
        {--json : machine-readable output}';

    protected $description = 'Empty accounts, distribution places, entities and unlinked senders. Dry by default.';

    public function handle(AuditLogger $audit): int
    {
        $before = $this->census();

        if (! $this->option('force')) {
            $this->report($before, applied: false);

            return $before['blockers'] === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($before['blockers'] !== []) {
            $this->report($before, applied: false);
            $this->error('Nothing was deleted. Clear the blockers above first.');

            return self::FAILURE;
        }

        // Laravel's own production guard. On a box with no staging this is the
        // last thing between a typed command and an empty accounts table.
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        DB::transaction(function (): void {
            // Order is the foreign keys', not a preference. Every step here
            // exists because something downstream is RESTRICT.
            DB::table('starlink_accounts')->delete();

            // Eloquent, not the query builder: the model refuses to delete a
            // linked sender, and routing around that guard is exactly what it
            // is there to prevent.
            IntakeSender::query()->whereNull('user_id')->get()->each->delete();

            // The linked ones survive, detached and off the rota.
            IntakeSender::query()->whereNotNull('user_id')
                ->update(['entity_id' => null, 'is_active' => false]);

            // A pending invitation still names the entity it was going to land
            // in. The entity is going; the invitation is not, so it loses the
            // part that no longer exists rather than being destroyed.
            DB::table('intake_identity_provisionings')->whereNotNull('entity_id')
                ->update(['entity_id' => null]);

            /*
             * The Entity–Place relationships come out first.
             *
             * Both of that table's foreign keys are RESTRICT — a Place still
             * serving an Entity is not a Place anybody may delete, which is
             * exactly the protection wanted in normal operation and exactly
             * what blocks a deliberate purge. Removing the relationship is not
             * removing either side of it.
             */
            DB::table('entity_distribution_place_assignments')->delete();

            DB::table('distribution_places')->delete();
            DB::table('entities')->delete();
        }, 3);

        $after = $this->census();

        $audit->success('accounts', 'operational_data.purged', null, [
            'accounts_deleted' => $before['accounts'],
            'entities_deleted' => $before['entities'],
            'distribution_places_deleted' => $before['distribution_places'],
            'senders_deleted' => $before['unlinked_senders'],
            'senders_detached' => $before['linked_senders'],
            'scope_grants_lost' => $before['scope_grants_at_risk'],
        ]);

        $this->report($before, applied: true, after: $after);

        return self::SUCCESS;
    }

    /**
     * What is there, and what would stop the delete.
     *
     * @return array<string,mixed>
     */
    private function census(): array
    {
        $blockers = [];

        // The one hard stop. RESTRICT, and rightly: the job is a record of work
        // that happened to that account.
        $heldByJobs = DB::table('intake_activation_jobs')->whereNotNull('starlink_account_id')->count();
        if ($heldByJobs > 0) {
            $blockers[] = sprintf(
                '%d activation job(s) name an account. Those accounts cannot be deleted while the jobs exist.',
                $heldByJobs,
            );
        }

        return [
            'accounts' => DB::table('starlink_accounts')->count(),
            'entities' => DB::table('entities')->count(),
            'distribution_places' => DB::table('distribution_places')->count(),
            'unlinked_senders' => DB::table('intake_senders')->whereNull('user_id')->count(),
            'linked_senders' => DB::table('intake_senders')->whereNotNull('user_id')->count(),
            // Not deleted by this command — deleted BY THE DATABASE, on cascade,
            // when the entity or place they name goes. Counted because a user
            // silently losing their scope sees an empty screen and no reason.
            'scope_grants_at_risk' => DB::table('user_scope_grants')
                ->where(fn ($q) => $q->whereNotNull('entity_id')->orWhereNotNull('distribution_place_id'))
                ->count(),
            // Left alone, and said so rather than left to be noticed.
            'classifications_kept' => DB::table('classifications')->count(),
            'blockers' => $blockers,
        ];
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>|null  $after
     */
    private function report(array $before, bool $applied, ?array $after = null): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(
                ['applied' => $applied, 'before' => $before, 'after' => $after],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
            ));

            return;
        }

        $this->newLine();
        $this->line($applied ? '<options=bold>Deleted</>' : '<options=bold>Would delete</>');
        foreach ([
            'accounts' => 'accounts (starlink_accounts)',
            'distribution_places' => 'distribution places',
            'entities' => 'entities',
            'unlinked_senders' => 'senders with no platform user',
        ] as $key => $label) {
            $this->line(sprintf('  %-38s %d', $label, $before[$key]));
        }

        $this->newLine();
        $this->line('<options=bold>Kept</>');
        $this->line(sprintf('  %-38s %d', 'classifications (not requested)', $before['classifications_kept']));
        $this->line(sprintf(
            '  %-38s %d  (detached from their entity, deactivated)',
            'senders linked to a platform user', $before['linked_senders'],
        ));

        if ($before['scope_grants_at_risk'] > 0) {
            $this->newLine();
            $this->warn(sprintf(
                '%d scope grant(s) point at an entity or distribution place and will be removed by the database '
                .'on cascade. Those users will see no accounts until they are reassigned.',
                $before['scope_grants_at_risk'],
            ));
        }

        foreach ($before['blockers'] as $blocker) {
            $this->error('  '.$blocker);
        }

        if ($after !== null) {
            $this->newLine();
            $this->info(sprintf(
                'Now: %d account(s), %d entity/entities, %d distribution place(s), %d sender(s).',
                $after['accounts'], $after['entities'], $after['distribution_places'],
                $after['unlinked_senders'] + $after['linked_senders'],
            ));
        } elseif ($before['blockers'] === []) {
            $this->newLine();
            $this->comment('Nothing was written. Re-run with --force to delete.');
        }
    }
}
