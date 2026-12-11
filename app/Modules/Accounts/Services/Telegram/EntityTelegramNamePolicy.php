<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Telegram;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * May this Entity's name be written into a Telegram message, and which name?
 *
 * ## One decision, two modules
 *
 * `classifications.telegram_show_entity_names` started as a narrow rule about
 * two screens — the Entity-selection keyboard and the New Activation review.
 * The owner widened it: when a Classification opts in, its Entity is named
 * wherever Telegram presents it to somebody already authorised for the account
 * or the request.
 *
 * That makes it a rule `StarlinkIntake` and `TelegramAccountLookup` both need,
 * and the failure mode of letting each ask for itself is specific: ten
 * formatters each holding `if ($classification->telegram_show_entity_names)`
 * drift, and the one that drifts is the one nobody opened. So the decision is
 * here, the two forbidden destinations are values rather than conventions, and
 * a caller has to name the destination it is writing for.
 *
 * It lives in `Accounts` because the flag is a column on `Classification` and
 * this is a policy about that column. Neither Telegram module depends on the
 * other, and both already depend on the account hierarchy.
 *
 * ## It changes presentation only
 *
 * This never widens access. A reader reaches an account or a request through
 * `AccountScopeResolver`, the request's own authorisation or the operator's
 * assignment, and every one of those runs before a formatter is called. The
 * question here is only whether the branch the reader is ALREADY entitled to
 * see is named or referred to by its public code.
 *
 * ## The scope is the Entity, and only the Entity
 *
 * A Distribution Place name still never reaches Telegram — that rule has no
 * exception and no flag — and a Classification name has exactly one, which
 * is not this class's: an Operator's own Classifications on the New
 * Activation Classification question (owner, 2026-10-21;
 * `ClassificationChooserNamePolicy`). This class deliberately exposes no
 * method that would answer for either, so widening it would be a visible
 * edit rather than a parameter somebody passes.
 *
 * ## Never in callback_data
 *
 * Buttons carry public codes and ids. A name in a callback is a caption used as
 * an identifier: a rename between render and tap would route somewhere else, or
 * nowhere. Callers use this for CAPTIONS and text, never for the payload.
 */
final readonly class EntityTelegramNamePolicy
{
    /**
     * The Entity's name for this destination, or null when it may not be shown.
     *
     * Null is the answer for all of: no entity, a destination that never names
     * one, a Classification that has not opted in, an Entity whose
     * Classification cannot be resolved, and a blank name. Callers render the
     * line only when they get a string back, so "not allowed" and "nothing to
     * say" collapse into the same branch at every call site — which is what
     * keeps a half-written condition from printing an empty label.
     */
    public function nameFor(?Entity $entity, TelegramEntityContext $context): ?string
    {
        if ($entity === null || ! $this->allows($this->classificationOf($entity), $context)) {
            return null;
        }

        $name = trim((string) $entity->name);

        return $name === '' ? null : $name;
    }

    /**
     * The branch a live account sits in, for this destination.
     *
     * The authoritative CURRENT relationship, never a snapshot — an account row
     * is the estate's own record of where a device is, and a lookup answering
     * with anything else would be answering about the past.
     *
     * Here rather than in each formatter so the two lookup cards, the selection
     * list and the device-inquiry card cannot resolve it three different ways.
     */
    public function forAccount(?StarlinkAccount $account, TelegramEntityContext $context): ?string
    {
        return $this->nameFor($account?->entityRecord, $context);
    }

    /**
     * The same decision for a name already in hand.
     *
     * For a stored snapshot — an intake submission's historical `entity` text —
     * where there is no live relation to read. The POLICY is still the
     * Classification's current setting: turning the flag off must stop showing
     * names immediately, including on history somebody opens afterwards, so the
     * snapshot supplies the string and never the permission.
     */
    public function nameFrom(?Classification $classification, ?string $snapshot, TelegramEntityContext $context): ?string
    {
        if (! $this->allows($classification, $context)) {
            return null;
        }

        $name = trim((string) $snapshot);

        return $name === '' ? null : $name;
    }

    /**
     * Does this Classification allow its Entity to be named, here?
     *
     * The destination is checked FIRST and independently. `SupplierActivation`
     * and `CompletedOperations` return false without ever reading the column,
     * so no value of the flag — and no future third state of it — can reach
     * them.
     */
    public function allows(?Classification $classification, TelegramEntityContext $context): bool
    {
        if (! $context->honoursClassificationSetting()) {
            return false;
        }

        return $classification !== null && $classification->telegram_show_entity_names === true;
    }

    /**
     * The Classification that owns the Entity, without forcing a query per row.
     *
     * `loadMissing` rather than `->classification`: the lookup list and the
     * operator queue render many rows at once, and a lazy read per row is the
     * N+1 this feature would otherwise introduce into exactly the two places
     * that are lists. Callers that already eager-loaded pay nothing here.
     */
    private function classificationOf(Entity $entity): ?Classification
    {
        $entity->loadMissing('classification');

        return $entity->classification;
    }
}
