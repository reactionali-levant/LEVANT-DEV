/**
 * `2026-09-13` -> `13 سبتمبر 2026`.
 *
 * The invoice selector used to offer "المستحقة القادمة" and "السابقة (متأخرة)"
 * with no dates, and the owner could not tell what the control was for — which
 * is fair, because those two labels describe a relationship to today rather
 * than an invoice. A supplier settling a bill knows the DATE; that is what is
 * printed on the thing in front of them.
 *
 * ## No Intl, deliberately
 *
 * `Intl.DateTimeFormat('ar')` renders Arabic-Indic digits (١٣) and its month
 * names vary by the browser's locale data, so the same invoice would read
 * differently on two machines. A financial control has to say one thing. The
 * month names are therefore a table and the digits stay Western, matching the
 * ACC, the amounts and the totals everywhere else in this panel.
 *
 * ## No Date parsing either
 *
 * `new Date('2026-09-13')` is UTC midnight, which is the previous day in any
 * negative offset — so a supplier in the Americas would see the 12th. The
 * string is split instead, because it is already the exact shape the server
 * sends and there is nothing to parse.
 */
(() => {
  'use strict';

  const MONTHS = [
    'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو',
    'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر',
  ];

  /** `YYYY-MM-DD` -> `13 سبتمبر 2026`, or '' for anything else. */
  const arabicDate = (iso) => {
    if (typeof iso !== 'string') return '';
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    if (!m) return '';

    const month = MONTHS[Number(m[2]) - 1];
    if (!month) return '';

    // `Number` on the day only strips a leading zero — no arithmetic, and the
    // value never touches money.
    return `${Number(m[3])} ${month} ${Number(m[1])}`;
  };

  /** `2026-09` -> `سبتمبر 2026`. */
  const arabicMonth = (ym) => {
    if (typeof ym !== 'string') return '';
    const m = /^(\d{4})-(\d{2})$/.exec(ym);
    if (!m) return '';
    const month = MONTHS[Number(m[2]) - 1];
    return month ? `${month} ${Number(m[1])}` : '';
  };

  const api = { arabicDate, arabicMonth, MONTHS };

  if (typeof globalThis !== 'undefined') {
    globalThis.LSB_DATE_FORMAT = api;
  }
})();
