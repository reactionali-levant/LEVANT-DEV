/**
 * The account filters as query parameters, for the list and the export alike.
 *
 * A boolean goes out as `1` / `0`, the values the API's `boolean` rule reads.
 * axios and URLSearchParams both write `true` / `false`, which that rule
 * refuses — so every toggle on the page (with notes, archived, unresolved)
 * answered 422 instead of filtering (found 2026-11-14). Empty values are left
 * out: an empty filter is no filter. Pure (no import), so the contract test
 * can run it under Node.
 */
export function filterParams(filters: Readonly<Record<string, unknown>>): Record<string, string | number> {
    const params: Record<string, string | number> = {};
    Object.entries(filters).forEach(([key, value]) => {
        if (typeof value === 'boolean') params[key] = value ? 1 : 0;
        else if ((typeof value === 'string' && value !== '') || typeof value === 'number') params[key] = value;
    });
    return params;
}
