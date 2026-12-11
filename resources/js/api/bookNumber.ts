/**
 * «رقم الكتاب» as the server projected it (`BookNumber::projection()`), or
 * null where the request was not asked it.
 *
 * The server decides what each state reads as; a page prints `display` and
 * nothing else, so «لا يوجد كتاب» is worded in one place.
 */
export interface BookNumberProjection {
    status: 'none' | 'provided';
    value: string | null;
    display: string;
}

/** The words to show, or null — then the page draws no line at all. */
export function bookNumberDisplay(raw: unknown): string | null {
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return null;
    const display = (raw as Record<string, unknown>).display;

    return typeof display === 'string' && display !== '' ? display : null;
}
