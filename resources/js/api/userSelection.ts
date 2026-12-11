/**
 * Choosing a person out of the platform's user list, without hiding anybody.
 *
 * Import-free like the other contract modules, so `npm run test:contract` can
 * execute it under plain Node.
 *
 * ## Why a truncation value exists at all
 *
 * "Add Operator" used to call the admin user list for page 1 and render
 * `page.items` as the whole answer. The response carried `total` and
 * `last_page` in the same payload and both were discarded, so an estate with
 * more than one page of users silently dropped everyone past the first fifty.
 * Nothing on screen distinguished "these are all the users" from "these are the
 * first fifty of two hundred", which is exactly how a selector comes to be
 * described as not showing all users.
 *
 * `userSelectionNotice` turns that into a value the screen can render and a
 * test can assert on. It does not fix the fetching — the caller still has to
 * ask for the next page — it makes the gap impossible to ship unnoticed.
 */

export type SelectableUser = {
    id: number;
    name: string;
    email: string;
    telegram_chat_id?: string | null;
};

/** How much of the match set is on screen, when that is less than all of it. */
export type SelectionNotice = { loaded: number; total: number };

/**
 * The users still eligible for a role, given the ones who already hold it.
 *
 * Exclusion is deliberate rather than cosmetic: the create endpoints answer
 * 422 (`intake_operator_exists`, `supervisor_user_already_linked`) for somebody
 * who already has a record, so offering them is offering an error. Order is the
 * server's and is preserved — re-sorting here would put the two lists in
 * different orders for no reason.
 */
export function assignableUsers<T extends SelectableUser>(
    users: readonly T[],
    takenUserIds: readonly number[],
): T[] {
    if (takenUserIds.length === 0) {
        return [...users];
    }
    const taken = new Set(takenUserIds);

    return users.filter((user) => !taken.has(user.id));
}

/**
 * Whether the loaded users are a partial view of the matches.
 *
 * Returns null when the list is complete, so a caller renders nothing rather
 * than a reassuring "showing all". `loaded > total` returns null too: excluding
 * already-assigned users client-side can make the counts disagree, and
 * "showing 50 of 12" is worse than silence.
 */
export function userSelectionNotice(loaded: number, total: number): SelectionNotice | null {
    if (!Number.isFinite(loaded) || !Number.isFinite(total)) {
        return null;
    }
    if (total <= 0 || loaded >= total) {
        return null;
    }

    return { loaded, total };
}
