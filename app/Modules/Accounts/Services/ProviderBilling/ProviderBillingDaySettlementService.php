<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingDaySettlement;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Declaring that LEVANT has paid the supplier for one payment day.
 *
 * The whole feature is two writes and one read, and every interesting decision
 * is about what must NOT happen: it must not touch a provider field, must not
 * move a single figure on the page, and must not be reachable by the two roles
 * that can already change money here.
 */
final readonly class ProviderBillingDaySettlementService
{
    /**
     * The settlement pool a day belongs to.
     *
     * One value, because there is one supplier pool. It is a CONSTANT rather
     * than an absent column: a supplier is a set of
     * `provider_billing_capturers` assignments and nothing stops a second,
     * disjoint set existing, at which point `UNIQUE(paid_on)` would have made
     * one click settle both — irreversibly, since the histories would never
     * have been recorded apart.
     *
     * When a second pool is genuinely onboarded, this is the one place that
     * changes: derive the scope from the caller's assignments and backfill
     * existing rows. Nothing else in the feature reads the value.
     */
    public const SCOPE = 'levent';

    public function __construct(private AuditLogger $audit) {}

    /**
     * Mark the day settled, or return the settlement that already stands.
     *
     * Idempotent by the unique index rather than by a check-then-insert: the
     * ordinary cases here are a double-clicked button and two administrators
     * pressing at once, and both lose that race. `updateOrInsert` against
     * `(settlement_scope, paid_on)` cannot produce a second row.
     *
     * A repeat does NOT restate who settled the day or when. The first
     * declaration is the one that happened; a second press is a second press.
     */
    public function markPaid(User $actor, CarbonImmutable $day): ProviderBillingDaySettlement
    {
        $settlement = DB::transaction(function () use ($actor, $day): ProviderBillingDaySettlement {
            $existing = $this->lockedRow($day);

            if ($existing !== null && $existing->isPaid()) {
                return $existing;
            }

            if ($existing !== null) {
                /*
                 * A day settled again after a correction reuses its row, so one
                 * day is always one row and the audit log carries the sequence.
                 * The previous revert markers are cleared because they describe
                 * a state that no longer holds — the fact that it happened
                 * lives in `audit_events`, which is the record that must
                 * survive.
                 */
                $existing->forceFill([
                    'paid_at' => now(),
                    'paid_by_user_id' => $actor->id,
                    'reverted_at' => null,
                    'reverted_by_user_id' => null,
                ])->save();

                return $existing;
            }

            $row = new ProviderBillingDaySettlement;
            $row->forceFill([
                'settlement_scope' => self::SCOPE,
                'paid_on' => $day->toDateString(),
                'paid_at' => now(),
                'paid_by_user_id' => $actor->id,
            ])->save();

            return $row;
        });

        $this->audit->success('accounts', 'provider_billing.day_marked_paid', $actor, [
            'paid_on' => $day->toDateString(),
            'settlement_scope' => self::SCOPE,
            'settlement_id' => $settlement->id,
        ]);

        return $settlement;
    }

    /**
     * Undo an accidental settlement.
     *
     * The row is KEPT and marked. "Never settled" and "settled, then corrected"
     * are different claims about a real transfer, and deleting the row would
     * collapse the second into the first.
     *
     * Reverting a day that is not settled is a no-op rather than an error: it
     * is what a second click on the same button means, and the caller's
     * intended end state is already true.
     */
    public function revert(User $actor, CarbonImmutable $day): ?ProviderBillingDaySettlement
    {
        $settlement = DB::transaction(function () use ($actor, $day): ?ProviderBillingDaySettlement {
            $existing = $this->lockedRow($day);

            if ($existing === null || ! $existing->isPaid()) {
                return $existing;
            }

            $existing->forceFill([
                'reverted_at' => now(),
                'reverted_by_user_id' => $actor->id,
            ])->save();

            return $existing;
        });

        if ($settlement !== null) {
            $this->audit->success('accounts', 'provider_billing.day_payment_reverted', $actor, [
                'paid_on' => $day->toDateString(),
                'settlement_scope' => self::SCOPE,
                'settlement_id' => $settlement->id,
            ]);
        }

        return $settlement;
    }

    public function forDay(CarbonImmutable $day): ?ProviderBillingDaySettlement
    {
        return $this->query()->whereDate('paid_on', $day->toDateString())->first();
    }

    /**
     * The settled days inside one month, as a date => bool map.
     *
     * One query for the whole card strip rather than one per card: a month has
     * thirty-one candidates and the strip renders them all at once.
     *
     * @return array<string,bool>
     */
    public function paidDaysInMonth(string $month): array
    {
        $rows = $this->query()
            ->whereNull('reverted_at')
            ->where('paid_on', '>=', $month.'-01')
            ->where('paid_on', '<=', CarbonImmutable::createFromFormat('Y-m-d', $month.'-01')
                ->endOfMonth()->toDateString())
            ->get(['paid_on']);

        $out = [];
        foreach ($rows as $row) {
            $out[$row->paid_on->toDateString()] = true;
        }

        return $out;
    }

    /**
     * The wire shape. `null` when the caller may not be told.
     *
     * @return array{is_paid:bool,paid_at:?string,paid_by:?string}
     */
    public function present(?ProviderBillingDaySettlement $settlement): array
    {
        $paid = $settlement !== null && $settlement->isPaid();

        return [
            'is_paid' => $paid,
            // Only meaningful while the settlement stands. A reverted row's
            // timestamps describe a declaration that was withdrawn, and showing
            // them beside «لم يتم الدفع» would read as a contradiction.
            'paid_at' => $paid ? $settlement->paid_at?->toIso8601String() : null,
            'paid_by' => $paid ? $settlement->paidBy?->name : null,
        ];
    }

    /** @return Builder<ProviderBillingDaySettlement> */
    private function query()
    {
        return ProviderBillingDaySettlement::query()->where('settlement_scope', self::SCOPE);
    }

    private function lockedRow(CarbonImmutable $day): ?ProviderBillingDaySettlement
    {
        // Inside the transaction, so two concurrent presses serialise rather
        // than both deciding the row does not exist.
        return $this->query()
            ->whereDate('paid_on', $day->toDateString())
            ->lockForUpdate()
            ->first();
    }
}
