<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * The Entity name for one request, and the «الجهة» line that renders it.
 *
 * ## What this adds to the policy, and what it deliberately does not
 *
 * `EntityTelegramNamePolicy` owns the PERMISSION and stays the only thing that
 * reads `telegram_show_entity_names`. This owns one thing the policy cannot: a
 * submission has two possible sources for the name, and they have an order.
 *
 *   1. the live `entity_id` relation — the branch the request is actually filed
 *      against, and the answer whenever the link resolves;
 *   2. the stored `entity` text — a historical row whose link never resolved,
 *      or one filed before the hierarchy was written.
 *
 * The permission is the Classification's setting as it stands RIGHT NOW in both
 * cases. That ordering is the whole rule and it only ever runs one way: the
 * snapshot supplies a string, never an authorisation. Reading the stored
 * `entity_name_display` as though it were permission would have made the
 * setting retroactively unrevokable — turning the flag off has to stop naming
 * branches immediately, including on history somebody opens afterwards.
 *
 * ## Why it is a class and not a method on the catalog
 *
 * Because two catalogs need it. `IntakeMessageCatalog` renders the requester's
 * confirmations, the approval card, the operator card and the status inquiry;
 * `CompletionCardCopy` renders the completion notice. Putting the ordering in
 * one of them and calling across would make the other's behaviour depend on a
 * class it has no other reason to know about.
 *
 * It lives in `StarlinkIntake` rather than beside the policy because
 * `IntakeSubmission` does — and `Accounts` must not learn about intake rows to
 * answer a question about a Classification column.
 */
final readonly class SubmissionEntityName
{
    public function __construct(private EntityTelegramNamePolicy $policy) {}

    /**
     * The branch name, or null when it may not be shown or there is none.
     *
     * @param  TelegramEntityContext  $context  the destination being written for
     */
    public function of(
        ?IntakeSubmission $submission,
        TelegramEntityContext $context = TelegramEntityContext::Presentation,
    ): ?string {
        if ($submission === null) {
            return null;
        }

        /*
         * Loaded together so a list of requests costs two queries rather than
         * two per row. Callers that already eager-loaded pay nothing; the
         * operator queue and the request list are the two that must.
         */
        $submission->loadMissing(['hierarchyEntity.classification', 'hierarchyClassification']);

        return $this->policy->nameFor($submission->hierarchyEntity, $context)
            ?? $this->policy->nameFrom(
                $submission->hierarchyEntity?->classification ?? $submission->hierarchyClassification,
                $submission->entity,
                $context,
            );
    }

    /**
     * The rendered line, or an empty string.
     *
     * An empty string rather than null so a caller can concatenate it
     * unconditionally — `.$this->entity->line($s).` — instead of each surface
     * growing its own `if`. Sixteen surfaces carry this line now, and sixteen
     * conditionals is sixteen chances to write one that is subtly different.
     *
     * The leading newline belongs to the line for the same reason: a caller
     * that had to add one would print a blank row on every request whose branch
     * may not be named.
     */
    public function line(
        ?IntakeSubmission $submission,
        TelegramEntityContext $context = TelegramEntityContext::Presentation,
    ): string {
        $name = $this->of($submission, $context);

        return $name === null ? '' : "\nالجهة: {$name}";
    }
}
