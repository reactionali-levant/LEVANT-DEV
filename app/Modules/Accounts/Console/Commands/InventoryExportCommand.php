<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\InventoryDrift\InventoryFile;
use App\Modules\Accounts\Services\InventoryDrift\InventorySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use JsonException;

/**
 * The inventory fields of the estate, written to a file at the start and the
 * end of an inventory batch, for `accounts:inventory-drift --begin-export /
 * --end-export`.
 *
 * Read-only against the database. The file carries financial values, so it
 * is created owner-only (0600), never over an existing file, and its rows are
 * never printed: the console shows counts and the digest.
 */
final class InventoryExportCommand extends Command
{
    protected $signature = 'accounts:inventory-export
        {--out= : the JSON file to create; refused if it exists}
        {--accounts= : a file of account numbers (one per line, a JSON list, or an inventory ledger); every account when absent}';

    protected $description = 'Read-only: snapshot the inventory fields of every account (or a list) to a hashed JSON file.';

    public function handle(InventorySnapshot $snapshot): int
    {
        $out = trim((string) $this->option('out'));
        if ($out === '') {
            $this->error('--out is required: the file to create.');

            return self::FAILURE;
        }
        $numbers = null;
        $list = $this->option('accounts');
        if ($list !== null) {
            $numbers = self::accountNumbers((string) $list);
            if ($numbers === null || $numbers === []) {
                $this->error('The --accounts file is unreadable or lists no account number.');

                return self::FAILURE;
            }
        }

        $document = $snapshot->build($numbers, CarbonImmutable::now());

        try {
            $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('The snapshot could not be encoded; nothing was written.');

            return self::FAILURE;
        }
        $written = InventoryFile::writeNew($out, $json."\n");
        if ($written !== InventoryFile::WRITTEN) {
            $this->error($written === InventoryFile::EXISTS
                ? 'The --out file exists already; nothing was written. Choose a new name.'
                : 'The --out file could not be written (missing or read-only directory).');

            return self::FAILURE;
        }

        $this->info('Read-only — nothing in the database was written.');
        $this->line('exported_at: '.$document['exported_at']);
        $this->line('rows: '.$document['row_count']);
        $this->line('sha256: '.$document['sha256']);
        if ($document['missing_account_numbers'] !== []) {
            $this->warn('Account numbers LEVANT does not hold: '.count($document['missing_account_numbers']).' (listed in the file).');
        }

        return self::SUCCESS;
    }

    /**
     * One number per line (blank lines and `#` comments skipped), a JSON list
     * of numbers, or a JSON object with `accounts` — so an inventory ledger
     * exports exactly the accounts it scans.
     *
     * @return list<string>|null
     */
    private static function accountNumbers(string $path): ?array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true, 32, JSON_BIGINT_AS_STRING);
        if (is_array($decoded)) {
            $items = array_is_list($decoded) ? $decoded : ($decoded['accounts'] ?? null);
            if (! is_array($items)) {
                return null;
            }
            $numbers = array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['account_number'] ?? null) : $item, $items);
        } else {
            $numbers = preg_split('/\R/', $raw) ?: [];
            $numbers = array_filter($numbers, static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'));
        }

        $clean = [];
        foreach ($numbers as $number) {
            if (! is_string($number) && ! is_int($number)) {
                return null;
            }
            $number = trim((string) $number);
            if ($number !== '') {
                $clean[$number] = true;
            }
        }

        // A numeric key comes back from array_keys() as an int.
        return array_map('strval', array_keys($clean));
    }
}
