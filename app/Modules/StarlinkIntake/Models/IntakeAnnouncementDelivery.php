<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeAnnouncementDelivery extends Model
{
    public const RECIPIENT_SENDER = 'sender';

    public const RECIPIENT_SUPERVISOR = 'supervisor';

    public const RECIPIENT_OPERATOR = 'operator';

    /** A Platform User named explicitly in the audience. */
    public const RECIPIENT_USER = 'user';

    /** The administrator's own chat, for a test. */
    public const RECIPIENT_ADMIN_USER = 'admin_user';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'announcement_id',
        'run_id',
        'recipient_type',
        'recipient_id',
        'telegram_id',
        'status',
        'telegram_message_id',
        'error_code',
        'error_description',
        'attempted_at',
    ];

    protected function casts(): array
    {
        return [
            'recipient_id' => 'integer',
            'telegram_message_id' => 'integer',
            'attempted_at' => 'datetime',
        ];
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(IntakeAnnouncement::class, 'announcement_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(IntakeAnnouncementRun::class, 'run_id');
    }
}
