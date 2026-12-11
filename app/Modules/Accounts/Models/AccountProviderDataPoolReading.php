<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Latest clean live read of an account's data pool; separate from customer
 * and supplier money, like `AccountProviderPlanReading`.
 *
 * @property int $starlink_account_id
 * @property ?string $service_line_id
 * @property ?string $subscription_reference_id
 * @property ?string $data_pool_id
 * @property ?string $base_product_id
 * @property ?string $data_product_type
 * @property list<array{product_id:string,units:int,unit_bytes:?int}>|null $recurring_blocks
 * @property list<array{product_id:string,count:int,bytes:?int,type:?string,starts_at:?string,expires_at:?string}>|null $current_blocks
 * @property ?int $usage_limit_bytes
 * @property ?bool $automatic_top_up
 * @property Carbon $observed_at
 */
final class AccountProviderDataPoolReading extends Model
{
    protected $guarded = ['*'];

    protected $primaryKey = 'starlink_account_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = [
        'recurring_blocks' => 'array',
        'current_blocks' => 'array',
        'usage_limit_bytes' => 'integer',
        'automatic_top_up' => 'boolean',
        'observed_at' => 'datetime',
    ];

    /** Recurring units per product id, zeros dropped: what renews each cycle. @return array<string,int> */
    public function recurringUnits(): array
    {
        $units = [];
        foreach ((array) $this->recurring_blocks as $block) {
            if (($block['units'] ?? 0) > 0) {
                $units[(string) $block['product_id']] = ($units[(string) $block['product_id']] ?? 0) + (int) $block['units'];
            }
        }
        ksort($units);

        return $units;
    }
}
