<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use Illuminate\Console\Command;

/**
 * Step 1 of the one-off historical repair: what to go and look up.
 *
 * ## Why a file and not a request
 *
 * The rows are in LEVANT's database; the Starlink session is in the owner's
 * browser. LEVANT must never authenticate to Starlink, and the browser must
 * never post a provider cookie to LEVANT, so the two meet through two files
 * the owner carries between them.
 *
 * That also means this repair adds no HTTP endpoint. An endpoint that rewrites
 * committed financial attribution would be permanent attack surface for a job
 * that runs once.
 *
 * ## What it emits
 *
 * The minimum the collector needs to ask the provider the right questions: the
 * ACC to look up and the capture instant that bounds the search. `amount_usd`
 * and `provider_currency` travel for the human reading the dry-run, and are
 * deliberately NOT matching inputs — see ProviderBillingRepairPlanner.
 *
 * No secrets: no login, no token, no note, no actor.
 */
final class ExportProviderBillingRepairManifestCommand extends Command
{
    protected $signature = 'provider-billing:repair-export
        {--out= : where to write the manifest (default storage/app/private/provider-billing-repair/manifest.json)}
        {--month= : limit to one billing month, YYYY-MM}';

    protected $description = 'Export the legacy Provider Billing rows a historical repair would examine';

    public function handle(): int
    {
        $query = ProviderBillingEntry::query()
            ->current()
            /*
             * `legacy` only, and never `unavailable` or `pending`.
             *
             * Those two are decisions a live capture already made from real
             * provider evidence. `legacy` means "captured before any of this
             * existed and not yet proven", which is exactly the set that can
             * still be improved.
             */
            ->where('invoice_attribution_state', ProviderBillingEntry::ATTRIBUTION_LEGACY)
            ->orderBy('id');

        $month = $this->option('month');
        if (is_string($month) && $month !== '') {
            $query->where('billing_month', $month);
        }

        $rows = [];
        $query->chunk(500, function ($entries) use (&$rows): void {
            foreach ($entries as $entry) {
                $rows[] = [
                    'entry_public_id' => $entry->public_id,
                    'acc' => $entry->acc_snapshot,
                    // The capture instant. The collector needs it because the
                    // window is anchored on it.
                    'recorded_at' => $entry->recorded_at?->toIso8601String(),
                    'billing_month' => $entry->billing_month,
                    'stored_due_date' => $entry->due_date?->toDateString(),
                    // Context for the person reading the plan, never a matcher.
                    'amount_usd' => $entry->amount_usd,
                    'provider_currency' => $entry->provider_currency,
                ];
            }
        });

        $path = $this->resolvePath((string) ($this->option('out') ?? ''), 'manifest.json');
        $accs = array_values(array_unique(array_filter(array_column($rows, 'acc'))));

        @mkdir(dirname($path), 0o775, true);
        file_put_contents($path, json_encode([
            'generated_at' => now()->toIso8601String(),
            'entry_count' => count($rows),
            // De-duplicated, because the collector asks the provider once per
            // ACC however many rows reference it.
            'accounts' => $accs,
            'entries' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->info(sprintf(
            'Wrote %d legacy rows across %d accounts to %s',
            count($rows), count($accs), $path,
        ));

        if ($rows === []) {
            $this->line('Nothing to repair — no rows are in the legacy state.');
        }

        return self::SUCCESS;
    }

    private function resolvePath(string $option, string $default): string
    {
        return $option !== ''
            ? $option
            : storage_path('app/private/provider-billing-repair/'.$default);
    }
}
