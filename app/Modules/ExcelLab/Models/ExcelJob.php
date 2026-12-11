<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row per upload-to-output cycle. Lifecycle is owned by ExcelJobService;
 * controllers never write to this model directly.
 *
 * Sensitive / state-bearing fields (`state`, `*_path`, `failure_code`,
 * `*_at` timestamps, counters) stay OUT of $fillable. They mutate via
 * service methods using forceFill() so a stray ::create() / ::update()
 * call cannot transition state behind the orchestrator's back.
 *
 * @property int                $id
 * @property string             $uuid
 * @property int|null           $user_id
 * @property string             $format_key
 * @property string             $format_version
 * @property string             $state
 * @property string             $input_filename_hash
 * @property int                $input_size_bytes
 * @property string             $input_extension
 * @property string|null        $input_path
 * @property \Carbon\Carbon|null $input_retain_until
 * @property \Carbon\Carbon|null $input_deleted_at
 * @property string|null        $reference_filename_hash
 * @property int|null           $reference_size_bytes
 * @property string|null        $reference_extension
 * @property string|null        $reference_path
 * @property \Carbon\Carbon|null $reference_deleted_at
 * @property string|null        $output_path
 * @property int|null           $output_size_bytes
 * @property \Carbon\Carbon|null $output_expires_at
 * @property \Carbon\Carbon|null $output_expired_at
 * @property string|null        $preview_path
 * @property \Carbon\Carbon|null $preview_expires_at
 * @property \Carbon\Carbon|null $preview_expired_at
 * @property string|null        $report_path
 * @property string|null        $failure_code
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $completed_at
 * @property int|null           $duration_ms
 * @property int                $parsed_count
 * @property int                $matched_count
 * @property int                $ambiguous_count
 * @property int                $conflict_count
 * @property int                $error_count
 * @property int                $superseded_count
 * @property string|null        $unverified_output_path
 */
final class ExcelJob extends Model
{
    public const STATE_QUEUED            = 'queued';
    public const STATE_PARSING           = 'parsing';
    public const STATE_MATCHING          = 'matching';
    public const STATE_PREVIEWING        = 'previewing';
    public const STATE_AWAITING_CONFIRM  = 'awaiting_confirm';
    public const STATE_WRITING           = 'writing';
    public const STATE_VERIFYING         = 'verifying';
    public const STATE_READY             = 'ready';
    public const STATE_FAILED            = 'failed';

    /** @var array<int, string> */
    public const TERMINAL_STATES = [self::STATE_READY, self::STATE_FAILED];

    protected $fillable = [
        'uuid',
        'user_id',
        'format_key',
        'format_version',
        'input_filename_hash',
        'input_size_bytes',
        'input_extension',
        'input_path',
        'input_retain_until',
        'reference_filename_hash',
        'reference_size_bytes',
        'reference_extension',
        'reference_path',
    ];

    protected function casts(): array
    {
        return [
            'input_retain_until'    => 'datetime',
            'input_deleted_at'      => 'datetime',
            'reference_deleted_at'  => 'datetime',
            'output_expires_at'     => 'datetime',
            'output_expired_at'     => 'datetime',
            'preview_expires_at'    => 'datetime',
            'preview_expired_at'    => 'datetime',
            'started_at'            => 'datetime',
            'completed_at'          => 'datetime',
            'input_size_bytes'      => 'integer',
            'reference_size_bytes'  => 'integer',
            'output_size_bytes'     => 'integer',
            'duration_ms'           => 'integer',
            'parsed_count'          => 'integer',
            'matched_count'         => 'integer',
            'ambiguous_count'       => 'integer',
            'conflict_count'        => 'integer',
            'error_count'           => 'integer',
            'superseded_count'      => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outcomes(): HasMany
    {
        return $this->hasMany(ExcelJobOutcome::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, self::TERMINAL_STATES, true);
    }
}
