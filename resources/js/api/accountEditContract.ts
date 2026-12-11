/**
 * What an account edit actually sends.
 *
 * The Accounts table's edit drawer used to post its whole hydrated record on
 * every save. That made three promises the endpoint could not keep:
 *
 *  1. An account whose hierarchy history left incomplete could not be edited at
 *     all. The drawer echoed back the two nulls and the one id it had loaded,
 *     the server read that partial trio as a request to MOVE the account, and
 *     refused it — so changing a serial meant repairing master data first.
 *  2. A field another workflow had changed since the drawer opened was
 *     overwritten with the stale value this form loaded. `billing_account` is
 *     the sharp case: the allocator owns it, and an operator editing a note
 *     minutes later would put the old mailbox back.
 *  3. Every save re-asserted permissions the operator had no reason to
 *     exercise — the location permission for a hierarchy nobody touched, the
 *     service-status permission for a status nobody changed.
 *
 * A PATCH that carries only what the operator touched has none of them. Kept in
 * its own module, free of React and of the HTTP client, because this is the
 * rule the endpoint's contract depends on and it deserves real assertions.
 */

export type HierarchyTriple = {
    classification_id: number | null;
    entity_id: number | null;
    distribution_place_id: number | null;
};

export const HIERARCHY_KEYS: ReadonlyArray<keyof HierarchyTriple> = [
    'classification_id',
    'entity_id',
    'distribution_place_id',
];

/**
 * Two values that mean the same thing to the server.
 *
 * `null` and `''` are both "this box is empty": an account hydrates a missing
 * name as null, the input renders it as an empty string, and a reader who
 * clicks into the box and back out must not thereby author a change. A real
 * clear — text replaced by nothing — still differs from the value it replaced,
 * and is still sent.
 */
export function sameValue(a: unknown, b: unknown): boolean {
    const blank = (value: unknown) => value === null || value === undefined || value === '';

    return blank(a) && blank(b) ? true : a === b;
}

/**
 * The fields to PATCH: those the operator changed, and nothing else.
 *
 * The three hierarchy levels move as one unit or not at all. The server reads a
 * partial trio as a request it cannot interpret — rightly, since naming one
 * level and staying silent about the others does not say what the row should
 * become — so they are either all present or all absent. All three as `null` is
 * how the form says "detach this account", which is a real submission and is
 * sent; a hierarchy identical to the one that loaded is not a move and is not.
 *
 * @param loaded            the form values the drawer hydrated from the account
 * @param current           the form values the operator is submitting
 * @param loadedHierarchy   the trio the drawer hydrated
 * @param currentHierarchy  the trio the pickers now hold
 * @param canUpdateLocation whether the viewer may move an account at all; the
 *                          server is authoritative, but a control the operator
 *                          cannot use must not silently post either
 */
export function accountEditPayload(
    loaded: Readonly<Record<string, unknown>>,
    current: Readonly<Record<string, unknown>>,
    loadedHierarchy: HierarchyTriple,
    currentHierarchy: HierarchyTriple,
    canUpdateLocation: boolean,
): Record<string, unknown> {
    const changed: Record<string, unknown> = {};

    Object.keys(current).forEach((key) => {
        if (!sameValue(current[key], loaded[key])) {
            changed[key] = current[key];
        }
    });

    const moved = HIERARCHY_KEYS.some((key) => currentHierarchy[key] !== loadedHierarchy[key]);
    if (canUpdateLocation && moved) {
        HIERARCHY_KEYS.forEach((key) => {
            changed[key] = currentHierarchy[key];
        });
    }

    return changed;
}
