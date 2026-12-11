<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the operator has entered into a completion card that is still open.
 *
 * Scaffolding for one exchange. It exists between the press of "تم الإيقاف" and
 * the press of إنهاء, and is deleted when the request finalises — what was
 * entered lives on the account and in the audit trail from then on.
 *
 * Nothing is fillable. Every write is a decision the completion services make
 * about a specific field, and a mass-assignable `financial_status` would let a
 * caller set what the operator is supposed to have typed.
 */
final class IntakeCompletionDraft extends Model
{
    protected $table = 'intake_completion_drafts';

    /** @var list<string> */
    protected $fillable = [];

    /** @return BelongsTo<IntakeSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    /**
     * Has the operator given this field?
     *
     * Asked rather than compared against null at each call site, because the
     * distinction it encodes is the whole contract of the optional fields: a
     * field the operator skipped must leave the account's current value alone,
     * and a field they cleared to an empty string is still a field they
     * answered.
     */
    public function hasFinancialStatus(): bool
    {
        return $this->financial_status !== null;
    }

    public function hasAccountNote(): bool
    {
        return $this->account_note !== null;
    }

    public function hasCustomerNote(): bool
    {
        return $this->customer_note !== null;
    }

    /** Nothing was entered, so finishing changes only the request. */
    public function isEmpty(): bool
    {
        return ! $this->hasFinancialStatus() && ! $this->hasAccountNote() && ! $this->hasCustomerNote();
    }

    /**
     * The outcome the operator chose, or null for a draft that predates staging.
     *
     * Null is a real state and not a missing value: every draft open when the
     * staged-outcome deployment landed carries it, and the finaliser refuses
     * rather than guessing. See the migration.
     */
    public function stagedStatus(): ?string
    {
        $status = $this->target_status;

        return in_array($status, [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE], true)
            ? $status
            : null;
    }

    /**
     * Does finishing this draft apply an account effect?
     *
     * Two conditions, and both matter. `not_done` means the operation did NOT
     * happen, so there is nothing to write to the account however the request
     * type is classified; and a request type with no lifecycle effect has
     * nothing to write whatever the outcome. Asked here so the card, the
     * keyboard and the finaliser cannot answer it differently.
     */
    public function appliesAccountEffect(): bool
    {
        return $this->stagedStatus() === IntakeSubmission::STATUS_DONE
            && RequestLifecycleEffect::touchesAccount((string) $this->submission?->command);
    }
}
