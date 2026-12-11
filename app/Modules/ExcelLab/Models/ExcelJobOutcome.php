<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per input record processed by an ExcelJob. Records the outcome
 * status and a short machine-code detail; the record's content is never
 * persisted here.
 *
 * @property int      $id
 * @property int      $excel_job_id
 * @property int      $record_index
 * @property string   $status
 * @property string|null $detail_code
 */
final class ExcelJobOutcome extends Model
{
    public const STATUS_MATCHED   = 'matched';
    public const STATUS_UNMATCHED = 'unmatched';
    public const STATUS_AMBIGUOUS = 'ambiguous';
    public const STATUS_CONFLICT  = 'conflict';
    public const STATUS_ERROR     = 'error';

    protected $fillable = [
        'excel_job_id',
        'record_index',
        'status',
        'detail_code',
    ];

    protected function casts(): array
    {
        return [
            'record_index' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ExcelJob::class, 'excel_job_id');
    }
}
