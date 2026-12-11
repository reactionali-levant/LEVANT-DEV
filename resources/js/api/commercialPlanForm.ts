/**
 * The plan forms' state and the exact payloads they send.
 *
 * Pure, so the contract suite can pin them: the plans page was redesigned
 * (2026-11-01) and a redesign is precisely when a field quietly stops being
 * sent, or a value nobody edited is sent changed. Every write body the page
 * sends is built here, and each is the one the page sent before the redesign,
 * field for field.
 *
 * No imports at all: this module is compiled and run under Node by
 * `npm run test:contract`, so it states the few fields it reads as its own
 * types — the API's `CommercialPlan`, `ProviderProduct` and
 * `ConfigurationPreview` satisfy them structurally.
 */

export type PlanKind = 'fixed' | 'data_blocks';
export type PricingMethod = 'fixed' | 'component';

/** The plan fields the edit form starts from. */
export type PlanSettings = {
    key: string;
    name_ar: string;
    description: string | null;
    configuration_kind: PlanKind;
    data_allowance_gb: number | null;
    is_unlimited: boolean;
    visible_in_new_activation: boolean;
    visible_in_plan_change: boolean;
    plan_change_immediate_enabled: boolean;
    plan_change_next_cycle_enabled: boolean;
    sort_order: number;
    data_blocks: { pricing_method: PricingMethod; min_total_blocks: number | null } | null;
};

/** What decides whether a product may be a plan's subscription, or classified by hand. */
export type ProductApproval = {
    is_standby: boolean;
    approved_subscription: boolean;
    approved_data_block_base: boolean;
    recognized: boolean;
    classified_at: string | null;
};

/** The server's preview of a configuration's price now, or why it is not for sale. */
export type PricePreview =
    | { unavailable_reason: string }
    | {
        unavailable_reason: null;
        minor_unit_exponent: number;
        pricing_basis: 'fixed_price' | 'component_formula';
        components: Array<{ kind: 'base' | 'block'; block_size_gb: number | null; quantity: number; unit_sell_price_minor: number; line_sell_price_minor: number }>;
    };

/** What the create and edit forms hold: strings for the inputs, booleans for the boxes. */
export type PlanForm = {
    key: string;
    name_ar: string;
    description: string;
    configuration_kind: PlanKind;
    data_allowance_gb: string;
    is_unlimited: boolean;
    pricing_method: PricingMethod;
    min_total_blocks: string;
    visible_in_new_activation: boolean;
    visible_in_plan_change: boolean;
    plan_change_immediate_enabled: boolean;
    plan_change_next_cycle_enabled: boolean;
    sort_order: string;
};

/** A new plan's defaults — the server's own (immediate on, next cycle off), and invisible everywhere. */
export const BLANK_PLAN_FORM: PlanForm = {
    key: '', name_ar: '', description: '', configuration_kind: 'fixed',
    data_allowance_gb: '', is_unlimited: false, pricing_method: 'component', min_total_blocks: '1',
    visible_in_new_activation: false, visible_in_plan_change: false,
    plan_change_immediate_enabled: true, plan_change_next_cycle_enabled: false, sort_order: '0',
};

/** The edit form, filled from the plan exactly as the server holds it. */
export function planFormFrom(plan: PlanSettings): PlanForm {
    const minimum = plan.data_blocks?.min_total_blocks ?? null;

    return {
        key: plan.key,
        name_ar: plan.name_ar,
        description: plan.description ?? '',
        configuration_kind: plan.configuration_kind,
        data_allowance_gb: plan.data_allowance_gb === null ? '' : String(plan.data_allowance_gb),
        is_unlimited: plan.is_unlimited,
        pricing_method: plan.data_blocks?.pricing_method ?? 'component',
        min_total_blocks: minimum === null ? '' : String(minimum),
        visible_in_new_activation: plan.visible_in_new_activation,
        visible_in_plan_change: plan.visible_in_plan_change,
        plan_change_immediate_enabled: plan.plan_change_immediate_enabled,
        plan_change_next_cycle_enabled: plan.plan_change_next_cycle_enabled,
        sort_order: String(plan.sort_order),
    };
}

/**
 * `POST /commercial-plans`. A data-block plan's data is its configurations'
 * blocks, so it sends no allowance of its own and is never "unlimited"; a
 * fixed plan sends no block fields at all (the server refuses them by name).
 */
export function createPlanPayload(form: PlanForm): Record<string, unknown> {
    const blocks = form.configuration_kind === 'data_blocks';

    return {
        key: form.key,
        name_ar: form.name_ar,
        description: form.description.trim() || null,
        data_allowance_gb: blocks || form.is_unlimited ? null : Number(form.data_allowance_gb),
        is_unlimited: blocks ? false : form.is_unlimited,
        visible_in_new_activation: form.visible_in_new_activation,
        visible_in_plan_change: form.visible_in_plan_change,
        plan_change_immediate_enabled: form.plan_change_immediate_enabled,
        plan_change_next_cycle_enabled: form.plan_change_next_cycle_enabled,
        sort_order: Number(form.sort_order),
        configuration_kind: form.configuration_kind,
        ...(blocks ? { pricing_method: form.pricing_method, min_total_blocks: Number(form.min_total_blocks) } : {}),
    };
}

