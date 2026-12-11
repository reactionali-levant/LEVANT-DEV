import { api } from './client';

export type CommercialPlanPrice = {
    id: number; currency: string; minor_unit_exponent: number; sell_price_minor: number; supplier_price_minor: number | null; cost_minor: number | null;
    tax_rate_bp: number | null; tax_minor: number | null; fees: Record<string, unknown> | null;
    billing_cycle: string; effective_from: string; effective_to: string | null;
};
export type ProviderProduct = {
    id: number; product_id: string; region_code: string; currency: string | null;
    product_type: string; is_standby: boolean; data_allowance_gb: number | null;
    is_unlimited: boolean; reference_price_minor: number | null;
    reference_price_tax_excl_minor: number | null; minor_unit_exponent: number;
    display_name: string | null; last_seen_at: string | null;
    classified_by_user_id: number | null; classified_at: string | null; approved_subscription: boolean;
    approved_data_block_base: boolean; approved_data_block: boolean; recognized: boolean; block_size_gb: number | null;
};
export type PlanMapping = {
    id: number; direction: 'plan_change' | 'new_activation' | 'both'; region_code: string;
    service_type: string | null; account_constraint: string | null; product: ProviderProduct | null;
};
export type BlockRule = {
    id: number; block_size_gb: number; min_quantity: number; max_quantity: number; provider_product_id: number | null;
};
export type BlockPrice = {
    id: number; block_size_gb: number; currency: string; minor_unit_exponent: number;
    unit_sell_price_minor: number; effective_from: string | null; effective_to: string | null;
};
export type ConfigurationFixedPrice = {
    id: number; currency: string; minor_unit_exponent: number; sell_price_minor: number;
    effective_from: string | null; effective_to: string | null;
};
export type PriceComponent = {
    kind: 'base' | 'block'; block_size_gb: number | null; price_id: number;
    unit_sell_price_minor: number; quantity: number; line_sell_price_minor: number;
};
/** How a configuration would sell NOW in USD — or why it is not for sale. */
export type ConfigurationPreview =
    | { unavailable_reason: string }
    | {
        unavailable_reason: null; currency: string; minor_unit_exponent: number; sell_price_minor: number;
        pricing_basis: 'fixed_price' | 'component_formula'; components: PriceComponent[];
    };
export type PlanConfiguration = {
    id: number; blocks_key: string; label: string; total_data_gb: number;
    blocks: Array<{ block_size_gb: number; quantity: number }>;
    published_new_activation: boolean; published_plan_change: boolean; sort_order: number;
    fixed_prices: ConfigurationFixedPrice[]; usd_preview: ConfigurationPreview;
};
export type DataBlockDetails = {
    pricing_method: 'fixed' | 'component'; min_total_blocks: number | null;
    block_rules: BlockRule[]; block_prices: BlockPrice[]; configurations: PlanConfiguration[];
};
/** A reviewed read signature: what a sync must read on a line to bind this plan. */
export type PlanReadMap = {
    id: number; base_product_id: string; family: string;
    blocks: Array<{ product_id: string; units: number; unit_bytes: number | null }>;
    price_id: number; price_sell_minor: number | null; approved_currency: string;
    state: 'active' | 'duplicate_signature' | 'signature_unreadable' | 'inactive' | 'price_needs_update' | 'target_not_bindable';
    /** Other rows carrying this same signature (any state, any plan); the sync binds no line on any of them. */
    duplicate_of: number[];
};
/**
 * How the provider SYNC recognises the plan, apart from the legacy write
 * mapping in `mappings`. Read-only: signatures are approved by the CLI.
 */
export type PlanSyncRecognition = {
    read_maps: PlanReadMap[]; active_count: number; needs_update_count: number; duplicate_count: number;
    legacy_write_mapping: 'present' | 'absent' | 'not_applicable';
};
export type CommercialPlan = {
    id: number; key: string; name_ar: string; description: string | null;
    data_allowance_gb: number | null; is_unlimited: boolean;
    status: 'draft' | 'active' | 'disabled' | 'archived';
    visible_in_new_activation: boolean; visible_in_plan_change: boolean; sort_order: number;
    plan_change_timing_options: Array<'immediate' | 'next_cycle'>;
    plan_change_immediate_enabled: boolean; plan_change_next_cycle_enabled: boolean;
    configuration_kind: 'fixed' | 'data_blocks';
    // For a data-block plan `prices` are its BASE prices; the rest is here.
    data_blocks: DataBlockDetails | null;
    prices: CommercialPlanPrice[]; mappings: PlanMapping[];
    sync_recognition: PlanSyncRecognition;
};
export type CommercialCatalog = {
    plans: CommercialPlan[];
    provider_products: ProviderProduct[];
    // When false (the default), the admin UI hides new data-block / configuration
    // creation and selection. The backend enforces the same boundary regardless.
    dynamic_plans_enabled: boolean;
};

export async function listCommercialCatalog(): Promise<CommercialCatalog> {
    const { data } = await api.get<CommercialCatalog>('/api/accounts/commercial-plans');
    return data;
}
export async function createCommercialPlan(input: Record<string, unknown>): Promise<void> {
    await api.post('/api/accounts/commercial-plans', input);
}
export async function updateCommercialPlan(id: number, input: Record<string, unknown>): Promise<void> {
    await api.patch(`/api/accounts/commercial-plans/${id}`, input);
}
export async function transitionCommercialPlan(id: number, action: 'activate' | 'disable' | 'archive'): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${id}/${action}`);
}
export async function addCommercialPlanPrice(id: number, input: Record<string, unknown>): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${id}/prices`, input);
}
export async function addCommercialPlanMapping(id: number, input: Record<string, unknown>): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${id}/mappings`, input);
}
export async function removeCommercialPlanMapping(id: number): Promise<void> {
    await api.delete(`/api/accounts/commercial-plan-mappings/${id}`);
}
export async function classifyProviderProduct(id: number, input: Record<string, unknown>): Promise<void> {
    await api.post(`/api/accounts/provider-products/${id}/classification`, input);
}

export async function setBlockRule(planId: number, input: { block_size_gb: number; min_quantity: number; max_quantity: number; provider_product_id: number | null }): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${planId}/block-rules`, input);
}
export async function removeBlockRule(ruleId: number): Promise<void> {
    await api.delete(`/api/accounts/commercial-plan-block-rules/${ruleId}`);
}
export async function createPlanConfiguration(planId: number, blocks: Array<{ block_size_gb: number; quantity: number }>): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${planId}/configurations`, { blocks });
}
export async function updatePlanConfiguration(configurationId: number, input: { published_new_activation?: boolean; published_plan_change?: boolean; sort_order?: number }): Promise<void> {
    await api.patch(`/api/accounts/commercial-plan-configurations/${configurationId}`, input);
}
export async function addBlockPrice(planId: number, input: { block_size_gb: number; currency: string; unit_sell_price: string }): Promise<void> {
    await api.post(`/api/accounts/commercial-plans/${planId}/block-prices`, input);
}
export async function addConfigurationPrice(configurationId: number, input: { currency: string; sell_price: string }): Promise<void> {
    await api.post(`/api/accounts/commercial-plan-configurations/${configurationId}/prices`, input);
}
