<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * What the inventory worker says it did: per account, when its scan finished
 * and which provider syncs were its own.
 *
 *     {batch, hermes_user_id?, accounts: [{account_number, scanned_at, sync_operation_ids: [uuid…]}]}
 *
 * Refused whole on the first malformed entry, by name. A time without an
 * offset is refused rather than read in some timezone: the whole report turns
 * on "after the scan", and a guessed zone moves that boundary by hours. An
 * account listed twice is refused rather than reconciled — which of two scans
 * counts is the worker's to say, not this reader's.
 *
 * Ids are kept exact: a `hermes_user_id` above 2^53 or written as a string is
 * read as the integer it names, never through a float.
 */
final readonly class InventoryLedger
{
    private const OFFSET_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})$/';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * @param  list<array{account_number:string,scanned_at:CarbonImmutable,sync_operation_ids:list<string>}>  $accounts
     */
    private function __construct(
        public ?string $batch,
        public ?int $hermesUserId,
        public array $accounts,
        public string $sha256,
    ) {}

    /** @throws InvalidArgumentException a `ledger_*` reason naming the entry */
    public static function read(string $path): self
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new InvalidArgumentException('ledger_unreadable');
        }
        try {
            $document = json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('ledger_not_json');
        }
        if (! is_array($document) || array_is_list($document) || ! is_array($document['accounts'] ?? null)
            || ! array_is_list($document['accounts']) || $document['accounts'] === []) {
            throw new InvalidArgumentException('ledger_accounts_missing');
        }

        $batch = $document['batch'] ?? null;
        if ($batch !== null && ! is_string($batch) && ! is_int($batch)) {
            throw new InvalidArgumentException('ledger_batch_invalid');
        }

        $hermes = array_key_exists('hermes_user_id', $document) && $document['hermes_user_id'] !== null
            ? self::userId($document['hermes_user_id'], 'ledger_hermes_user_id_invalid')
            : null;

        $accounts = [];
        $seen = [];
        foreach ($document['accounts'] as $index => $entry) {
            $where = "accounts[{$index}]";
            if (! is_array($entry)) {
                throw new InvalidArgumentException("ledger_entry_invalid:{$where}");
            }
            $number = $entry['account_number'] ?? null;
            if (! is_string($number) || trim($number) === '') {
                throw new InvalidArgumentException("ledger_account_number_invalid:{$where}");
            }
            $number = trim($number);
            if (isset($seen[$number])) {
                throw new InvalidArgumentException("ledger_account_duplicated:{$where}");
            }
            $seen[$number] = true;

            $scanned = $entry['scanned_at'] ?? null;
            if (! is_string($scanned) || preg_match(self::OFFSET_TIME, $scanned) !== 1) {
                throw new InvalidArgumentException("ledger_scanned_at_invalid:{$where}");
            }

            $operations = $entry['sync_operation_ids'] ?? [];
            if (! is_array($operations) || ! array_is_list($operations)) {
                throw new InvalidArgumentException("ledger_sync_operation_ids_invalid:{$where}");
            }
            $ids = [];
            foreach ($operations as $operation) {
                $id = is_string($operation) ? strtolower(trim($operation)) : '';
                if (preg_match(self::UUID, $id) !== 1) {
                    throw new InvalidArgumentException("ledger_sync_operation_id_invalid:{$where}");
                }
                $ids[] = $id;
            }

            $accounts[] = [
                'account_number' => $number,
                'scanned_at' => CarbonImmutable::parse($scanned)->utc(),
                'sync_operation_ids' => array_values(array_unique($ids)),
            ];
        }

        return new self($batch === null ? null : (string) $batch, $hermes, $accounts, hash('sha256', $raw));
    }

    /**
     * A positive integer id, given as a JSON integer or a string of digits —
     * never a float, which has already lost the low bits of a large id.
     *
     * @throws InvalidArgumentException $reason
     */
    public static function userId(mixed $value, string $reason): int
    {
        $text = match (true) {
            is_int($value) => (string) $value,
            is_string($value) => trim($value),
            default => '',
        };
        $id = preg_match('/^[1-9]\d{0,18}$/', $text) === 1 ? filter_var($text, FILTER_VALIDATE_INT) : false;
        if ($id === false) {
            throw new InvalidArgumentException($reason);
        }

        return $id;
    }

    /** The earliest scan, the start of everything the report can call "after". */
    public function earliestScan(): CarbonImmutable
    {
        return min(array_column($this->accounts, 'scanned_at'));
    }

    /** @return array<string,string> operation id → the account it was listed under */
    public function operationAccounts(): array
    {
        $out = [];
        foreach ($this->accounts as $account) {
            foreach ($account['sync_operation_ids'] as $id) {
                $out[$id] = $account['account_number'];
            }
        }

        return $out;
    }
}
