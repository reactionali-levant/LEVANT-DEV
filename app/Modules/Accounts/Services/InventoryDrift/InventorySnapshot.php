<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * The inventory fields of the estate, as one canonical, hashable document.
 *
 * Taken at the start of an inventory batch and again at its end, so the drift
 * report can say which field of which account moved in between. The rows are
 * canonical — fixed key order, ordered by id, one spelling per value whatever
 * the database engine hands back (SQLite answers `95` where MySQL answers
 * `95.00`) — so the same estate always hashes the same, and an export that was
 * edited after it was written is refused when it is read back.
 *
 * Read-only: one consistent read, no write, no audit. The document carries
 * financial values, so it is a server-side artifact for an administrator and
 * is written with owner-only permissions.
 */
final class InventorySnapshot
{
    public const FORMAT = 'levant.inventory_export';

    /**
     * 2 added the operational columns version 1 missed (the type, device
     * type, availability, ownership, notes, the financial status and Ameen
     * code, the legacy package, the pending hierarchy names and the
     * activation pool's state). A version-1 export holds none of them, so
     * comparing it with a version-2 one would call every account changed: it
     * is refused as unreadable instead.
     */
    public const VERSION = 2;

    /**
     * Every column an account's operation depends on, in canonical order.
     *
     * Left out, deliberately: provenance (`origin`, `source_reference`,
     * `created_by_user_id`), `row_color` (cosmetic), the pending hierarchy
     * HASHES (keyed from the names, which are here), the reservation and
     * activation stamps (`reserved_at`, `activated_at`, `activated_by_user_id`,
     * `manual_package_confirmed_at`, `allocation_order`), the legacy
     * `intake_party_id` and the legacy `entity` / `distribution_place` text
     * snapshots. A change to one of those alone is not seen by the field diff.
     */
    public const COLUMNS = [
        'id', 'account_number', 'acc_number', 'account_name', 'type', 'device_type', 'kit_number', 'serial_number', 'ut_number',
        'service_status', 'availability_status', 'ownership_type', 'notes',
        'payment_due_date', 'payment_date', 'billing_account', 'provider_alias',
        'financial_value_amount', 'financial_status', 'ameen_code',
        'commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id', 'package',
        'classification_id', 'entity_id', 'distribution_place_id',
        'pending_classification_name', 'pending_entity_name', 'pending_distribution_place_name',
        'allocation_status', 'inventory_service_status',
        'is_active', 'updated_at', 'updated_by_user_id',
    ];

    /** The row's own bookkeeping: exported to identify and date it, never compared as a field. */
    public const BOOKKEEPING = ['id', 'updated_at', 'updated_by_user_id'];

    private const INTEGER_COLUMNS = [
        'id', 'commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id',
        'classification_id', 'entity_id', 'distribution_place_id', 'updated_by_user_id',
    ];

    /** A `whereIn` list stays well under every engine's bound-parameter limit. */
    private const CHUNK = 500;

