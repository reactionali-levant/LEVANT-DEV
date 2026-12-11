<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * One stretch of time an account was on one commercial plan and price.
 *
 * Append-only, like a price version: the only change an existing row accepts
 * is closing it — `effective_to` set once, from null. Rewriting a stretch would
 * re-price the months it covers, which is exactly what this table exists to
 * stop. Written only by `AccountCommercialPlanHistory`.
 *
 * @property int $id
 * @property int $starlink_account_id
 * @property ?int $commercial_plan_id
 * @property ?int $commercial_plan_price_id
 * @property ?int $commercial_price_quote_id
 * @property ?CarbonImmutable $effective_from
 * @property ?CarbonImmutable $effective_to
 * @property string $source
 * @property ?string $source_reference
 * @property bool $after_unrecorded_change
 */
final class AccountCommercialPlanPeriod extends Model
{
    public $timestamps = false;

    protected $table = 'account_commercial_plan_periods';

    protected $guarded = ['id'];

    protected $casts = [
        'starlink_account_id' => 'integer',
        'commercial_plan_id' => 'integer',
        'commercial_plan_price_id' => 'integer',
        'commercial_price_quote_id' => 'integer',
        'effective_from' => 'immutable_datetime',
        'effective_to' => 'immutable_datetime',
        'after_unrecorded_change' => 'boolean',
        'open_slot' => 'integer',
        'recorded_by_user_id' => 'integer',
        'recorded_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $period): void {
            // Closing — `effective_to` set once and the open slot released — is
            // the one change allowed, and only on a row that was still open.
            foreach (array_keys($period->getDirty()) as $column) {
                $closing = ($column === 'effective_to' && $period->getOriginal('effective_to') === null)
                    || ($column === 'open_slot' && $period->open_slot === null && $period->getOriginal('open_slot') !== null);
                if (! $closing) {
                    throw new RuntimeException("account_commercial_plan_period_immutable: {$column}");
                }
            }
        });

        self::deleting(function (): void {
            throw new RuntimeException('account_commercial_plan_period_undeletable');
        });
    }

    /** @return array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int} */
    public function state(): array
    {
        return [
            'commercial_plan_id' => $this->commercial_plan_id,
            'commercial_plan_price_id' => $this->commercial_plan_price_id,
            'commercial_price_quote_id' => $this->commercial_price_quote_id,
        ];
    }
}
