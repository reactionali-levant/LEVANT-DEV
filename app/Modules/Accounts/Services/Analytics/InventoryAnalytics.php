<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Analytics;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The account estate as it is RIGHT NOW, inside one person's account scope.
 *
 * A snapshot, never an event count: "suspended" here means the account's
 * `service_status` is `إيقاف مؤقت` today. A device stopped and reactivated this
 * month is active here and still counted once as a stop and once as a
 * reactivation by the request analytics — both are true, and they answer
 * different questions.
 *
 * Scope comes from `AccountScopeResolver::apply()` and nowhere else, so these
 * counts cover exactly the rows the accounts page would list for the same
 * person — including its rule that a Supervisor or a Sender never sees the
 * activation-ready pool. A person that resolver gives nothing gets null, and
 * the dashboard omits the section.
 *
 * The status and device type are on the restricted Sender/Supervisor
 * projection. The package split is the one figure read from a column that is
 * not — see `packageSplit()` — and it leaves as a plan category, never as an
 * amount. Nothing else financial is counted: `financial_status`, the billing
 * mailbox and رمز الأمين stay behind their own permission.
 */
final readonly class InventoryAnalytics
{
    public const KIND_CANONICAL = 'canonical';

    public const KIND_LEGACY = 'legacy';

    public const KIND_UNSET = 'unset';

    public const KIND_OTHER = 'other';

    private const PACKAGES = [AccountPackage::ONE_HUNDRED_GB, AccountPackage::UNLIMITED];

    public function __construct(private AccountScopeResolver $scopes) {}

    public function visibleTo(User $user): bool
    {
        return ! $this->scopes->resolve($user)->isEmpty();
    }

    /**
     * @return array<string,mixed>|null null when this person may see no account at all
     */
    public function summarize(User $user): ?array
    {
        if (! $this->visibleTo($user)) {
            return null;
        }

        $statuses = $this->statusBuckets($this->scoped($user)->toBase()
            ->select('service_status', DB::raw('COUNT(*) as n'))
            ->groupBy('service_status')
            ->pluck('n', 'service_status')
            ->all());

        return [
            'total' => array_sum(array_column($statuses, 'count')),
            'active_now' => $this->countOf($statuses, ServiceStatus::Active),
            'suspended_now' => $this->countOf($statuses, ServiceStatus::Suspended),
            'ready_now' => $this->countOf($statuses, ServiceStatus::ReadyForActivation),
            'not_yet_activated_now' => $this->countOf($statuses, ServiceStatus::NotYetActivated),
            'by_service_status' => $statuses,
            'by_device_type' => $this->split($user, 'device_type', array_map(fn (DeviceType $t): string => $t->value, DeviceType::cases())),
            'by_package' => $this->packageSplit($user),
        ];
    }

    /**
     * Accounts per plan, from `financial_value_amount` — LEVANT's own amount
     * for the plan's identity (`ProviderPlanValue`): 65.00 is 100GB, 130.00 is
     * Unlimited, and anything else, null included, is `unknown`.
     *
     * Not `package`. That column is written only by the activation workflow,
     * so most of the estate — everything activated before it — carried null
     * and the chart read almost entirely «غير محدد». The workbook keeps the
     * amount current, and the sync does too — but only on an account with no
     * commercial price link: a price-linked account's amount is as a person,
     * an import or Data Entry last set it (2026-11-10,
     * `ProviderFixedPlanComparison::isLegacyAmountPreserved()`), so the chart
     * counts it there rather than by the plan it is billed on.
     *
     * Read-only and category-only: the grouped amounts never leave this
     * method, and nothing is written back to `package` or anywhere else.
     * Grouped with `get()` rather than `pluck()`, because a pluck keyed by a
     * DECIMAL that a driver returns as a float truncates `65.5` to the array
     * key `65` — and 65.50 is not a plan.
     *
     * @return array{'100gb':int,unlimited:int,unknown:int}
     */
    private function packageSplit(User $user): array
    {
        $rows = $this->scoped($user)->toBase()
            ->select('financial_value_amount', DB::raw('COUNT(*) as n'))
            ->groupBy('financial_value_amount')
            ->get();

        $split = array_fill_keys(self::PACKAGES, 0) + ['unknown' => 0];
        foreach ($rows as $row) {
            $amount = $row->financial_value_amount;
            $package = ProviderPlanValue::packageFor($amount === null ? null : (string) $amount);
            $split[$package ?? 'unknown'] += (int) $row->n;
        }

        return $split;
    }

    /**
     * Accounts, active and suspended per hierarchy id, inside the scope.
     *
     * @param  'classification_id'|'entity_id'  $column
     * @return array<int,array{accounts:int,active:int,suspended:int}>
     */
    public function byHierarchy(User $user, string $column): array
    {
        $rows = $this->scoped($user)->toBase()
            ->whereNotNull($column)
            ->select($column, 'service_status', DB::raw('COUNT(*) as n'))
            ->groupBy($column, 'service_status')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->{$column};
            $out[$id] ??= ['accounts' => 0, 'active' => 0, 'suspended' => 0];
            $out[$id]['accounts'] += (int) $row->n;
            $status = ServiceStatus::match($row->service_status);
            if ($status === ServiceStatus::Active) {
                $out[$id]['active'] += (int) $row->n;
            } elseif ($status === ServiceStatus::Suspended) {
                $out[$id]['suspended'] += (int) $row->n;
            }
        }

        return $out;
    }

    /** Accounts filed under no Classification — only meaningful to a global viewer. */
    public function withoutClassification(User $user): int
    {
        return $this->scoped($user)->whereNull('classification_id')->count();
    }

    /**
     * Canonicalised through `ServiceStatus::match()` — the same closed alias
     * table the writes use — and NEVER guessed. Every approved status is always
     * present, zero included. The two retired words are named as legacy; an
     * empty value is `unset`; anything else is one `other` bucket, counted and
     * never mapped to active or suspended.
     *
     * @param  array<string,int|string>  $raw
     * @return list<array{status:?string,kind:string,count:int}>
     */
    private function statusBuckets(array $raw): array
    {
        $canonical = array_fill_keys(ServiceStatus::values(), 0);
        $legacy = [ServiceStatus::LEGACY_RESERVED => 0, ServiceStatus::LEGACY_INACTIVE => 0];
        $unset = 0;
        $other = 0;

        foreach ($raw as $value => $n) {
            $value = (string) $value;
            $match = ServiceStatus::match($value);
            if ($match !== null) {
                $canonical[$match->value] += (int) $n;
            } elseif (trim($value) === '') {
                $unset += (int) $n;
            } elseif (array_key_exists(trim($value), $legacy)) {
                $legacy[trim($value)] += (int) $n;
            } else {
                $other += (int) $n;
            }
        }

        $buckets = [];
        foreach ($canonical as $status => $count) {
            $buckets[] = ['status' => $status, 'kind' => self::KIND_CANONICAL, 'count' => $count];
        }
        foreach ($legacy as $status => $count) {
            if ($count > 0) {
                $buckets[] = ['status' => $status, 'kind' => self::KIND_LEGACY, 'count' => $count];
            }
        }
        if ($unset > 0) {
            $buckets[] = ['status' => null, 'kind' => self::KIND_UNSET, 'count' => $unset];
        }
        if ($other > 0) {
            $buckets[] = ['status' => null, 'kind' => self::KIND_OTHER, 'count' => $other];
        }

        return $buckets;
    }

    /** @param list<array{status:?string,kind:string,count:int}> $buckets */
    private function countOf(array $buckets, ServiceStatus $status): int
    {
        foreach ($buckets as $bucket) {
            if ($bucket['kind'] === self::KIND_CANONICAL && $bucket['status'] === $status->value) {
                return $bucket['count'];
            }
        }

        return 0;
    }

    /**
     * @param  list<string>  $known
     * @return array<string,int> every known value, plus `unknown` for anything unset or unrecognised
     */
    private function split(User $user, string $column, array $known): array
    {
        $counts = $this->scoped($user)->toBase()
            ->select($column, DB::raw('COUNT(*) as n'))
            ->groupBy($column)
            ->pluck('n', $column);

        $split = array_fill_keys($known, 0) + ['unknown' => 0];
        foreach ($counts as $value => $n) {
            $key = in_array((string) $value, $known, true) ? (string) $value : 'unknown';
            $split[$key] += (int) $n;
        }

        return $split;
    }

    /** @return Builder<StarlinkAccount> */
    private function scoped(User $user): Builder
    {
        return $this->scopes->apply(StarlinkAccount::query(), $user);
    }
}
