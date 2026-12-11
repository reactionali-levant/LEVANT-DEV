<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One invoice image, belonging to one billing DATE.
 *
 * Not to an account and not to a ledger row: the supplier pays a whole mailbox
 * family in a sitting and keeps the screenshots for the sitting.
 *
 * @property int $id
 * @property string $public_id
 * @property CarbonImmutable $evidence_date
 * @property int $billing_day
 * @property string $disk_path
 * @property string $original_name
 * @property string $mime
 * @property int $bytes
 * @property string $sha256
 */
final class ProviderInvoiceEvidence extends Model
{
    /** The private disk. Declared here so no caller picks its own. */
    public const DISK = 'provider_invoices';

    protected $table = 'provider_invoice_evidence';

    /**
     * Deliberately empty, as on the ledger beside it.
     *
     * Every column is a server decision or a fact read off the uploaded bytes.
     * `disk_path` in particular is generated here and must never be reachable
     * from request input, so there is no mass-assignment surface to get wrong.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'evidence_date' => 'immutable_date',
            'uploaded_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'bytes' => 'integer',
            'billing_day' => 'integer',
        ];
    }

    /** @return BelongsTo<User,$this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /**
     * The images that still have bytes.
     *
     * A withdrawn row keeps its digest and its attribution and loses its file,
     * so every read path filters on this rather than on the file existing.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereNull('withdrawn_at');
    }

    public function isAvailable(): bool
    {
        return $this->withdrawn_at === null;
    }
}
