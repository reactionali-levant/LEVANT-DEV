/**
 * The plans page after its redesign (2026-11-01): same writes, same values.
 *
 * A redesign is when a field quietly stops being sent, or a value nobody
 * touched is sent changed — a fixed plan's allowance zeroed, a data-block plan
 * sent an "unlimited" it may not carry. These pin the payloads the page sends
 * to the shapes it sent before, and pin that saving an untouched form sends
 * back exactly what the server holds.
 *
 * The last group reads the sources: the overflow that made the old page
 * scroll sideways came from grid items and fieldsets that could not shrink,
 * and the old archive used `window.confirm`, which names no plan.
 */
import { readFileSync, readdirSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    BLANK_MAPPING_FORM, BLANK_PLAN_FORM, BLANK_PRICE_FORM, BLANK_RULE_FORM, classificationPayload, configurationBlocks,
    configurationTotals, createPlanPayload, currentPrice, fixedPricePayload, formatMinor, isPlanFormDirty, isPlanReadOnly,
    isServerIdentified, mappableProducts, mappingPayload, planFormFrom, previewComponents, pricePayload, publicationPayload,
    ruleFormFrom, rulePayload, unitPricePayload, updatePlanPayload,
    type PlanSettings, type ProductApproval,
} from '../../resources/js/api/commercialPlanForm.js';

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

function same(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(sorted(actual));
    const e = JSON.stringify(sorted(expected));
    if (a !== e) throw new Error(`${message}\n      got:      ${a}\n      expected: ${e}`);
}

function sorted(value: unknown): unknown {
    if (Array.isArray(value)) return value.map(sorted);
    if (value !== null && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value as Record<string, unknown>).sort(([a], [b]) => a.localeCompare(b)).map(([k, v]) => [k, sorted(v)]));
    }

    return value;
}

function assert(condition: boolean, message: string): void {
    if (!condition) throw new Error(message);
}

const fixedPlan: PlanSettings = {
    key: 'roam-100', name_ar: 'باقة 100 GB', description: null, configuration_kind: 'fixed',
    data_allowance_gb: 100, is_unlimited: false, visible_in_new_activation: true, visible_in_plan_change: false,
    plan_change_immediate_enabled: true, plan_change_next_cycle_enabled: false, sort_order: 10, data_blocks: null,
};
const unlimitedPlan: PlanSettings = { ...fixedPlan, key: 'unlimited', data_allowance_gb: null, is_unlimited: true, description: 'مفتوحة' };
const blocksPlan: PlanSettings = {
    ...fixedPlan, key: 'local-priority', configuration_kind: 'data_blocks', data_allowance_gb: null,
    plan_change_immediate_enabled: false, plan_change_next_cycle_enabled: true,
    data_blocks: { pricing_method: 'fixed', min_total_blocks: 2 },
};

// ---- Create -------------------------------------------------------------

test('a fixed plan is created with its allowance and no block fields', () => {
    same(createPlanPayload({ ...BLANK_PLAN_FORM, key: 'roam-200', name_ar: 'باقة 200', data_allowance_gb: '200', sort_order: '5', visible_in_plan_change: true }), {
        key: 'roam-200', name_ar: 'باقة 200', description: null, data_allowance_gb: 200, is_unlimited: false,
        visible_in_new_activation: false, visible_in_plan_change: true,
        plan_change_immediate_enabled: true, plan_change_next_cycle_enabled: false, sort_order: 5, configuration_kind: 'fixed',
    }, 'the create payload of a fixed plan changed');
});

test('an unlimited fixed plan sends no allowance', () => {
    const body = createPlanPayload({ ...BLANK_PLAN_FORM, key: 'open', name_ar: 'مفتوحة', data_allowance_gb: '300', is_unlimited: true });
    same([body.data_allowance_gb, body.is_unlimited], [null, true], 'an unlimited plan kept a typed allowance');
});

