import { FormEvent, useState } from 'react';
import { classifyProviderProduct, ProviderProduct } from '../../api/commercialPlans';
import { classificationPayload, formatMinor, isServerIdentified, type ClassificationForm } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { Select } from '../Select';
import { PlanCheck, PlanField } from './PlanFormControls';
import { localDay, text } from './planText';
import type { PlanAct } from './planAct';

type Props = { products: ProviderProduct[]; busy: boolean; act: PlanAct };

const TYPES = ['subscription_plan', 'access_fee', 'standby', 'data_block', 'data_block_base', 'data_top_up'];

function draftOf(product: ProviderProduct): ClassificationForm {
    return {
        product_type: product.product_type === 'unknown' ? '' : product.product_type,
        data_allowance_gb: product.data_allowance_gb === null ? '' : String(product.data_allowance_gb),
        is_unlimited: product.is_unlimited,
    };
}

/**
 * What the Extension has seen of Starlink's products, for review and
 * classification. A product's Starlink price is shown as Starlink's
 * REFERENCE, labelled as such: it is never a LEVANT selling price, and
 * nothing on this panel sets one.
 */
export function ProviderProductsPanel({ products, busy, act }: Props) {
    const [open, setOpen] = useState(false);
    const [pendingOnly, setPendingOnly] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [draft, setDraft] = useState<ClassificationForm>({ product_type: '', data_allowance_gb: '', is_unlimited: false });
    const pending = products.filter((product) => !isServerIdentified(product) && product.classified_at === null);
    const shown = pendingOnly ? pending : products;

    async function submit(event: FormEvent, product: ProviderProduct) {
        event.preventDefault();
        const saved = await act(() => classifyProviderProduct(product.id, classificationPayload(draft)), ar.plan_done_classified);
        if (saved) setEditing(null);
    }

    return (
        <section className="card plan-products" aria-labelledby="plan-products-title">
            <div className="plan-products__head">
                <div>
                    <h2 id="plan-products-title">{ar.plan_admin_provider_catalog} <span className="plan-count">({products.length})</span></h2>
                    <p className="desc">{ar.plan_products_intro}</p>
                </div>
                <button type="button" className="btn btn-secondary btn-sm" data-catalog-toggle aria-expanded={open} aria-controls={open ? 'plan-products-body' : undefined}
                        onClick={() => setOpen((was) => !was)}>
                    {open ? ar.plan_products_hide : ar.plan_products_show}
                </button>
            </div>

            {open && (
                <div id="plan-products-body">
                    <p className="plan-section__hint">{ar.plan_admin_provider_catalog_hint}</p>
                    <div className="segmented plan-segmented" role="group" aria-label={ar.plan_admin_provider_catalog}>
                        <button type="button" className={`segmented__item${pendingOnly ? '' : ' is-active'}`} aria-pressed={!pendingOnly} onClick={() => setPendingOnly(false)}>
                            {ar.plan_admin_filter_all} ({products.length})
                        </button>
                        <button type="button" className={`segmented__item${pendingOnly ? ' is-active' : ''}`} aria-pressed={pendingOnly} onClick={() => setPendingOnly(true)}>
                            {ar.plan_products_pending} ({pending.length})
                        </button>
                    </div>
                    {shown.length === 0 ? <p className="plan-empty-line">{pendingOnly ? ar.plan_products_none_pending : ar.plan_products_none}</p> : (
                        <ul className="plan-products__list">
                            {shown.map((product) => {
                                const identified = isServerIdentified(product);
                                const status = identified ? ar.plan_admin_recognized
                                    : product.classified_at ? ar.plan_admin_classified : ar.plan_admin_not_classified;

                                return (
                                    <li key={product.id} className="plan-product">
                                        <div className="plan-product__head">
                                            <bdi dir="ltr" className="plan-code plan-code--wrap">{product.product_id}</bdi>
                                            <span className="badge badge-soft">{product.region_code}</span>
                                        </div>
                                        <div className="plan-product__badges">
                                            <span className={`badge ${product.product_type === 'unknown' ? 'badge-warn' : 'badge-soft'}`}>{text(`plan_product_type_${product.product_type}`)}</span>
                                            {product.block_size_gb !== null && <span className="badge badge-soft">{ar.plan_products_block_size}: <bdi dir="ltr">{product.block_size_gb} GB</bdi></span>}
                                        </div>
                                        <dl className="plan-product__facts">
                                            <div><dt>{ar.plan_admin_reference_price}</dt>
                                                <dd><bdi dir="ltr">{formatMinor(product.reference_price_minor, product.minor_unit_exponent)} {product.currency ?? ''}</bdi></dd></div>
                                            <div><dt>{ar.plan_admin_seen_at}</dt><dd>{localDay(product.last_seen_at)}</dd></div>
                                            <div><dt>{ar.plan_products_review}</dt><dd>{status}</dd></div>
                                        </dl>
                                        {identified ? null : editing === product.id ? (
                                            <form className="plan-subform" onSubmit={(event) => void submit(event, product)}>
                                                <div className="plan-fields">
                                                    <PlanField label={ar.plan_admin_product_type} wide>
                                                        {({ id }) => (
                                                            <Select id={id} className="sel--wrap" listClassName="sel__list--wrap" value={draft.product_type} placeholder={ar.plan_admin_select_product_type}
                                                                    options={TYPES.map((value) => ({ value, label: text(`plan_product_type_${value}`) }))}
                                                                    onChange={(value) => setDraft({ ...draft, product_type: value })} />
                                                        )}
                                                    </PlanField>
                                                    {draft.product_type === 'subscription_plan' && (
                                                        <div className="plan-field plan-field--wide">
                                                            <PlanCheck label={ar.plan_admin_unlimited} checked={draft.is_unlimited} onChange={(checked) => setDraft({ ...draft, is_unlimited: checked })} />
                                                        </div>
                                                    )}
                                                    {draft.product_type === 'subscription_plan' && !draft.is_unlimited && (
                                                        <PlanField label={ar.plan_admin_gb}>
                                                            {({ id }) => <input id={id} type="number" min="1" inputMode="numeric" required
                                                                                value={draft.data_allowance_gb} onChange={(e) => setDraft({ ...draft, data_allowance_gb: e.target.value })} />}
                                                        </PlanField>
                                                    )}
                                                </div>
                                                <div className="plan-form-actions">
                                                    <button className="btn btn-secondary btn-sm" type="submit"
                                                            disabled={busy || !draft.product_type || (draft.product_type === 'subscription_plan' && !draft.is_unlimited && !draft.data_allowance_gb)}>
                                                        {ar.plan_admin_classify}
                                                    </button>
                                                    <button className="btn btn-ghost btn-sm" type="button" onClick={() => setEditing(null)}>{ar.cancel}</button>
                                                </div>
                                            </form>
                                        ) : (
                                            <div className="plan-form-actions">
                                                <button type="button" className="btn btn-secondary btn-sm" disabled={busy}
                                                        onClick={() => { setDraft(draftOf(product)); setEditing(product.id); }}>
                                                    {ar.plan_products_classify}
                                                </button>
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </section>
    );
}
