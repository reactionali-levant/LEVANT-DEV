import { FormEvent, useState } from 'react';
import {
    addCommercialPlanMapping, CommercialPlan, PlanMapping, ProviderProduct, removeCommercialPlanMapping,
} from '../../api/commercialPlans';
import { BLANK_MAPPING_FORM, isPlanReadOnly, mappableProducts, mappingPayload, type MappingForm } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { Select } from '../Select';
import { ConfirmAction } from './ConfirmAction';
import { PlanField } from './PlanFormControls';
import { fill, text } from './planText';
import type { PlanAct } from './planAct';

type Props = { plan: CommercialPlan; providerProducts: ProviderProduct[]; busy: boolean; act: PlanAct };

/** Which Starlink product this plan is, per request type and, optionally, per account. */
export function PlanMappingsPanel({ plan, providerProducts, busy, act }: Props) {
    const [form, setForm] = useState<MappingForm>(BLANK_MAPPING_FORM);
    const products = mappableProducts(plan, providerProducts);
    const blocks = plan.configuration_kind === 'data_blocks';
    const readOnly = isPlanReadOnly(plan);

    async function submit(event: FormEvent) {
        event.preventDefault();
        if (!form.provider_product_id) return;
        const saved = await act(() => addCommercialPlanMapping(plan.id, mappingPayload(form)), ar.plan_done_mapping_added);
        if (saved) setForm(BLANK_MAPPING_FORM);
    }

    return (
        <section className="plan-panel-section">
            <h3 className="plan-subtitle">{ar.plan_admin_mappings}</h3>
            {readOnly && <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_admin_archived_readonly} {ar.plan_mappings_archived_note}</p>}
            <p className="plan-section__hint">{blocks ? ar.plan_mappings_intro_blocks : ar.plan_mappings_intro_fixed}</p>
            {plan.mappings.length === 0 ? <p className="plan-empty-line">{ar.plan_mappings_none}</p> : (
                <ul className="plan-rows">
                    {plan.mappings.map((mapping) => (
                        <li key={mapping.id} className="plan-row">
                            <div className="plan-row__main">
                                <bdi dir="ltr" className="plan-code plan-code--wrap">{mapping.product?.product_id ?? '—'}</bdi>
                                <span className="plan-row__meta">
                                    <span className="badge badge-soft">{mapping.region_code}</span>
                                    <span>{ar.plan_admin_direction}: {text(`plan_direction_${mapping.direction}`)}</span>
                                    {mapping.account_constraint && <span>{ar.plan_admin_scope}: <bdi dir="ltr">{mapping.account_constraint}</bdi></span>}
                                </span>
                            </div>
                            {!readOnly && <div className="plan-row__actions">
                                <ConfirmAction
                                    tone="danger"
                                    label={ar.plan_admin_remove}
                                    message={fill(ar.plan_confirm_remove_mapping, { product: mapping.product?.product_id ?? '—' })}
                                    disabled={busy}
                                    onConfirm={() => act(() => removeCommercialPlanMapping(mapping.id), ar.plan_done_mapping_removed)}
                                />
                            </div>}
                        </li>
                    ))}
                </ul>
            )}

            {!readOnly && <form className="plan-subform" onSubmit={(event) => void submit(event)}>
                <h4 className="plan-subform__title">{ar.plan_mappings_add_title}</h4>
                {products.length === 0 ? <p className="plan-section__hint">{ar.plan_mappings_no_products}</p> : (
                    <>
                        <div className="plan-fields">
                            <PlanField label={ar.plan_admin_product} wide>
                                {({ id }) => (
                                    <Select
                                        id={id}
                                        className="sel--wrap"
                                        listClassName="sel__list--wrap"
                                        value={form.provider_product_id}
                                        placeholder={ar.plan_admin_select_product}
                                        options={products.map((product) => ({ value: String(product.id), label: `${product.product_id} — ${product.region_code}` }))}
                                        onChange={(value) => setForm({ ...form, provider_product_id: value })}
                                    />
                                )}
                            </PlanField>
                            <PlanField label={ar.plan_admin_direction}>
                                {({ id }) => (
                                    <Select
                                        id={id}
                                        value={form.direction}
                                        options={[
                                            { value: 'plan_change', label: ar.plan_direction_plan_change },
                                            { value: 'new_activation', label: ar.plan_direction_new_activation },
                                            { value: 'both', label: ar.plan_direction_both },
                                        ]}
                                        onChange={(value) => setForm({ ...form, direction: value as PlanMapping['direction'] })}
                                    />
                                )}
                            </PlanField>
                            <PlanField label={ar.plan_admin_scope} help={ar.plan_admin_scope_hint}>
                                {({ id, helpId }) => <input id={id} type="text" dir="ltr" className="plan-ltr" maxLength={128} aria-describedby={helpId}
                                                            value={form.account_constraint} onChange={(e) => setForm({ ...form, account_constraint: e.target.value })} />}
                            </PlanField>
                        </div>
                        <div className="plan-form-actions">
                            <button className="btn btn-secondary" type="submit" disabled={busy || !form.provider_product_id}>{ar.plan_admin_add_mapping}</button>
                        </div>
                    </>
                )}
            </form>}
        </section>
    );
}