test('a data-block plan is created with its method and minimum, never an allowance or "unlimited"', () => {
    const body = createPlanPayload({
        ...BLANK_PLAN_FORM, key: 'lp', name_ar: 'أولوية', configuration_kind: 'data_blocks',
        data_allowance_gb: '100', is_unlimited: true, pricing_method: 'fixed', min_total_blocks: '3',
    });
    same([body.data_allowance_gb, body.is_unlimited, body.pricing_method, body.min_total_blocks, body.configuration_kind],
        [null, false, 'fixed', 3, 'data_blocks'], 'a data-block plan carried fields of the wrong kind');
    // And with "unlimited" off, so the allowance is dropped for being a data-block plan, not for being unlimited.
    const limited = createPlanPayload({ ...BLANK_PLAN_FORM, key: 'lp', name_ar: 'أولوية', configuration_kind: 'data_blocks', data_allowance_gb: '100' });
    same(limited.data_allowance_gb, null, 'a data-block plan sent an allowance of its own');
});

test('a fixed plan never sends the block fields the server refuses by name', () => {
    const body = createPlanPayload({ ...BLANK_PLAN_FORM, key: 'x', name_ar: 'x', data_allowance_gb: '1', pricing_method: 'fixed', min_total_blocks: '4' });
    assert(!('pricing_method' in body) && !('min_total_blocks' in body), 'pricing_method / min_total_blocks sent on a fixed plan');
});

test('a blank description is created as null, a written one as written', () => {
    assert(createPlanPayload({ ...BLANK_PLAN_FORM, description: '   ' }).description === null, 'a blank description was sent as text');
    assert(createPlanPayload({ ...BLANK_PLAN_FORM, description: 'وصف' }).description === 'وصف', 'a description was lost');
});

// ---- Edit ---------------------------------------------------------------

test('an edit never sends the key or the kind', () => {
    for (const plan of [fixedPlan, unlimitedPlan, blocksPlan]) {
        const body = updatePlanPayload(planFormFrom(plan));
        assert(!('key' in body) && !('configuration_kind' in body), `${plan.key}: an edit sent its identity`);
    }
});

test('saving an untouched form sends back exactly what the server holds', () => {
    same(updatePlanPayload(planFormFrom(fixedPlan)), {
        name_ar: 'باقة 100 GB', description: '', data_allowance_gb: 100, is_unlimited: false,
        visible_in_new_activation: true, visible_in_plan_change: false,
        plan_change_immediate_enabled: true, plan_change_next_cycle_enabled: false,
    }, 'a fixed plan round-tripped changed');
    same(updatePlanPayload(planFormFrom(unlimitedPlan)).data_allowance_gb, null, 'an unlimited plan gained an allowance');
    same(updatePlanPayload(planFormFrom(blocksPlan)), {
        name_ar: 'باقة 100 GB', description: '', pricing_method: 'fixed', min_total_blocks: 2,
        visible_in_new_activation: true, visible_in_plan_change: false,
        plan_change_immediate_enabled: false, plan_change_next_cycle_enabled: true,
    }, 'a data-block plan round-tripped changed');
});

test('an edit sends no display order, exactly as the old edit form', () => {
    assert(!('sort_order' in updatePlanPayload({ ...planFormFrom(fixedPlan), sort_order: '' })), 'an edit sends sort_order — a cleared field would move the plan to the top');
});

test('an untouched form is not dirty, and a change is', () => {
    for (const plan of [fixedPlan, unlimitedPlan, blocksPlan]) {
        assert(!isPlanFormDirty(plan, planFormFrom(plan)), `${plan.key}: an untouched form reads as changed`);
    }
    assert(isPlanFormDirty(fixedPlan, { ...planFormFrom(fixedPlan), visible_in_plan_change: true }), 'a visibility change was not seen');
    assert(isPlanFormDirty(blocksPlan, { ...planFormFrom(blocksPlan), pricing_method: 'component' }), 'a pricing-method change was not seen');
    assert(!isPlanFormDirty(fixedPlan, { ...planFormFrom(fixedPlan), name_ar: ' باقة 100 GB  ' }), 'spaces the server trims read as an unsaved change');
});

// ---- Every other write --------------------------------------------------