/**
 * `PATCH /commercial-plans/{id}`. Never the key or the kind: the key is the
 * plan's identity and the kind is fixed at creation, so neither is sent.
 */
export function updatePlanPayload(form: PlanForm): Record<string, unknown> {
    const blocks = form.configuration_kind === 'data_blocks';

    return {
        name_ar: form.name_ar,
        description: form.description,
        ...(blocks ? {
            pricing_method: form.pricing_method,
            min_total_blocks: Number(form.min_total_blocks),
        } : {
            data_allowance_gb: form.is_unlimited ? null : Number(form.data_allowance_gb),
            is_unlimited: form.is_unlimited,
        }),
        visible_in_new_activation: form.visible_in_new_activation,
        visible_in_plan_change: form.visible_in_plan_change,
        plan_change_immediate_enabled: form.plan_change_immediate_enabled,
        plan_change_next_cycle_enabled: form.plan_change_next_cycle_enabled,
    };
}

/**
 * Whether the edit form differs from the plan it was filled from. Text is
 * compared trimmed, as the server stores it (`TrimStrings`): a save that only
 * added a space changes nothing, and must not leave the form "unsaved".
 */
export function isPlanFormDirty(plan: PlanSettings, form: PlanForm): boolean {
    const comparable = (body: Record<string, unknown>) => JSON.stringify(body, (_, value) => (typeof value === 'string' ? value.trim() : value));

    return comparable(updatePlanPayload(planFormFrom(plan))) !== comparable(updatePlanPayload(form));
}

/** A price version for a plan (its only price, or a data-block plan's base). */
export type PriceForm = { currency: string; sell_price: string; supplier_price: string; cost: string; billing_cycle: string };
export const BLANK_PRICE_FORM: PriceForm = { currency: 'USD', sell_price: '', supplier_price: '', cost: '', billing_cycle: 'monthly' };

export function pricePayload(form: PriceForm): Record<string, unknown> {
    return {
        currency: form.currency,
        sell_price: form.sell_price.trim(),
        // «سعر المورد الأساسي» B — optional, distinct from the internal cost.
        // Optional-chained: a caller building a price form without this field
        // (older callers, tests) must not throw on .trim(); an absent baseline
        // is sent as null, exactly as a blank one.
        supplier_price: form.supplier_price?.trim() || null,
        cost: form.cost.trim() || null,
        billing_cycle: form.billing_cycle,
    };
}

export type MappingForm = { provider_product_id: string; direction: 'plan_change' | 'new_activation' | 'both'; account_constraint: string };
export const BLANK_MAPPING_FORM: MappingForm = { provider_product_id: '', direction: 'plan_change', account_constraint: '' };

export function mappingPayload(form: MappingForm): Record<string, unknown> {
    return {
        provider_product_id: Number(form.provider_product_id), direction: form.direction,
        account_constraint: form.account_constraint.trim() || null,
    };
}

export type RuleForm = { block_size_gb: string; min_quantity: string; max_quantity: string; provider_product_id: string };
export const BLANK_RULE_FORM: RuleForm = { block_size_gb: '', min_quantity: '0', max_quantity: '', provider_product_id: '' };

/** A rule as the form shows it, so editing one starts from what it is — not from blank, which would unlink its product. */
export function ruleFormFrom(rule: { block_size_gb: number; min_quantity: number; max_quantity: number; provider_product_id: number | null }): RuleForm {
    return {
        block_size_gb: String(rule.block_size_gb), min_quantity: String(rule.min_quantity), max_quantity: String(rule.max_quantity),
        provider_product_id: rule.provider_product_id === null ? '' : String(rule.provider_product_id),
    };
}

export function rulePayload(form: RuleForm): { block_size_gb: number; min_quantity: number; max_quantity: number; provider_product_id: number | null } {
    return {
        block_size_gb: Number(form.block_size_gb),
        min_quantity: Number(form.min_quantity || '0'),
        max_quantity: Number(form.max_quantity),
        provider_product_id: form.provider_product_id ? Number(form.provider_product_id) : null,
    };
}

export type UnitPriceForm = { block_size_gb: string; currency: string; unit_sell_price: string };
export const BLANK_UNIT_PRICE_FORM: UnitPriceForm = { block_size_gb: '', currency: 'USD', unit_sell_price: '' };

export function unitPricePayload(form: UnitPriceForm): { block_size_gb: number; currency: string; unit_sell_price: string } {
    return { block_size_gb: Number(form.block_size_gb), currency: form.currency, unit_sell_price: form.unit_sell_price.trim() };
}

/** A new configuration: every size the plan has a rule for, an empty quantity meaning none. */
export function configurationBlocks(sizes: number[], quantities: Record<number, string>): Array<{ block_size_gb: number; quantity: number }> {
    return sizes.map((size) => ({ block_size_gb: size, quantity: Number(quantities[size] || '0') }));
}

