<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * A Telegram chat allowed to file intake requests, belonging to one
 * classification.
 *
 * `classification_id` is the canonical owner and what every reader uses.
 * `party_id` is retained for the compatibility window only and is dropped in
 * the contract release (`IntakePartyOwnershipContractTest::ALLOWLIST`).
 *
 * @property int $id
 * @property string $telegram_id
 * @property string $label
 * @property int|null $classification_id
 * @property int|null $party_id deprecated; kept until the contract release
 * @property bool $is_active
 * @property int|null $added_by_user_id
 */
final class IntakeSender extends Model
{
    private bool $allowHardDelete = false;

    /**
     * `user_id` and `entity_id` are deliberately absent.
     *
     * Both are trust-bearing: one names the human this chat belongs to, the
     * other names the branch they may file into. They are written only by
     * SenderIdentityService via forceFill, after it has validated the hierarchy
     * and taken the row lock — never from a request payload. Same rule the
     * platform applies to `users.role`; see .claude/rules/laravel-api.md § 7.
     */
    protected $fillable = ['telegram_id', 'label', 'classification_id', 'party_id', 'is_active', 'added_by_user_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * COMPATIBILITY SHIM — remove together with `party_id` in the contract
     * release.
     *
     * During the transition both columns exist and must agree. A writer that
     * still supplies only the deprecated `party_id` would otherwise create a
     * sender the switched readers cannot see at all, because they key on
     * `classification_id` — a silent authorisation failure rather than a visible
     * error.
     *
     * So the invariant "a sender's classification is its party's classification"
     * is enforced here once, instead of at every call site. It only ever fills a
     * null; an explicitly set classification always wins, so an administrator
     * moving a sender is never overridden.
     */
    protected static function booted(): void
    {
        self::saving(function (self $sender): void {
            if ($sender->classification_id !== null || $sender->party_id === null) {
                return;
            }

            $sender->classification_id = IntakeParty::query()
                ->whereKey($sender->party_id)
                ->value('classification_id');
        });

        // A sender that has been linked to a platform user is a person, not an
        // allow-list line, and deleting it would take the account's entity
        // assignment and its identity link with it. Deactivate instead — the
        // sender workspace has no delete at all, and the legacy allow-list
        // screen now deactivates a linked row rather than removing it.
        //
        // An unlinked row is still just a chat id somebody typed in, and the
        // allow-list screen may still remove one of those.
        self::deleting(function (self $sender): void {
            if ($sender->user_id !== null && ! $sender->allowHardDelete) {
                throw new RuntimeException(
                    "sender_delete_forbidden: deactivate sender #{$sender->id} instead"
                );
            }
        });
    }

    /** Called only by the identity service after a locked reference check. */
    public function deleteUnreferenced(): bool
    {
        $this->allowHardDelete = true;

        return (bool) $this->delete();
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    /** The platform user this Telegram identity belongs to, once linked. */
    /**
     * The active Sender this chat speaks as.
     *
     * A row linked to a Platform User answers only while that user holds this
     * chat and is not disabled. The user's chat is the person's —
     * `TelegramLinkService` moves every linked row with it — so a row left on
     * another number, or behind a disabled account, speaks for nobody. A row
     * with no user is a compatibility identity from before Senders had
     * accounts and answers by its own chat, as it always did.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAnsweringTo(Builder $query, string $chatId): Builder
    {
        return $query->where($query->qualifyColumn('telegram_id'), $chatId)
            ->where($query->qualifyColumn('is_active'), true)
            ->where(fn (Builder $linked) => $linked->whereNull($query->qualifyColumn('user_id'))
                ->orWhereHas('user', fn (Builder $user) => $user->whereNull('disabled_at')->where('telegram_chat_id', $chatId)));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The entity this sender files under.
     *
     * Null for every record created before the identity work: a sender row knew
     * only its classification, and which of that classification's entities was
     * meant is not derivable from anything stored.
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'entity_id');
    }

    /**
     * @deprecated The intake party is no longer the business owner; use
     *             classification(). Retained so historical reads keep working
     *             until the contract release drops the column.
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(IntakeParty::class, 'party_id');
    }
}