test('a price version is sent as before, now carrying the supplier baseline', () => {
    // supplier_price (B) is always present in the body: the trimmed value when
    // entered, null when blank or absent. A blank cost is still null.
    same(pricePayload({ ...BLANK_PRICE_FORM, sell_price: ' 65.00 ', cost: '  ' }), { currency: 'USD', sell_price: '65.00', supplier_price: null, cost: null, billing_cycle: 'monthly' }, 'the price body changed');
    same(pricePayload({ ...BLANK_PRICE_FORM, currency: 'EUR', sell_price: '9', supplier_price: ' 7 ', cost: '7.5', billing_cycle: 'yearly' }), { currency: 'EUR', sell_price: '9', supplier_price: '7', cost: '7.5', billing_cycle: 'yearly' }, 'a typed price field was lost');
    // A form object with no supplier_price field at all must not throw on .trim().
    same(pricePayload({ currency: 'EUR', sell_price: '9', cost: '7.5', billing_cycle: 'yearly' } as never), { currency: 'EUR', sell_price: '9', supplier_price: null, cost: '7.5', billing_cycle: 'yearly' }, 'an absent supplier price was not sent as null');
});

test('a mapping is sent as before', () => {
    same(mappingPayload({ ...BLANK_MAPPING_FORM, provider_product_id: '7', account_constraint: '  ' }), { provider_product_id: 7, direction: 'plan_change', account_constraint: null }, 'the mapping body changed');
    same(mappingPayload({ provider_product_id: '3', direction: 'both', account_constraint: ' ACC-1 ' }).account_constraint, 'ACC-1', 'an account scope was lost');
});

test('a block rule is sent as before, and editing one starts from what it is', () => {
    same(rulePayload({ ...BLANK_RULE_FORM, block_size_gb: '50', min_quantity: '', max_quantity: '10' }), { block_size_gb: 50, min_quantity: 0, max_quantity: 10, provider_product_id: null }, 'the rule body changed');
    const rule = { block_size_gb: 500, min_quantity: 1, max_quantity: 2, provider_product_id: 9 };
    same(rulePayload(ruleFormFrom(rule)), rule, 'saving an untouched rule changes it — its product or limits were dropped');
    same(rulePayload(ruleFormFrom({ ...rule, provider_product_id: null })).provider_product_id, null, 'an unlinked rule gained a product');
});

test('a block price, a configuration and a fixed price are sent as before', () => {
    same(unitPricePayload({ block_size_gb: '50', currency: 'USD', unit_sell_price: ' 12.00 ' }), { block_size_gb: 50, currency: 'USD', unit_sell_price: '12.00' }, 'the block price body changed');
    same(configurationBlocks([50, 500], { 50: '2' }), [{ block_size_gb: 50, quantity: 2 }, { block_size_gb: 500, quantity: 0 }], 'the configuration body changed');
    same(fixedPricePayload({ currency: 'USD', sell_price: ' 59.00 ' }), { currency: 'USD', sell_price: '59.00' }, 'the fixed price body changed');
});

test('publishing sends one flag for one request type, and nothing else', () => {
    same(publicationPayload('published_new_activation', true), { published_new_activation: true }, 'publishing for new activation sent something else');
    same(publicationPayload('published_plan_change', false), { published_plan_change: false }, 'withdrawing from plan change sent something else');
});

test('only an archived plan is read-only', () => {
    same(['draft', 'active', 'disabled', 'archived'].map((status) => isPlanReadOnly({ status })), [false, false, false, true], 'the read-only rule moved');
});

test('a classification carries an allowance only for a subscription', () => {
    same(classificationPayload({ product_type: 'subscription_plan', data_allowance_gb: '100', is_unlimited: false }), { product_type: 'subscription_plan', data_allowance_gb: 100, is_unlimited: false }, 'a limited subscription lost its allowance');
    same(classificationPayload({ product_type: 'subscription_plan', data_allowance_gb: '100', is_unlimited: true }), { product_type: 'subscription_plan', data_allowance_gb: null, is_unlimited: true }, 'an unlimited subscription kept an allowance');
    same(classificationPayload({ product_type: 'data_block', data_allowance_gb: '50', is_unlimited: true }), { product_type: 'data_block', data_allowance_gb: null, is_unlimited: false }, 'a block was sent an allowance');
});

// ---- Prices and products ------------------------------------------------

const NOW = new Date('2026-11-01T12:00:00Z');
const price = (currency: string, from: string | null, to: string | null) => ({ currency, effective_from: from, effective_to: to });