export type FixedPriceForm = { currency: string; sell_price: string };
export const BLANK_FIXED_PRICE_FORM: FixedPriceForm = { currency: 'USD', sell_price: '' };

export function fixedPricePayload(form: FixedPriceForm): { currency: string; sell_price: string } {
    return { currency: form.currency, sell_price: form.sell_price.trim() };
}

/**
 * Whether the page offers any write on this plan. An archived plan is
 * read-only on every tab (owner review of PR #103, 2026-11-01).
 *
 * This is the page's rule, not the server's: the server refuses settings,
 * rules, configurations and their prices on an archived plan
 * (`plan_archived`), but still accepts a plan price version and adding or
 * removing a mapping (`PlanPricingService`, `PlanProviderMappingService`).
 * Whether it should is a backend decision, deliberately not made here.
 */
export function isPlanReadOnly(plan: { status: string }): boolean {
    return plan.status === 'archived';
}

/** Publishing or withdrawing a configuration for ONE request type — the only field the page sends. */
export function publicationPayload(
    direction: 'published_new_activation' | 'published_plan_change', published: boolean,
): { published_new_activation?: boolean; published_plan_change?: boolean } {
    return direction === 'published_new_activation' ? { published_new_activation: published } : { published_plan_change: published };
}

export type ClassificationForm = { product_type: string; data_allowance_gb: string; is_unlimited: boolean };

/** Only a subscription carries an allowance or "unlimited"; every other type sends neither. */
export function classificationPayload(form: ClassificationForm): Record<string, unknown> {
    const subscription = form.product_type === 'subscription_plan';

    return {
        product_type: form.product_type,
        data_allowance_gb: subscription && !form.is_unlimited ? Number(form.data_allowance_gb) : null,
        is_unlimited: subscription && form.is_unlimited,
    };
}

/** A stored minor-unit amount in its major unit, e.g. 6500 at exponent 2 -> `65.00`. */
export function formatMinor(minor: number | null, exponent = 2): string {
    if (minor === null) return '—';

    return (minor / (10 ** exponent)).toFixed(exponent);
}

/**
 * The price version in force now for one currency, or null. The list arrives
 * newest first; a version still to start, or one already closed, is not it.
 */
export function currentPrice<T extends { currency: string; effective_from: string | null; effective_to: string | null }>(
    prices: T[], currency = 'USD', now: Date = new Date(),
): T | null {
    const at = now.getTime();

    return prices.find((price) => price.currency === currency
        && (price.effective_from === null || Date.parse(price.effective_from) <= at)
        && (price.effective_to === null || Date.parse(price.effective_to) > at)) ?? null;
}

/**
 * The provider products a plan may be mapped to — the server's own rule
 * (`ProviderProduct::servesPlan`): a data-block plan only on an approved
 * data-block base, a fixed plan only on an approved subscription, never
 * Standby. The old page offered subscriptions to every plan, so a Priority
 * plan could not be mapped from the page at all.
 */
export function mappableProducts<T extends ProductApproval>(plan: { configuration_kind: PlanKind }, products: T[]): T[] {
    return products.filter((product) => !product.is_standby && (plan.configuration_kind === 'data_blocks'
        ? product.approved_data_block_base
        : product.approved_subscription));
}

/**
 * A product whose identity the server owns, so classifying it by hand is
 * refused (`provider_product_classification_protected`): a recognised
 * Priority id, or a subscription approved without any classification — which
 * only the server's allow-list of read-verified ids can do.
 *
 * A hint for hiding a button that can only fail, read from what the API
 * says; it is not the rule. An allow-listed id that was once classified by
 * hand reads as classifiable here, and the server refuses it by name.
 */
export function isServerIdentified(product: ProductApproval): boolean {
    return product.recognized || (product.approved_subscription && product.classified_at === null);
}

/** The total a configuration's blocks add up to, for the create form's live sum. Pass only the plan's current sizes. */
export function configurationTotals(quantities: Record<number, string>): { blocks: number; gb: number } {
    return Object.entries(quantities).reduce((sum, [size, raw]) => {
        const count = Number(raw);
        if (!Number.isInteger(count) || count <= 0) return sum;

        return { blocks: sum.blocks + count, gb: sum.gb + count * Number(size) };
    }, { blocks: 0, gb: 0 });
}

/** The preview's formula lines, or none when the price is fixed or unavailable. */
export function previewComponents(preview: PricePreview): Array<{ kind: 'base' | 'block'; size: number | null; quantity: number; unit: string; line: string }> {
    if (preview.unavailable_reason !== null || preview.pricing_basis !== 'component_formula') return [];

    return preview.components.map((component) => ({
        kind: component.kind,
        size: component.block_size_gb,
        quantity: component.quantity,
        unit: formatMinor(component.unit_sell_price_minor, preview.minor_unit_exponent),
        line: formatMinor(component.line_sell_price_minor, preview.minor_unit_exponent),
    }));
}
