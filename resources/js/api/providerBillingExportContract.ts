/*
 * Picking which payment days an export covers.
 *
 * The supplier sends LEVANT one invoice per day listing what they actually paid
 * that day, so the unit a person reconciles against is a DAY. Management picks
 * the two or three they are checking and exports those, instead of exporting
 * September and deleting thirty days of rows by hand.
 *
 * Pure functions, in their own module, because the page they serve imports
 * axios and cannot be loaded by the Node contract runner. The selection rules
 * are the part worth asserting — the rest of the page is markup.
 *
 * ## It is an EXPORT scope and nothing else
 *
 * Nothing here touches the table, the four KPIs or the day strip. Those keep
 * describing the whole month: a total that moved every time somebody ticked a
 * card would stop being the month's total, and nothing on screen would say so.
 * The server enforces the same separation — only the export route reads the
 * parameter at all.
 */

/** The parameter name, in one place, so the page and the URL cannot disagree. */
export const EXPORT_DAYS_PARAM = 'paid_on_dates[]';

/** A complete ISO day. Day numbers are ambiguous and never travel. */
const ISO_DAY = /^\d{4}-\d{2}-\d{2}$/;

/**
 * Add a day, or take it back out.
 *
 * Always sorted and deduplicated, so one selection produces one URL and one
 * filename however the operator ordered their clicks — two people checking the
 * same two days get the same file rather than two files they then have to
 * compare.
 */
export function toggleExportDay(selected: readonly string[], date: string): string[] {
    if (!ISO_DAY.test(date)) return [...selected];

    const next = selected.includes(date)
        ? selected.filter((d) => d !== date)
        : [...selected, date];

    return [...new Set(next)].sort();
}

/**
 * Drop selections the current result set no longer offers.
 *
 * A selected day can stop existing under the operator's feet — the month
 * changes, a filter narrows, or the last entry on that day is deleted. Keeping
 * it would leave a count on the button that no card on screen accounts for, and
 * an export scoped to a day that is not there.
 */
export function pruneExportDays(
    selected: readonly string[],
    available: readonly string[],
): string[] {
    const offered = new Set(available);

    return selected.filter((date) => offered.has(date));
}

/**
 * The export query string, with the selected days appended.
 *
 * `URLSearchParams` percent-encodes the brackets to `%5B%5D`; PHP decodes the
 * key before it parses the brackets, so the array still arrives as an array.
 *
 * An empty selection appends nothing at all. Absent and empty are the same
 * request — the whole month — and that is the behaviour every caller had before
 * any of this existed.
 */
export function providerBillingExportQuery(
    base: Record<string, string | number>,
    days: readonly string[],
): string {
    const query = new URLSearchParams(
        Object.entries(base).map(([key, value]) => [key, String(value)]),
    );
    // A page number means nothing to a file that holds every matching row.
    query.delete('page');

    for (const day of [...new Set(days)].sort()) {
        if (ISO_DAY.test(day)) query.append(EXPORT_DAYS_PARAM, day);
    }

    return query.toString();
}