test('the current price is the version in force now, in the currency asked for', () => {
    const history = [
        price('USD', '2026-12-01T00:00:00Z', null),
        price('EUR', '2026-10-01T00:00:00Z', null),
        price('USD', '2026-10-01T00:00:00Z', null),
        price('USD', '2026-09-01T00:00:00Z', '2026-10-01T00:00:00Z'),
    ];
    assert(currentPrice(history, 'USD', NOW) === history[2], 'a future or closed version was taken as current');
    assert(currentPrice(history, 'EUR', NOW) === history[1], 'the currency was ignored');
    assert(currentPrice([history[3]], 'USD', NOW) === null, 'a closed version was taken as current');
});

const product = (overrides: Partial<ProductApproval> & { id: number }) => ({
    is_standby: false, approved_subscription: false, approved_data_block_base: false, recognized: false, classified_at: null, ...overrides,
});

test('a plan is offered only the products the server lets it map', () => {
    const products = [
        product({ id: 1, approved_subscription: true }),
        product({ id: 2, approved_data_block_base: true, recognized: true }),
        product({ id: 3, approved_subscription: true, is_standby: true }),
        product({ id: 4 }),
    ];
    same(mappableProducts({ configuration_kind: 'fixed' }, products).map((p) => p.id), [1], 'a fixed plan was offered a non-subscription');
    same(mappableProducts({ configuration_kind: 'data_blocks' }, products).map((p) => p.id), [2], 'a data-block plan was offered something other than its base');
});

test('only a product the server does not already know may be classified by hand', () => {
    assert(isServerIdentified(product({ id: 1, recognized: true })), 'a recognised Priority id was offered for classification');
    assert(isServerIdentified(product({ id: 2, approved_subscription: true })), 'an allow-listed subscription was offered for classification');
    assert(!isServerIdentified(product({ id: 3, approved_subscription: true, classified_at: '2026-10-30T00:00:00Z' })), 'a hand-classified product was locked');
    assert(!isServerIdentified(product({ id: 4 })), 'an unclassified capture was locked');
});

test('amounts are shown in their major unit', () => {
    same([formatMinor(6500), formatMinor(12345, 3), formatMinor(7, 0), formatMinor(null)], ['65.00', '12.345', '7', '—'], 'an amount was misprinted');
});

test("a configuration's live total ignores what is not a count", () => {
    same(configurationTotals({ 50: '3', 500: '1', 1000: '', 5: '-2', 7: '1.5' }), { blocks: 4, gb: 650 }, 'the live total counted a non-count');
});

test('the formula lines appear only for a price the formula made', () => {
    const components = [
        { kind: 'base' as const, block_size_gb: null, quantity: 1, unit_sell_price_minor: 4000, line_sell_price_minor: 4000 },
        { kind: 'block' as const, block_size_gb: 50, quantity: 2, unit_sell_price_minor: 1200, line_sell_price_minor: 2400 },
    ];
    same(previewComponents({ unavailable_reason: null, minor_unit_exponent: 2, pricing_basis: 'component_formula', components }).map((l) => [l.size, l.quantity, l.unit, l.line]),
        [[null, 1, '40.00', '40.00'], [50, 2, '12.00', '24.00']], 'the formula lines are wrong');
    same(previewComponents({ unavailable_reason: null, minor_unit_exponent: 2, pricing_basis: 'fixed_price', components }), [], 'a fixed price showed formula lines');
    same(previewComponents({ unavailable_reason: 'configuration_unpriced' }), [], 'an unavailable price showed formula lines');
});

// ---- Sources ------------------------------------------------------------

const plansDir = resolve(process.cwd(), 'resources/js/components/plans');
const sources = [
    'resources/js/pages/AdminCommercialPlansPage.tsx',
    'resources/js/components/DataBlockPlanPanel.tsx',
    ...readdirSync(plansDir).map((name) => `resources/js/components/plans/${name}`),
// Comments stripped: they explain WHY the dialog went, by naming it.
].map((path) => [path, readFileSync(resolve(process.cwd(), path), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '')] as const);
const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const arText = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');

function rule(selector: string): string {
    const match = new RegExp(`(?:^|\\})\\s*${selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*\\{([^}]*)\\}`).exec(css);

    return match === null ? '' : match[1];
}

