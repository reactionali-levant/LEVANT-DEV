/**
 * The edit form's plan-change warning says what the change actually does.
 *
 * Every sentence is drawn from the server's preview. The ones that matter are
 * the ones an operator would otherwise get wrong: this month's not-yet-issued
 * payments — including those made before the change — move to the new plan;
 * issued payments do not, and the exceptions a later revision has are named;
 * and when Starlink last read another plan, a live sync puts the account back
 * on it. It promises nothing about a closed month's plan: history is evidence
 * only from when it was recorded.
 */
import { fillPlanChangeText, planChangeWarnings as warningsIn, planPriceLabel as priceIn, type CommercialPlanChangePreview } from '../../resources/js/api/planChangeWarnings.js';
import { ar } from '../../resources/js/i18n/ar.js';

const planChangeWarnings = (preview: CommercialPlanChangePreview): string[] => warningsIn(ar, preview);
const planPriceLabel = (amount: string | null, currency: string | null): string => priceIn(ar, amount, currency);

const failures: string[] = [];
let passed = 0;

function test(name: string, fn: () => void): void {
    try {
        fn();
        passed += 1;
    } catch (error) {
        failures.push(`  ✗ ${name}\n    ${(error as Error).message}`);
    }
}

function has(lines: string[], fragment: string, label: string): void {
    if (!lines.some((line) => line.includes(fragment))) throw new Error(`${label}: no line contains «${fragment}»\n    ${lines.join('\n    ')}`);
}

function lacks(lines: string[], fragment: string, label: string): void {
    if (lines.some((line) => line.includes(fragment))) throw new Error(`${label}: a line contains «${fragment}»`);
}

function preview(over: Partial<CommercialPlanChangePreview> = {}): CommercialPlanChangePreview {
    return {
        account: { id: 1, account_number: '101', acc_number: 'ACC-1', account_name: null },
        current: { plan_id: 1, plan_name: 'باقة 100 غيغا', price_id: 1, sell_price: '65.00', currency: 'USD' },
        target: { plan_id: 2, plan_name: 'باقة غير محدودة', price_id: 2, sell_price: '130.00', currency: 'USD', supplier_baseline_set: true },
        expected: { commercial_plan_id: 1, commercial_plan_price_id: 1, commercial_price_quote_id: null },
        effective_from: '2026-11-14T10:05:00+03:00',
        billing: { business_month: '2026-11', ledger_visible: true, month_revision: null, issued_payments: 0, unissued_payments: 0, unissued_paid_on: [] },
        sync: { mode: 'off', outcome: 'no_reading', observed_at: null, read_plan_name: null },
        ...over,
    };
}

test('the change month: unissued payments move, and the dates are named', () => {
    const lines = planChangeWarnings(preview({ billing: { business_month: '2026-11', ledger_visible: true, month_revision: 1, issued_payments: 1, unissued_payments: 2, unissued_paid_on: ['2026-11-02', '2026-11-09'] } }));
    has(lines, '2026-11-02، 2026-11-09', 'unissued dates');
    has(lines, 'ومنها الدفعات التي سبقت هذا التغيير', 'earlier payments in the month');
    has(lines, 'الإصدار 1', 'issued revision');
    has(lines, ar.plan_change_issued_rule, 'issued revisions and payments');
    has(lines, ar.plan_change_current_month_only, 'the product issues the current month only');
    has(lines, ar.plan_change_effective, 'effective now, never backdated');
});

test('issued payments: the frozen prices and the two revision exceptions are stated, with or without the ledger', () => {
    for (const billing of [preview().billing, { business_month: '2026-11', ledger_visible: false } as const]) {
        const lines = planChangeWarnings(preview({ billing }));
        has(lines, 'على سعر الباقة وسعر المورّد المحفوظين عند صدورها', 'frozen prices');
        has(lines, 'إذا صُحّح مبلغ المورّد نفسه', 'a supplier correction moves the amount');
        has(lines, 'إذا حُذفت الدفعة', 'a deleted payment leaves the next revision');
        has(lines, 'الشهر الحالي فقط', 'current month only');
    }
});

