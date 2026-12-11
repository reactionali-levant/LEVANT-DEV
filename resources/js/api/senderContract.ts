/**
 * Pure helpers for the sender workspace payload.
 *
 * Separated from the page and from `senders.ts` for one reason: these are the
 * parts with actual decisions in them, and keeping them free of React and axios
 * means `npm run test:contract` can execute them directly. No imports, no side
 * effects.
 *
 * None of this is an authorisation boundary. The server decides who may see
 * which classification and refuses a forged entity on every write; what these
 * decide is what a form offers, which is a different and much smaller thing.
 */

export type SenderStatusKey =
    | 'unlinked'
    | 'disabled'
    | 'awaiting_entity'
    | 'invited'
    | 'bot_only'
    | 'no_access'
    | 'awaiting_two_factor'
    | 'active';

export interface EntityOption {
    id: number;
    name: string;
    classification_id: number;
}

/**
 * The entities a form may offer for a chosen classification.
 *
 * With no classification chosen the answer is none, not all: an entity list
 * spanning the organisation invites picking one that the server will refuse,
 * and for a supervisor the payload would not contain the others anyway.
 */
export function entitiesForClassification(
    entities: readonly EntityOption[],
    classificationId: number | null,
): EntityOption[] {
    if (classificationId === null) {
        return [];
    }

    return entities.filter((entity) => entity.classification_id === classificationId);
}

/** Keep only selections that remain valid after the Classification changes. */
export function retainEntitiesForClassification(
    entities: readonly EntityOption[],
    classificationId: number | null,
    selectedEntityIds: readonly number[],
): number[] {
    const allowed = new Set(
        entitiesForClassification(entities, classificationId).map((entity) => entity.id),
    );

    return selectedEntityIds.filter((entityId) => allowed.has(entityId));
}

/**
 * The classification a supervisor's form is pinned to.
 *
 * `is_fixed` means the server resolved it from the actor's own assignment. It
 * should arrive with exactly one classification; anything else is a payload we
 * do not understand, and guessing which one was meant would put somebody in a
 * branch nobody assigned them to. So it yields null and the form stays empty.
 */
export function fixedClassificationId(hierarchy: {
    classifications: readonly { id: number }[];
    is_fixed: boolean;
}): number | null {
    if (!hierarchy.is_fixed || hierarchy.classifications.length !== 1) {
        return null;
    }

    return hierarchy.classifications[0].id;
}

/**
 * Whether an invite form is complete enough to submit.
 *
 * A classification with no entity is the case worth catching: it is the one
 * that looks finished on screen.
 */
export function canSubmitInvite(form: {
    email: string;
    classificationId: number | null;
    entityId: number | null;
}): boolean {
    return (
        form.email.trim() !== '' &&
        form.classificationId !== null &&
        form.entityId !== null
    );
}

/**
 * Whether a sender row can accept a Telegram link right now.
 *
 * A chat has to belong to somebody, so a record with no platform user cannot
 * take one — linking it would create an allow-list entry that answers to a
 * person the platform does not know.
 */
export function canLinkTelegram(
    sender: { telegram_linked: boolean; user: unknown | null },
    capabilities: { can_link_telegram: boolean },
): boolean {
    return capabilities.can_link_telegram && !sender.telegram_linked && sender.user !== null;
}

/**
 * The alias an allow-list row carries under its own name.
 *
 * `intake_senders.label` is not a copy of the account name. It is the row's own
 * name, set and edited through the admin allow-list endpoint, and it is the
 * ONLY name a row has while no platform user is linked to it. So it is never
 * silently rewritten.
 *
 * The problem it caused was invisibility, not existence. The table shows
 * `user.name` when there is a user and falls back to the label otherwise, while
 * the server searches BOTH — so a row could match a name the page never
 * displayed. During an identity collision that read as a ghost: searching a
 * person who no longer owned the account still returned it, and nothing on
 * screen explained why.
 *
 * Returning the label whenever it differs from the displayed name is what makes
 * the match explainable. It shows the row's other name instead of hiding it.
 */
export function senderAlias(
    label: string | null | undefined,
    displayedName: string | null | undefined,
): string | null {
    const alias = (label ?? '').trim();
    const shown = (displayedName ?? '').trim();

    if (alias === '' || shown === '' || alias === shown) {
        return null;
    }

    return alias;
}
