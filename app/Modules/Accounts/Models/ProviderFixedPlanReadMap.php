<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/** Reviewed READ evidence only. Never consumed by provider write authorization. */
final class ProviderFixedPlanReadMap extends Model
{
    protected $guarded = ['*'];

    protected $casts = [
        'recurring_blocks' => 'array',
        'enabled' => 'boolean',
        'reviewed_at' => 'immutable_datetime',
        'valid_from' => 'immutable_datetime',
        'valid_to' => 'immutable_datetime',
    ];

    /**
     * Whether this row may bind a read observed at `$observedAt`, judged at
     * `$now`: enabled, reviewed by somebody before now, and inside its window
     * at both moments. The ONE rule — the resolver holds a row that fails it
     * (`mapping_not_active`), and the provisioning command calls a row that
     * fails it inactive rather than provisioned.
     */
    public function isUsableAt(CarbonImmutable $now, CarbonImmutable $observedAt): bool
    {
        return $this->enabled && $this->reviewed_at !== null && $this->reviewed_by_user_id !== null
            && ! $this->reviewed_at->isAfter($now) && $this->valid_from !== null
            && ! $this->valid_from->isAfter($observedAt) && ! $this->valid_from->isAfter($now)
            && ($this->valid_to === null || ($this->valid_to->greaterThan($now) && $this->valid_to->greaterThan($observedAt)));
    }
}
