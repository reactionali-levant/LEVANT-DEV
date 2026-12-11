<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One «طلبات المورد» task: an Operator asks the supplier to pay an account, or
 * to put a payment card on it — see the migration for the one-open and
 * one-open-note rules, and for why it is not an intake request.
 *
 * Every column is service-written through `forceFill`; nothing is mass
 * assignable.
 *
 * @property int $id
 * @property string $public_id
 * @property string $type
 * @property int|null $starlink_account_id
 * @property string $account_number
 * @property int|null $classification_id
 * @property string|null $note
 * @property string $status
 * @property int|null $open_slot
 * @property string $channel
 * @property int|null $requested_by_user_id
 * @property int|null $requested_by_operator_id
 * @property string $action_token_hash
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $outcome_note the supplier's reason for a «❌»
 * @property int|null $note_prompt_user_id
 * @property string|null $note_prompt_chat_id
 * @property int|null $note_prompt_open
 * @property string|null $note_prompt_state
 * @property Carbon|null $note_prompt_expires_at
 * @property Carbon|null $created_at
 */
final class IntakeSupplierTask extends Model
{
    /** «💳 طلب دفع» — pay the account. */
    public const TYPE_PAYMENT = 'payment';

    /** «💳 إضافة بطاقة للحساب» — put a payment card on the account. */
    public const TYPE_ADD_CARD = 'add_card';

    public const TYPES = [self::TYPE_PAYMENT, self::TYPE_ADD_CARD];

    /** Waiting for the supplier. */
    public const STATUS_OPEN = 'open';

    /** The supplier answered yes: paid, or the card added. Final. */
    public const STATUS_DONE = 'done';

    /** The supplier answered no, with their reason. Final. */
    public const STATUS_NOT_DONE = 'not_done';

    /**
     * An Operator withdrew it before the supplier answered («سحب الطلب»).
     * Final; `decided_by_user_id` is the Operator who withdrew it.
     */
    public const STATUS_CANCELLED = 'cancelled';

    public const PROMPT_SENDING = 'sending';

    public const PROMPT_AWAITING = 'awaiting';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'open_slot' => 'integer',
            'decided_at' => 'datetime',
            'note_prompt_open' => 'integer',
            'note_prompt_expires_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeSupplierTaskDelivery::class, 'task_id');
    }
}
