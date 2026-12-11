<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Message content and the audience it is meant for — not a send.
 *
 * Each send is an `IntakeAnnouncementRun` with its own deliveries, so the same
 * announcement can be sent again (2026-10-16). `audience` is the saved
 * targeting definition (`AnnouncementAudience`); it is resolved afresh by
 * every run. The status and count columns describe the latest run, kept for
 * the list; the runs are the history.
 */
final class IntakeAnnouncement extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_PARTIAL_FAILED = 'partial_failed';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SENDING,
        self::STATUS_SENT,
        self::STATUS_PARTIAL_FAILED,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'created_by_user_id',
        'text',
        'audience',
        'status',
        'total_recipients',
        'success_count',
        'failed_count',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'total_recipients' => 'integer',
            'success_count' => 'integer',
            'failed_count' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeAnnouncementDelivery::class, 'announcement_id');
    }

    /** Every send, newest first. */
    public function runs(): HasMany
    {
        return $this->hasMany(IntakeAnnouncementRun::class, 'announcement_id')->orderByDesc('id');
    }
}
