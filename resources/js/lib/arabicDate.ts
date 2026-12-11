/**
 * `2026-09-13` -> `13 سبتمبر 2026`, for the surfaces a person reads.
 *
 * The Provider Billing page listed its days as bare ISO strings, which is the
 * shape the API speaks and not a shape anybody scans — picking "the 18th" out
 * of a row of `2026-09-18` chips means reading the same eight characters over
 * and over to find the two that differ.
 *
 * ## Not `Intl`, and not `Date`
 *
 * `Intl.DateTimeFormat('ar')` renders Arabic-Indic digits and takes its month
 * names from the browser's locale data, so the same day would read differently
 * on two machines — unacceptable for a financial record. And `new Date('…')` on
 * a bare date is UTC midnight, which is the previous day west of Greenwich, so
 * a finance user abroad would be shown the wrong day.
 *
 * The string is therefore split, and the month names are a table. Digits stay
 * Western, matching the amounts, the ACCs and the totals beside them.
 *
 * The supplier extension carries its own copy of this table, deliberately: it
 * ships as a sideloaded folder and cannot import from the SPA bundle. Both are
 * pinned by tests.
 */

const MONTHS = [
    'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو',
    'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر',
];

/** `YYYY-MM-DD` -> `13 سبتمبر 2026`. Returns the input unchanged if it is not one. */
export function arabicDate(iso: string | null | undefined): string {
    if (typeof iso !== 'string') return '';
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if (!m) return iso;

    const month = MONTHS[Number(m[2]) - 1];
    if (!month) return iso;

    return `${Number(m[3])} ${month} ${Number(m[1])}`;
}

/** `2026-09` -> `سبتمبر 2026`. Returns the input unchanged if it is not one. */
export function arabicMonth(ym: string | null | undefined): string {
    if (typeof ym !== 'string') return '';
    const m = /^(\d{4})-(\d{2})$/.exec(ym);
    if (!m) return ym;

    const month = MONTHS[Number(m[2]) - 1];
    return month ? `${month} ${Number(m[1])}` : ym;
}

/**
 * `2026-10-07` -> `7 أكتوبر`. The day chip that cannot lie about its month.
 *
 * It replaced a day-number-only helper, which was unambiguous only while every
 * chip on screen shared a month. The provider-billing day cards do not: a payment
 * recorded in September can settle an April, a September or an October invoice,
 * so a row of bare numbers under a month heading silently relabelled every one
 * of them. The month travels with the day here, and the year is left to the
 * tooltip because a chip has to stay scannable.
 */
export function dayAndMonth(iso: string | null | undefined): string {
    if (typeof iso !== 'string') return '';
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if (!m) return iso;

    const month = MONTHS[Number(m[2]) - 1];
    return month ? `${Number(m[3])} ${month}` : iso;
}
