<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/**
 * The two messages a dispatched activation produces, for two different rooms.
 *
 * `activation()` goes to the SUPPLIER's group — an external party — and
 * `billing()` goes to the internal billing group. They are not variations of
 * one message and the difference is who is in the room.
 */
final readonly class ActivationMessageFactory
{
    public function __construct(
        private ActivationAccountFormatter $formatter,
        private IntakeMessageCatalog $messages,
    ) {}

    /**
     * The message the external supplier receives.
     *
     * ## No Entity name, whatever the Classification set
     *
     * This is one of the two destinations the owner excluded from
     * `classifications.telegram_show_entity_names` —
     * `TelegramEntityContext::SupplierActivation`. The opt-in is the owner
     * deciding their OWN staff may see a branch name in a chat; it says nothing
     * about a vendor, and a supplier has no use for which school a dish is
     * going to.
     *
     * The guarantee is structural: this is built from the mailbox, the
     * identifier, the customer account line and the package, and none of those
     * resolves a branch. There is deliberately no call to
     * `EntityTelegramNamePolicy` — adding one would be the defect rather than
     * the safeguard. `EntityNameTelegramExceptionsTest` asserts it with the flag
     * ON.
     *
     * `billing()` below is a different room and already carries the hierarchy;
     * that is pre-existing and unrelated to the Entity opt-in.
     *
     * Nor «رقم الكتاب»: a reference on the customer's paperwork is for the
     * company's own staff, and the supplier's job is the account.
     */
    public function activation(IntakeActivationJob $job): string
    {
        return $this->formatter->email($job)."\n\n"
            .$job->identifier_value."\n\n"
            .$this->formatter->customerAccountLine($job)."\n\n"
            .'الباقة: '.($job->package === ActivationPackage::Commercial
                ? ($job->commercial_plan_name_snapshot ?: $this->formatter->packageLabel($job->package))
                : $this->formatter->packageLabel($job->package));
    }

    /**
     * The internal billing group's copy. It carries «رقم الكتاب» where the
     * request was asked it — informational, never something billing must
     * have — read from the request (`BookNumber::of()`), which is the only
     * place it is kept.
     */
    public function billing(IntakeActivationJob $job): string
    {
        $book = $job->submission === null ? null : $this->messages->bookNumberLine(BookNumber::of($job->submission));

        // No «الجهة الفرعية» line for a request filed without one: an empty
        // label would read as a field somebody forgot to fill.
        $place = trim((string) $job->distribution_place);

        return "التصنيف: {$job->classification_name_snapshot}\n"
            ."الجهة: {$job->entity}\n"
            .($place === '' ? '' : "الجهة الفرعية: {$place}\n")
            .$this->formatter->number($job)->value
            .($book === null ? '' : "\n".$book);
    }
}
