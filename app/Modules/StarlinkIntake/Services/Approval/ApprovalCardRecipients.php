<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Approval;

use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who is sent a Supervisor approval card for a request — one rule for the
 * ordinary card (`IntakeApprovalService::requestApproval`) and the durable
 * conversion card (`ConversionApprovalDeliveryService`), so the two cannot
 * disagree about who may be asked.
 */
final readonly class ApprovalCardRecipients
{
    public function __construct(private SupervisorApprovalAuthority $authority) {}

    /**
     * The Classification's active, live Supervisors with a Telegram chat.
     *
     * @return Collection<int,IntakePartySupervisor>
     */
    public function candidatesFor(IntakeSubmission $submission): Collection
    {
        if ($submission->classification_id === null) {
            return collect();
        }

        return IntakePartySupervisor::query()
            ->where('classification_id', $submission->classification_id)
            ->where('is_active', true)
            // A revoked account is not sent the decision either. Delivering an
            // approval card to somebody who cannot act on it is an invitation
            // to a support ticket, and a leak of the request to a former
            // employee's phone.
            ->tap(fn (Builder $q) => self::scopeToLiveIdentities($q))
            ->get()
            ->filter(fn (IntakePartySupervisor $supervisor): bool => $supervisor->telegram_id !== '')
            ->unique('telegram_id')
            ->values();
    }

    /**
     * The candidates the transaction behind the card's buttons would accept.
     * The requester's own card — a Supervisor's direct request, or a converter
     * asked to approve their own conversion — was a button that could only
     * ever answer «ليس ضمن نطاق إشرافك».
     *
     * @return Collection<int,IntakePartySupervisor>
     */
    public function eligibleFor(IntakeSubmission $submission): Collection
    {
        return $this->candidatesFor($submission)
            ->filter(fn (IntakePartySupervisor $supervisor): bool => $this->authority->allows($supervisor, $submission))
            ->values();
    }

    /**
     * A linked identity is only as live as the person behind it.
     *
     * `intake_party_supervisors.is_active` says whether somebody is on the
     * approval rota. It does NOT say whether they still work here — the
     * platform's canonical revocation (`UsersController::disable`) sets
     * `users.disabled_at` and deletes API tokens without touching this table.
     * Authorizing on the rota flag alone therefore left an offboarded
     * supervisor approving activation requests over Telegram, through a channel
     * the platform UI never shows.
     *
     * Scope, deliberately: this constrains rows that ARE linked. `user_id` is
     * nullable and is written only by `SupervisorIdentityService`, so rows
     * predating identity linking carry none, and requiring a platform user
     * would revoke all of them at once — a change to who may approve, which is
     * a different decision from the one this closes. An unlinked row has no
     * account to revoke and an administrator deactivates it directly.
     *
     * The per-row decision is `SupervisorApprovalAuthority::refusal()`; this
     * is the same rule as a query constraint, for the lookups that select rows
     * — plus one only Telegram has: both readers here pick a row by its chat
     * (a card's address, a press's sender), and a linked row answers only to
     * the chat its user holds now (2026-10-16; `TelegramLinkService` moves the
     * row with the user, so a disagreeing row is one left behind).
     *
     * @param  Builder<IntakePartySupervisor>  $query
     */
    public static function scopeToLiveIdentities(Builder $query): void
    {
        $query->where(function (Builder $q) use ($query): void {
            $q->whereNull($query->qualifyColumn('user_id'))
                // Live, and still this person's chat: a card for a row left on
                // a number its user no longer holds would reach the old phone.
                ->orWhereHas('user', fn (Builder $u) => $u->whereNull('disabled_at')
                    ->whereColumn('users.telegram_chat_id', $query->qualifyColumn('telegram_id')));
        });
    }
}
