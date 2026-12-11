/*
 * Dates a person reads, computed without a `Date`.
 *
 * The Provider Billing page listed its days as `2026-09-18` — the shape the API
 * speaks, and not one anybody scans: thirty chips differing in two characters
 * out of ten are read one at a time. The owner's report was that the day strip
 * and the invoice selector were the two controls they could not interpret.
 *
 * Two properties are asserted here, and both are about what the formatter must
 * NOT do:
 *
 *  - it must not construct a `Date`, because `new Date('2026-09-18')` is UTC
 *    midnight and therefore the 17th anywhere west of Greenwich. A finance user
 *    abroad would be shown a day that does not exist in the ledger.
 *  - it must not render Arabic-Indic digits, because the amounts, the ACCs and
 *    the totals beside it are Western and a record that spells the same number
 *    two ways is a record somebody has to reconcile by eye.
 *
 * The timezone property is proved by POISONING the global `Date` rather than by
 * setting `TZ`: `TZ` does not reliably reach Node on Windows, and a test that
 * silently formats in the local zone would pass on every machine while proving
 * nothing.
 */

import { strict as assert } from 'node:assert';
import { arabicDate, arabicMonth, dayAndMonth } from '../../resources/js/lib/arabicDate.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (e) {
        failures.push(`${name}: ${e instanceof Error ? e.message : String(e)}`);
    }
}

check('a date reads as a date', () => {
    assert.equal(arabicDate('2026-09-13'), '13 سبتمبر 2026');
    assert.equal(arabicDate('2026-01-01'), '1 يناير 2026');
    assert.equal(arabicDate('2026-12-31'), '31 ديسمبر 2026');
});

check('no Date is ever constructed', () => {
    const RealDate = globalThis.Date;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (globalThis as any).Date = function PoisonedDate(): never {
        throw new Error('the formatter must not construct a Date');
    };

    try {
        assert.equal(arabicDate('2026-09-01'), '1 سبتمبر 2026');
        assert.equal(arabicMonth('2026-03'), 'مارس 2026');
        assert.equal(dayAndMonth('2026-09-18'), '18 سبتمبر');
    } finally {
        globalThis.Date = RealDate;
    }
});

check('digits stay Western', () => {
    for (const out of [arabicDate('2026-09-13'), arabicMonth('2026-09'), dayAndMonth('2026-09-13')]) {
        assert.equal(/[٠-٩]/.test(out), false, `Arabic-Indic digits in: ${out}`);
    }
});

check('a month reads as a month', () => {
    assert.equal(arabicMonth('2026-09'), 'سبتمبر 2026');
    assert.equal(arabicMonth('2026-01'), 'يناير 2026');
});

/*
 * This asserted that a day chip carried the day NUMBER ALONE, and that stopped
 * being the property worth keeping.
 *
 * The provider-billing day strip lists invoice due dates, and those are not all
 * in the month the page is showing — a September payment can settle an April or
 * an October invoice. A bare `7` under a heading naming the month therefore read
 * as 7 September when it was 7 October. The chip now carries its month, which
 * `dayAndMonth` above proves; the day-only helper had no remaining caller and
 * went with the rule it served.
 */
check('a day chip carries no leading zero', () => {
    assert.equal(dayAndMonth('2026-09-01'), '1 سبتمبر');
    assert.equal(dayAndMonth('2026-09-18'), '18 سبتمبر');
});

check('anything that is not a date is passed through, never invented', () => {
    /*
     * Returning '' would blank a cell whose value the ledger does hold, which
     * reads as missing data rather than as an unrecognised format. The page
     * shows what the server said.
     */
    for (const odd of ['', 'قيد المراجعة', '2026-13-01', '2026-00-10', '13/09/2026']) {
        assert.equal(arabicDate(odd), odd, `rewrote: ${odd}`);
    }
    assert.equal(arabicDate(null), '');
    assert.equal(arabicDate(undefined), '');
});

check('an out-of-range month is not indexed off the end of the table', () => {
    // `MONTHS[12]` is `undefined`, and `${undefined}` is the string "undefined"
    // printed to a finance user. It returns the input instead.
    assert.equal(arabicDate('2026-13-01'), '2026-13-01');
    assert.equal(arabicMonth('2026-00'), '2026-00');
});



/*
 * The day chip carries its month.
 *
 * The production symptom this closes: a provider-billing day card reading `7`
 * inside the September workspace that was really 7 October. The date was never
 * wrong in the data — the card just showed a number, under a heading that
 * asserted the month.
 */
check('dayAndMonth keeps the month with the day', () => {
    assert.equal(dayAndMonth('2026-10-07'), '7 أكتوبر');
    assert.equal(dayAndMonth('2026-09-02'), '2 سبتمبر');
    assert.equal(dayAndMonth('2026-04-09'), '9 أبريل');
});

check('dayAndMonth never renders one month as another', () => {
    // The same day number in three different months must produce three
    // different labels. A helper that dropped the month would pass every
    // single-date test and fail exactly here.
    const labels = ['2026-04-07', '2026-09-07', '2026-10-07'].map(dayAndMonth);
    assert.equal(new Set(labels).size, 3);
});

check('dayAndMonth leaves a non-date alone', () => {
    assert.equal(dayAndMonth('not-a-date'), 'not-a-date');
    assert.equal(dayAndMonth(null), '');
    assert.equal(dayAndMonth(undefined), '');
    assert.equal(dayAndMonth('2026-13-07'), '2026-13-07');
});

if (failures.length > 0) {
    console.error(`arabic date contract: ${failures.length} failure(s)`);
    for (const f of failures) console.error(`  - ${f}`);
    process.exit(1);
}

console.log('arabic date contract: ok');