test('no line claims to know the plan of a month that has closed', () => {
    const all = [
        preview(),
        preview({ billing: { business_month: '2026-11', ledger_visible: false } }),
        preview({ billing: { business_month: '2026-11', ledger_visible: true, month_revision: 2, issued_payments: 3, unissued_payments: 1, unissued_paid_on: ['2026-11-04'] } }),
    ];
    for (const one of all) {
        const lines = planChangeWarnings(one);
        lacks(lines, 'الأشهر المنتهية', 'closed months');
        lacks(lines, 'كان عليهما', 'the plan a month was on');
        lacks(lines, 'كل شهر يبقى', 'every month keeps');
        // Control: the same warning still carries the issued-invoice rule.
        has(lines, ar.plan_change_issued_rule, 'issued rule present');
    }
});

test('no payment yet: says so instead of a zero count', () => {
    const lines = planChangeWarnings(preview());
    has(lines, 'لا توجد دفعات لهذا الحساب في شهر 2026-11', 'none yet');
    lacks(lines, 'صدرت في فاتورة', 'no issued line when nothing was issued');
});

test('without the ledger, the rule is stated and no count or date is', () => {
    const lines = planChangeWarnings(preview({ billing: { business_month: '2026-11', ledger_visible: false } }));
    has(lines, 'ومنها ما سبق هذا التغيير', 'the rule still reaches the operator');
    if (lines.some((line) => /\d{4}-\d{2}-\d{2}/.test(line))) throw new Error('no payment days: a line carries a date');
    lacks(lines, 'صدرت في فاتورة شهر', 'no issued count');
});

test('a live sync that last read another plan will bind the account back', () => {
    const lines = planChangeWarnings(preview({ sync: { mode: 'live', outcome: 'differs_from_target', observed_at: '2026-11-13T18:40:00+03:00', read_plan_name: 'باقة 100 غيغا' } }));
    has(lines, 'المزامنة الحية التالية لهذا الخط ستعيد الحساب إلى «باقة 100 غيغا»', 'revert warning');
    has(lines, '2026-11-13 18:40', 'reading time');
});

test('with binding off, the same reading is a warning about turning it on', () => {
    const lines = planChangeWarnings(preview({ sync: { mode: 'shadow', outcome: 'differs_from_target', observed_at: '2026-11-13T18:40:00+03:00', read_plan_name: 'باقة 100 غيغا' } }));
    has(lines, 'غير مفعّل الآن', 'idle mode');
    lacks(lines, 'المزامنة الحية التالية لهذا الخط', 'no live claim');
});

test('a target Starlink already reads is said to match', () => {
    has(planChangeWarnings(preview({ sync: { mode: 'live', outcome: 'matches_target', observed_at: '2026-11-13T18:40:00+03:00', read_plan_name: 'باقة غير محدودة' } })),
        'تطابق آخر قراءة', 'match');
});

test('a target without a supplier baseline warns that the export will refuse the account', () => {
    const target = { ...preview().target, supplier_baseline_set: false };
    has(planChangeWarnings(preview({ target })), ar.plan_change_baseline_missing, 'missing baseline');
    lacks(planChangeWarnings(preview()), ar.plan_change_baseline_missing, 'control');
});

test('every warning ends by saying nothing is sent to Starlink', () => {
    const lines = planChangeWarnings(preview());
    if (lines[lines.length - 1] !== ar.plan_change_no_provider_write) throw new Error('last line');
});

test('the from/to line keeps each price beside its own plan', () => {
    const line = fillPlanChangeText(ar.plan_change_from_to, { from: 'باقة 100 غيغا', from_price: '65.00 USD شهرياً', to: 'باقة غير محدودة', to_price: '130.00 USD شهرياً' });
    if (line !== 'من «باقة 100 غيغا» (65.00 USD شهرياً) إلى «باقة غير محدودة» (130.00 USD شهرياً)') throw new Error(line);
});

test('prices read as an amount and currency, and a missing one says so', () => {
    if (planPriceLabel('130.00', 'USD') !== '130.00 USD شهرياً') throw new Error(planPriceLabel('130.00', 'USD'));
    if (planPriceLabel(null, null) !== ar.plan_change_no_price) throw new Error('missing price');
});

if (failures.length > 0) {
    console.error(`planChangeWarnings: ${failures.length} failed, ${passed} passed\n${failures.join('\n')}`);
    process.exit(1);
}
console.log(`planChangeWarnings: ${passed} passed`);
