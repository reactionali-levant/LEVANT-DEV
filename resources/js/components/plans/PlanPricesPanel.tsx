import { FormEvent, useState } from 'react';
import { addBlockPrice, addCommercialPlanPrice, CommercialPlan } from '../../api/commercialPlans';
import {
    BLANK_PRICE_FORM, BLANK_UNIT_PRICE_FORM, currentPrice, formatMinor, isPlanReadOnly, pricePayload, unitPricePayload,
} from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { Select } from '../Select';
import { PlanField } from './PlanFormControls';
import { cycleLabel, localDay, ltr } from './planText';
import type { PlanAct } from './planAct';

type Props = { plan: CommercialPlan; busy: boolean; act: PlanAct };

/**
 * LEVANT's selling prices for one plan — never a Starlink reference price.
 *
 * What is shown depends on how the plan sells: a fixed plan has one monthly
 * price; a component-priced data-block plan has a base price and a price per
 * block, which the formula adds up; a fixed-priced data-block plan uses
 * neither, and its prices live on each configuration instead. Its base price
 * can still be set, as before — ready for a change of method — and says so.
 */
export function PlanPricesPanel({ plan, busy, act }: Props) {
    const [priceForm, setPriceForm] = useState(BLANK_PRICE_FORM);
    const [unitForm, setUnitForm] = useState(BLANK_UNIT_PRICE_FORM);
    const blocks = plan.data_blocks;
    const component = blocks?.pricing_method === 'component';
    const sizes = blocks?.block_rules.map((rule) => rule.block_size_gb) ?? [];
    const now = currentPrice(plan.prices);
    const readOnly = isPlanReadOnly(plan);
    const readOnlyNote = readOnly && <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_admin_archived_readonly}</p>;

    async function submitPrice(event: FormEvent) {
        event.preventDefault();
        if (!priceForm.sell_price.trim()) return;
        const saved = await act(() => addCommercialPlanPrice(plan.id, pricePayload(priceForm)), ar.plan_done_price);
        if (saved) setPriceForm(BLANK_PRICE_FORM);
    }

    async function submitUnit(event: FormEvent) {
        event.preventDefault();
        if (!unitForm.block_size_gb || !unitForm.unit_sell_price.trim()) return;
        const saved = await act(() => addBlockPrice(plan.id, unitPricePayload(unitForm)), ar.plan_done_price);
        if (saved) setUnitForm(BLANK_UNIT_PRICE_FORM);
    }

    const history = (
        <div className="admin-table-wrap plan-table-wrap">
            <table className="admin-table plan-table">
                <thead><tr>
                    <th scope="col">{ar.plan_admin_sell}</th><th scope="col">{ar.plan_admin_supplier}</th><th scope="col">{ar.plan_admin_cost}</th>
                    <th scope="col">{ar.plan_admin_period}</th><th scope="col">{ar.plan_admin_validity}</th>
                </tr></thead>
                <tbody>
                    {plan.prices.length === 0 && <tr><td colSpan={5} className="plan-table__empty">{ar.plan_prices_none}</td></tr>}
                    {plan.prices.map((price) => (
                        <tr key={price.id} className={price === now ? 'is-current' : undefined}>
                            <td><bdi dir="ltr" className="plan-amount">{formatMinor(price.sell_price_minor, price.minor_unit_exponent)} {price.currency}</bdi></td>
                            <td><bdi dir="ltr">{price.supplier_price_minor === null ? '—' : `${formatMinor(price.supplier_price_minor, price.minor_unit_exponent)} ${price.currency}`}</bdi></td>
                            <td><bdi dir="ltr">{price.cost_minor === null ? '—' : `${formatMinor(price.cost_minor, price.minor_unit_exponent)} ${price.currency}`}</bdi></td>
                            <td>{cycleLabel(price.billing_cycle)}</td>
                            <td>{localDay(price.effective_from)} – {price.effective_to ? localDay(price.effective_to) : ar.plan_admin_current}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );

    const priceFormView = (
        <form className="plan-subform" onSubmit={(event) => void submitPrice(event)}>
            <h4 className="plan-subform__title">{ar.plan_prices_add_title}</h4>
            <div className="plan-fields plan-fields--compact">
                <PlanField label={ar.plan_admin_sell}>
                    {({ id }) => <input id={id} type="text" dir="ltr" className="plan-ltr" required inputMode="decimal" placeholder={ar.plan_amount_placeholder}
                                        value={priceForm.sell_price} onChange={(e) => setPriceForm({ ...priceForm, sell_price: e.target.value })} />}
                </PlanField>
                <PlanField label={ar.plan_admin_supplier} help={ar.plan_prices_supplier_hint}>
                    {({ id, helpId }) => <input id={id} type="text" dir="ltr" className="plan-ltr" inputMode="decimal" placeholder={ar.plan_amount_placeholder} aria-describedby={helpId}
                                                value={priceForm.supplier_price} onChange={(e) => setPriceForm({ ...priceForm, supplier_price: e.target.value })} />}
                </PlanField>
                <PlanField label={ar.plan_admin_currency}>
                    {({ id }) => <input id={id} type="text" dir="ltr" className="plan-ltr" required maxLength={3}
                                        value={priceForm.currency} onChange={(e) => setPriceForm({ ...priceForm, currency: e.target.value.toUpperCase() })} />}
                </PlanField>
                <PlanField label={ar.plan_admin_cost} help={ar.plan_prices_cost_hint}>
                    {({ id, helpId }) => <input id={id} type="text" dir="ltr" className="plan-ltr" inputMode="decimal" placeholder={ar.plan_amount_placeholder} aria-describedby={helpId}
                                                value={priceForm.cost} onChange={(e) => setPriceForm({ ...priceForm, cost: e.target.value })} />}
                </PlanField>
                <PlanField label={ar.plan_admin_cycle} help={ar.plan_admin_cycle_hint}>
                    {({ id, helpId }) => <input id={id} type="text" dir="ltr" className="plan-ltr" maxLength={16} aria-describedby={helpId}
                                                value={priceForm.billing_cycle} onChange={(e) => setPriceForm({ ...priceForm, billing_cycle: e.target.value })} />}
                </PlanField>
            </div>
            <div className="plan-form-actions"><button className="btn btn-secondary" type="submit" disabled={busy}>{ar.plan_admin_add_price}</button></div>
        </form>
    );

    if (blocks === null) {
        return (
            <section className="plan-panel-section">
                <h3 className="plan-subtitle">{ar.plan_admin_prices}</h3>
                {readOnlyNote}
                <p className="plan-section__hint">{ar.plan_prices_levant_only} {ar.plan_prices_fixed_intro}</p>
                {history}
                {!readOnly && priceFormView}
            </section>
        );
    }

    return (
        <>
            {readOnlyNote}
            {component ? (
                <div className="plan-formula" role="note">
                    <strong>{ar.plan_prices_formula_title}</strong>
                    <span>{ar.plan_prices_formula_body}</span>
                    <span>{ar.plan_prices_levant_only}</span>
                </div>
            ) : <p className="alert plan-inline-alert plan-note" role="note">{ar.plan_prices_levant_only} {ar.plan_prices_fixed_method_note}</p>}

            <section className="plan-panel-section">
                <h3 className="plan-subtitle">{ar.plan_admin_base_prices}</h3>
                <p className="plan-section__hint">{component ? ar.plan_prices_base_intro : ar.plan_prices_base_unused}</p>
                {history}
                {!readOnly && priceFormView}
            </section>

            {(component || blocks.block_prices.length > 0) && (
                <section className="plan-panel-section">
                    <h3 className="plan-subtitle">{ar.plan_blocks_unit_prices}</h3>
                    {component && <p className="plan-section__hint">{ar.plan_blocks_unit_prices_hint}</p>}
                    <div className="admin-table-wrap plan-table-wrap">
                        <table className="admin-table plan-table">
                            <thead><tr>
                                <th scope="col">{ar.plan_blocks_size}</th><th scope="col">{ar.plan_blocks_unit_price}</th><th scope="col">{ar.plan_admin_validity}</th>
                            </tr></thead>
                            <tbody>
                                {blocks.block_prices.length === 0 && <tr><td colSpan={3} className="plan-table__empty">{ar.plan_blocks_unit_prices_none}</td></tr>}
                                {blocks.block_prices.map((price) => (
                                    <tr key={price.id}>
                                        <td><bdi dir="ltr">{price.block_size_gb} GB</bdi></td>
                                        <td><bdi dir="ltr" className="plan-amount">{formatMinor(price.unit_sell_price_minor, price.minor_unit_exponent)} {price.currency}</bdi></td>
                                        <td>{localDay(price.effective_from)} – {price.effective_to ? localDay(price.effective_to) : ar.plan_admin_current}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {component && !readOnly && (sizes.length === 0 ? <p className="plan-section__hint">{ar.plan_blocks_unit_prices_need_rules}</p> : (
                        <form className="plan-subform" onSubmit={(event) => void submitUnit(event)}>
                            <h4 className="plan-subform__title">{ar.plan_blocks_add_unit_price}</h4>
                            <div className="plan-fields plan-fields--compact">
                                <PlanField label={ar.plan_blocks_size}>
                                    {({ id }) => <Select id={id} value={unitForm.block_size_gb} placeholder="—"
                                                         options={sizes.map((size) => ({ value: String(size), label: ltr(`${size} GB`) }))}
                                                         onChange={(value) => setUnitForm({ ...unitForm, block_size_gb: value })} />}
                                </PlanField>
                                <PlanField label={ar.plan_blocks_unit_price}>
                                    {({ id }) => <input id={id} type="text" dir="ltr" className="plan-ltr" required inputMode="decimal" placeholder={ar.plan_amount_placeholder}
                                                        value={unitForm.unit_sell_price} onChange={(e) => setUnitForm({ ...unitForm, unit_sell_price: e.target.value })} />}
                                </PlanField>
                                <PlanField label={ar.plan_admin_currency}>
                                    {({ id }) => <input id={id} type="text" dir="ltr" className="plan-ltr" required maxLength={3}
                                                        value={unitForm.currency} onChange={(e) => setUnitForm({ ...unitForm, currency: e.target.value.toUpperCase() })} />}
                                </PlanField>
                            </div>
                            <div className="plan-form-actions"><button className="btn btn-secondary" type="submit" disabled={busy || !unitForm.block_size_gb}>{ar.plan_blocks_add_unit_price}</button></div>
                        </form>
                    ))}
                </section>
            )}
        </>
    );
}