test('no plans screen asks through a browser dialog', () => {
    for (const [path, source] of sources) {
        assert(!/window\.confirm|window\.alert|\bconfirm\(/.test(source), `${path} asks through a browser dialog, which names no plan`);
    }
});

test('no plans screen renders a native dropdown', () => {
    for (const [path, source] of sources) {
        assert(!/<select[\s>]/.test(source), `${path} renders a native <select> beside the custom ones`);
    }
});

test('the plans grids and fieldsets can shrink inside their column', () => {
    assert(/min-width:\s*0/.test(rule('.plan-fields > *')), '.plan-fields items keep their content width again — a long id widens the row');
    assert(/minmax\(min\(100%/.test(rule('.plan-fields')), '.plan-fields columns no longer collapse to the container on a phone');
    assert(/min-width:\s*0/.test(rule('.plan-section')), 'a plan fieldset keeps min-width: min-content again');
    assert(/min-width:\s*0/.test(rule('.plan-choices')), 'the choice fieldset keeps min-width: min-content again');
});

test('a long-id picker wraps rather than cutting the id off', () => {
    const wrap = /\.sel--wrap \.sel__value,\s*\.sel__list--wrap \.sel__option-label\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
    assert(/white-space:\s*normal/.test(wrap), 'the wrapping picker rule is gone or no longer wraps');
});

test('every write on the page sends its body through the builder pinned above', () => {
    const code = Object.fromEntries(sources);
    const calls: Array<[string, string]> = [
        ['resources/js/components/plans/PlanCreateForm.tsx', 'createCommercialPlan(createPlanPayload(form))'],
        ['resources/js/components/plans/PlanOverview.tsx', 'updateCommercialPlan(plan.id, updatePlanPayload(form))'],
        ['resources/js/components/plans/PlanPricesPanel.tsx', 'addCommercialPlanPrice(plan.id, pricePayload(priceForm))'],
        ['resources/js/components/plans/PlanPricesPanel.tsx', 'addBlockPrice(plan.id, unitPricePayload(unitForm))'],
        ['resources/js/components/plans/PlanMappingsPanel.tsx', 'addCommercialPlanMapping(plan.id, mappingPayload(form))'],
        ['resources/js/components/DataBlockPlanPanel.tsx', 'setBlockRule(plan.id, rulePayload(ruleForm))'],
        ['resources/js/components/DataBlockPlanPanel.tsx', 'createPlanConfiguration(plan.id, configurationBlocks(sizes, quantities))'],
        ['resources/js/components/plans/ConfigurationCard.tsx', 'addConfigurationPrice(configuration.id, fixedPricePayload(fixedForm))'],
        ['resources/js/components/plans/ProviderProductsPanel.tsx', 'classifyProviderProduct(product.id, classificationPayload(draft))'],
        ['resources/js/components/plans/ConfigurationCard.tsx', 'updatePlanConfiguration(configuration.id, publicationPayload(direction, !published))'],
    ];
    for (const [path, call] of calls) {
        assert((code[path] ?? '').includes(call), `${path} no longer sends ${call.split('(')[0]} through its pinned builder`);
    }
});

test("Starlink's price is labelled as its reference, never as a selling price", () => {
    const label = /plan_admin_reference_price:\s*'([^']*)'/.exec(arText)?.[1] ?? '';
    assert(label.includes('Starlink') && label.includes('المرجعي'), `the Starlink price is labelled «${label}»`);
    assert(!/بيع/.test(label), 'the Starlink reference price is labelled as a sale price');
});

test('every panel that writes decides read-only by the one rule', () => {
    const code = Object.fromEntries(sources);
    for (const path of [
        'resources/js/components/plans/PlanOverview.tsx', 'resources/js/components/plans/PlanPricesPanel.tsx',
        'resources/js/components/plans/PlanMappingsPanel.tsx', 'resources/js/components/DataBlockPlanPanel.tsx',
        'resources/js/components/plans/PlanLifecycle.tsx',
    ]) {
        assert((code[path] ?? '').includes('isPlanReadOnly(plan)'), `${path} decides read-only on its own — an archived plan can be writable on one tab and not the next`);
    }
    // Publication goes through the question, never a bare button.
    const card = code['resources/js/components/plans/ConfigurationCard.tsx'] ?? '';
    assert(/<ConfirmAction[\s\S]*publicationPayload/.test(card) && !/onClick=\{[^}]*updatePlanConfiguration/.test(card), 'a configuration is published with one click again');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) console.log(failure);
    throw new Error(`commercialPlanFormContract: ${failures.length} failing, ${passed} passing`);
}
console.log(`commercialPlanFormContract: ${passed} passing`);
