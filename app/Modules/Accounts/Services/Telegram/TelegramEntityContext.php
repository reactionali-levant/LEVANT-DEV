<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Telegram;

/**
 * Which kind of Telegram message is being written.
 *
 * `classifications.telegram_show_entity_names` opts a branch into having its
 * Entity named over Telegram. Two destinations are excluded from that opt-in
 * outright, and this enum exists so the exclusion is a value a caller passes
 * rather than a rule hidden inside one formatter's string.
 *
 * The distinction is the DESTINATION, not the content. A message that names an
 * Entity is safe on an operator's card and unsafe in the supplier's dispatch
 * even when the two carry the same account — so the question a formatter has to
 * answer is "where is this going", and it has to be unable to forget to ask.
 */
enum TelegramEntityContext
{
    /**
     * An ordinary Telegram surface: the lookup card, the operator card, the
     * supervisor's approval card, a requester's confirmation or status reply.
     *
     * The Classification's own setting decides, and the reader has already been
     * authorised for the account or request by the existing scope system. This
     * changes presentation and nothing else.
     */
    case Presentation;

    /**
     * The New Activation message sent to the external supplier.
     *
     * Never carries an Entity name, whatever the flag says. The recipient is a
     * third party outside the company: the opt-in is the owner deciding their
     * OWN staff may see a branch name in a chat, which says nothing about a
     * vendor.
     */
    case SupplierActivation;

    /**
     * The completed-operations group — the topic that receives a notice after a
     * reactivation, a stop, a temporary stop or a similar account operation.
     *
     * Never carries an Entity name either. It is a broad operational channel
     * rather than a message addressed to somebody already authorised for the
     * branch, so a name there reaches readers the scope system never checked.
     * `DataEntryMessage` is the surface this describes.
     */
    case CompletedOperations;

    /** Does this destination consult the Classification's setting at all? */
    public function honoursClassificationSetting(): bool
    {
        return $this === self::Presentation;
    }
}
