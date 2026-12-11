<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One send of an announcement: a test to the sender's own chat, or a send to
 * the audience as it resolved at that moment.
 *
 * Immutable once finished. It keeps the text it sent and the audience it
 * resolved, so a later edit of the announcement, or a re-send to a changed
 * audience, never rewrites what an earlier run did.
 */
final class IntakeAnnouncementRun extends Model
{
    public const KIND_TEST = 'test';

    public const KIND_SEND = 'send';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_PARTIAL_FAILED = 'partial_failed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'announcement_id',
        'started_by_user_id',
        'kind',
        'text_snapshot',
        'audience_snapshot',
        'status',
        'recipient_count',
        'sent_count',
        'failed_count',
        'skipped_count',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'audience_snapshot' => 'array',
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(IntakeAnnouncement::class, 'announcement_id');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeAnnouncementDelivery::class, 'run_id');
    }
}
