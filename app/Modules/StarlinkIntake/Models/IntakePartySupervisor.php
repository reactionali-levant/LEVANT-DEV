<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * A Telegram identity allowed to approve activation requests for one
 * classification.
 *
 * `classification_id` is the canonical owner and decides approval authority.
 * `intake_party_id` is retained for the compatibility window only.
 *
 * A supervisor does not become a lookup-bot user, and a lookup-bot user does
 * not become a supervisor: the two bots' identity models never confer one
 * another.
 *
 * @property int $id
 * @property int|null $classification_id
 * @property int $intake_party_id deprecated; kept until the contract release
 * @property string $name
 * @property string $telegram_id
 * @property bool $is_active
 * @property int|null $added_by_user_id
 */
final class IntakePartySupervisor extends Model
{
    private bool $allowHardDelete = false;

    /**
     * `user_id` is deliberately absent: it is written only by
     * SupervisorIdentityService, never from a request payload.
     */
    protected $fillable = ['classification_id', 'intake_party_id', 'name', 'telegram_id', 'is_active', 'added_by_user_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * The platform user this supervisor identity belongs to, once linked.
     *
     * Linking never replaces the row. `intake_submissions.approved_by_supervisor_id`
     * and `rejected_by_supervisor_id` point at this primary key, so creating a
     * new row for the same person would detach every approval they granted.
     */
    /**
     * The active Classification Supervisor rows this chat speaks as.
     *
     * A row linked to a Platform User answers only while that user holds this
     * chat and is not disabled. The user's chat is the person's —
     * `TelegramLinkService` moves every linked row with it — so a row left on
     * another number, or behind a disabled account, speaks for nobody. A row
     * with no user is a compatibility identity from before Supervisors had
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
     * COMPATIBILITY SHIM — remove with `intake_party_id` in the contract release.
     *
     * Approval is authorised by comparing the supervisor's classification with
     * the submission's. A supervisor written with only the deprecated party
     * column would therefore be silently unable to approve anything, so the
     * invariant is enforced here once rather than at every writer.
     *
     * Only ever fills a null — an explicit classification always wins.
     */
    protected static function booted(): void
    {
        self::saving(function (self $supervisor): void {
            if ($supervisor->classification_id !== null || $supervisor->intake_party_id === null) {
                return;
            }

            $supervisor->classification_id = IntakeParty::query()
                ->whereKey($supervisor->intake_party_id)
                ->value('classification_id');
        });

        // A supervisor identity is never deleted. Its primary key is the only
        // record of who approved or rejected each activation request, and the
        // person it names may have left years ago — there is nothing to
        // reconstruct it from. Removing somebody from the rota is what
        // `is_active = false` means, and that is what every route does.
        //
        // Enforced on the model rather than only in the service so a future
        // caller, a console script or a seeder cannot route around it. The
        // approval foreign keys are `ON DELETE RESTRICT` as well; this guard
        // catches the case the database cannot, a supervisor that has not
        // decided anything *yet* and whose row would otherwise vanish along
        // with its platform-user link.
        self::deleting(function (self $supervisor): void {
            if ($supervisor->allowHardDelete) {
                return;
            }
            throw new RuntimeException(
                "supervisor_delete_forbidden: deactivate supervisor #{$supervisor->id} instead"
            );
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

    /**
     * @deprecated The intake party is no longer the business owner; use
     *             classification().
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(IntakeParty::class, 'intake_party_id');
    }
}
