<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\AccountEstateCleanResetService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Delete the account estate, keeping exactly the classifications named.
 *
 * DRY RUN BY DEFAULT. Without `--execute` this reads and prints and changes
 * nothing, which is the mode anybody should run first and the mode this
 * defaults to precisely because the other one cannot be undone.
 *
 *   php artisan accounts:clean-reset --keep-classification=1 \
 *                                   --keep-classification=2 \
 *                                   --keep-classification=3
 *
 * The names are resolved and printed before anything is touched, so the
 * operator confirms against words rather than against numbers they typed.
 */
final class CleanResetCommand extends Command
{
    protected $signature = 'accounts:clean-reset
                            {--keep-classification=* : Classification id to preserve; give it exactly three times}
                            {--execute : Actually delete. Without this the command only reports.}';

    protected $description = 'Delete all accounts and obsolete hierarchy, keeping exactly three classifications. Dry run unless --execute.';

    public function handle(AccountEstateCleanResetService $service): int
    {
        /** @var list<string> $raw */
        $raw = (array) $this->option('keep-classification');
        $keep = array_map('intval', $raw);

        try {
            $plan = $this->option('execute')
                ? $service->execute($keep)
                : $service->plan($keep);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            $this->line('');
            $this->line('Usage: php artisan accounts:clean-reset --keep-classification=ID --keep-classification=ID --keep-classification=ID');

            return self::FAILURE;
        }

        $this->render($plan, (bool) $this->option('execute'));

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $plan */
    private function render(array $plan, bool $executed): void
    {
        $this->line('');
        $this->info($executed ? '== DONE — the estate was reset ==' : '== DRY RUN — nothing was changed ==');

        $this->line('');
        $this->info('Classifications KEPT');
        foreach ($plan['classifications_to_keep'] as $id => $name) {
            $this->line("  [{$id}]  {$name}");
        }

        $this->line('');
        $this->info('Classifications DELETED');
        if ($plan['classifications_to_delete'] === []) {
            $this->line('  (none)');
        }
        foreach ($plan['classifications_to_delete'] as $id => $name) {
            $this->line("  [{$id}]  {$name}");
        }

        $this->line('');
        $this->info('Counts');
        $this->line('  accounts deleted (all):        '.$plan['accounts_to_delete']);
        $this->line('  entities kept / deleted:       '.$plan['entities_to_keep'].' / '.$plan['entities_to_delete']);
        $this->line('  places kept / deleted:         '.$plan['places_to_keep'].' / '.$plan['places_to_delete']);
        $this->line('  place assignments deleted:     '.$plan['place_assignments_to_delete']);
        /*
         * The only hierarchy row this command CHANGES instead of deleting, and
         * it changes something being KEPT — so it is printed even when zero,
         * rather than appearing only on the runs where it happens to matter.
         */
        $this->line('  places re-anchored:            '.$plan['places_to_reanchor'].'   (kept, origin moved)');
        $this->line('  data-entry tasks deleted:      '.$plan['data_entry_tasks_to_delete']);
        $this->line('  activation jobs UNLINKED:      '.$plan['activation_jobs_to_unlink'].'   (kept, link released)');

        /*
         * Named in full, because a re-anchor is invisible in the counts above:
         * the Place stays, its id and public code stay, and only the Entity it
         * hangs off moves. An operator approving the run should see which
         * branch each one lands under before it happens.
         */
        if ($plan['reanchor_places'] !== []) {
            $this->line('');
            $this->info($executed ? 'Places RE-ANCHORED (kept)' : 'Places that WILL be re-anchored (kept)');
            foreach ($plan['reanchor_places'] as $move) {
                /*
                 * Three short lines rather than one wide one. A place name is
                 * Arabic and the entity names are not, so a single line mixes
                 * directions and wraps on a normal terminal — which is how the
                 * target entity ended up split in half the first time.
                 */
                $this->line(sprintf('  [%d]  %s', $move['place_id'], $move['place_name']));
                $this->line(sprintf('        from  [%d] %s', $move['from_entity_id'], $move['from_entity_name']));
                $this->line(sprintf('        to    [%d] %s', $move['to_entity_id'], $move['to_entity_name']));
            }
        }

        $this->line('');
        $this->info('Preserved — not touched by this command');
        $this->line('  provider billing entries:      '.$plan['provider_billing_entries_preserved']);
        $this->line('  invoice batches:               '.$plan['invoice_batches_preserved']);
        $this->line('  users:                         '.$plan['users_preserved']);
        $this->line('  roles, permissions, Telegram configuration, app configuration');

        $this->line('');
        if (! $executed) {
            $this->warn('This was a dry run. Re-run with --execute to apply it.');
            $this->line('Re-read the kept names above before you do; the deletion cannot be undone.');
        }
    }
}