    /**
     * @param  list<string>|null  $accountNumbers  null exports every account
     * @return array<string,mixed>
     */
    public function build(?array $accountNumbers, CarbonImmutable $now): array
    {
        // One transaction, so a list read in chunks is still one point in time
        // on MySQL's REPEATABLE READ; it writes nothing.
        $rows = DB::transaction(function () use ($accountNumbers): array {
            $query = static fn () => DB::table('starlink_accounts')->select(self::COLUMNS);
            if ($accountNumbers === null) {
                return $query()->orderBy('id')->get()->all();
            }

            $found = [];
            foreach (array_chunk($accountNumbers, self::CHUNK) as $chunk) {
                foreach ($query()->whereIn('account_number', $chunk)->get() as $row) {
                    $found[(int) $row->id] = $row;
                }
            }
            ksort($found);

            return array_values($found);
        });

        $canonical = array_map(self::canonicalRow(...), $rows);
        $present = array_column($canonical, 'account_number');

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => $now->utc()->format('Y-m-d\TH:i:s\Z'),
            'scope' => $accountNumbers === null ? 'all' : 'list',
            'requested' => $accountNumbers === null ? null : count($accountNumbers),
            'missing_account_numbers' => $accountNumbers === null
                ? []
                : array_values(array_diff($accountNumbers, $present)),
            'row_count' => count($canonical),
            'sha256' => self::digest($canonical),
            'rows' => $canonical,
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    public static function digest(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * An export written by `build()`, with its digest checked against its rows.
     * The rows come back keyed by account id.
     *
     * @return array{exported_at:CarbonImmutable,scope:string,sha256:string,rows:array<int,array<string,mixed>>}
     *
     * @throws InvalidArgumentException inventory_export_unreadable | inventory_export_digest_mismatch
     */
    public static function read(string $path): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new InvalidArgumentException('inventory_export_unreadable');
        }
        try {
            $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('inventory_export_unreadable');
        }
        if (! is_array($document) || ($document['format'] ?? null) !== self::FORMAT
            || ($document['version'] ?? null) !== self::VERSION
            || ! is_array($document['rows'] ?? null) || ! is_string($document['sha256'] ?? null)
            || ! is_string($document['exported_at'] ?? null)) {
            throw new InvalidArgumentException('inventory_export_unreadable');
        }
        // The stored digest is the export's word about itself; recomputing it
        // is what proves the rows are the ones it was written with.
        if (! hash_equals($document['sha256'], self::digest($document['rows']))) {
            throw new InvalidArgumentException('inventory_export_digest_mismatch');
        }

        $rows = [];
        foreach ($document['rows'] as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null)) {
                throw new InvalidArgumentException('inventory_export_unreadable');
            }
            $rows[$row['id']] = $row;
        }

        return [
            'exported_at' => CarbonImmutable::parse($document['exported_at'])->utc(),
            'scope' => (string) ($document['scope'] ?? 'all'),
            'sha256' => $document['sha256'],
            'rows' => $rows,
        ];
    }

    /** @return list<string> the columns compared between two exports */
    public static function comparedColumns(): array
    {
        return array_values(array_diff(self::COLUMNS, self::BOOKKEEPING));
    }

    /**
     * One column's value in its canonical spelling — the export's, and the
     * one a value a trace recorded is compared in, so `95` written and
     * `95.00` exported are the same price, and `1` and `true` the same flag.
     *
     * @param  scalar|null  $value
     */
    public static function canonical(string $column, mixed $value): mixed
    {
        return match (true) {
            $value === null => null,
            in_array($column, self::INTEGER_COLUMNS, true) => is_numeric($value) ? (int) $value : (string) $value,
            $column === 'is_active' => is_bool($value) ? $value : (bool) (int) $value,
            $column === 'financial_value_amount' => self::amount($value),
            $column === 'payment_due_date' => self::date((string) $value),
            $column === 'updated_at' => StoredTime::parse((string) $value)->format('Y-m-d\TH:i:s\Z'),
            default => (string) $value,
        };
    }

    /** @return array<string,mixed> */
    private static function canonicalRow(object $row): array
    {
        $out = [];
        foreach (self::COLUMNS as $column) {
            $out[$column] = self::canonical($column, $row->{$column} ?? null);
        }

        return $out;
    }

    /**
     * Two decimal places, by string, never through a float: the column is a
     * DECIMAL and an export that rounds is one that disagrees with the row.
     */
    private static function amount(mixed $value): string
    {
        $text = is_float($value) ? number_format($value, 2, '.', '') : (string) $value;
        if (preg_match('/^(-?\d+)(?:\.(\d*))?$/', $text, $parts) !== 1) {
            return $text;
        }
        $fraction = $parts[2] ?? '';
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            return $text;
        }

        return $parts[1].'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }

    /** A date column read back with a midnight time on one engine and without it on the other. */
    private static function date(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}(?: 00:00:00)?$/', $value) === 1 ? substr($value, 0, 10) : $value;
    }
}
