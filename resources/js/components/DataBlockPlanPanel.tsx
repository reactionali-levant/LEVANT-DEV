import { FormEvent, useRef, useState } from 'react';
import {
    CommercialPlan, createPlanConfiguration, ProviderProduct, removeBlockRule, setBlockRule,
} from '../api/commercialPlans';
import {
    BLANK_RULE_FORM, configurationBlocks, configurationTotals, isPlanReadOnly, ruleFormFrom, rulePayload, type RuleForm,
} from '../api/commercialPlanForm';
import { ar } from '../i18n/ar';
import { ConfigurationCard } from './plans/ConfigurationCard';
import { ConfirmAction } from './plans/ConfirmAction';
import { PlanField } from './plans/PlanFormControls';
import { fill, ltr } from './plans/planText';
import type { PlanAct } from './plans/planAct';
import { Select } from './Select';

type Props = {
    plan: CommercialPlan;
    providerProducts: ProviderProduct[];
    busy: boolean;
    act: PlanAct;
    /** When false, creating a NEW configuration is hidden (the feature is off).
     *  Existing configurations stay visible; the backend enforces the boundary. */
    allowConfigCreation: boolean;
};

/**
 * The block-size rules and the configurations of one data-block plan. Every
 * figure is a LEVANT selling price; the server prices and validates, this
 * only collects input and shows the server's preview. Prices per block and
 * the base price live with the plan's other prices («أسعار البيع»).
 */
export function DataBlockPlanPanel({ plan, providerProducts, busy, act, allowConfigCreation }: Props) {
    const details = plan.data_blocks;
    const [ruleForm, setRuleForm] = useState<RuleForm>(BLANK_RULE_FORM);
    const [quantities, setQuantities] = useState<Record<number, string>>({});
    const ruleSizeRef = useRef<HTMLInputElement>(null);

    if (details === null) return null;
    const archived = isPlanReadOnly(plan);
    const rules = details.block_rules;
    // A recurring block the server recognises from a real read, or one an
    // administrator classified: never a top-up or an unreviewed capture.
    const blockProducts = providerProducts.filter((product) => product.approved_data_block);
    const sizes = rules.map((rule) => rule.block_size_gb);
    // Over today's sizes only: a quantity typed for a size whose rule has since
    // gone is not sent, so it must not be counted either.
    const totals = configurationTotals(Object.fromEntries(sizes.map((size) => [size, quantities[size] ?? ''])));
    /*
     * Saving a size that already has a rule REPLACES it — its limits and its
     * Starlink product — with what the form holds (`setBlockRule`). A blank
     * form saved over «50 GB» to change its maximum unlinked its product; so
     * an existing size is edited from its own values, and typing one is
     * pointed out.
     */
    const existing = rules.find((rule) => String(rule.block_size_gb) === ruleForm.block_size_gb.trim());
    const replaces = existing !== undefined && JSON.stringify(ruleFormFrom(existing)) !== JSON.stringify({ ...ruleForm, block_size_gb: ruleForm.block_size_gb.trim() });

    async function submitRule(event: FormEvent) {
        event.preventDefault();
        const saved = await act(() => setBlockRule(plan.id, rulePayload(ruleForm)), ar.plan_done_rule_saved);
        if (saved) setRuleForm(BLANK_RULE_FORM);
    }

    async function submitConfiguration(event: FormEvent) {
        event.preventDefault();
        const saved = await act(() => createPlanConfiguration(plan.id, configurationBlocks(sizes, quantities)), ar.plan_done_configuration);
        if (saved) setQuantities({});
    }

    return (
        <>
            {archived && <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_admin_archived_readonly}</p>}

            <section className="plan-panel-section" aria-labelledby={`plan-${plan.id}-rules`}>
                <h3 id={`plan-${plan.id}-rules`} className="plan-subtitle">{ar.plan_blocks_rules}</h3>
                <p className="plan-section__hint">{archived ? ar.plan_blocks_rules_intro_readonly : ar.plan_blocks_rules_intro}</p>
                <p className="plan-fact">{fill(ar.plan_blocks_min_total_line, { count: details.min_total_blocks ?? '—' })}</p>
                {rules.length === 0 ? <p className="plan-empty-line">{ar.plan_blocks_rules_none}</p> : (
                    <ul className="plan-rows">
                        {rules.map((rule) => (
                            <li key={rule.id} className="plan-row">
                                <div className="plan-row__main">
                                    <strong><bdi dir="ltr">{rule.block_size_gb} GB</bdi></strong>
                                    <span className="plan-row__meta">
                                        <span>{fill(ar.plan_blocks_range, { min: rule.min_quantity, max: rule.max_quantity })}</span>
                                        <span>{ar.plan_blocks_product}: {rule.provider_product_id === null
                                            ? ar.plan_blocks_no_product
                                            : <bdi dir="ltr" className="plan-code plan-code--wrap">{providerProducts.find((product) => product.id === rule.provider_product_id)?.product_id ?? '—'}</bdi>}</span>
                                    </span>
                                </div>
                                {!archived && (
                                    <div className="plan-row__actions">
                                        <button type="button" className="btn btn-secondary btn-sm" disabled={busy}
                                                aria-label={fill(ar.plan_blocks_edit_rule_label, { size: ltr(`${rule.block_size_gb} GB`) })}
                                                onClick={() => { setRuleForm(ruleFormFrom(rule)); ruleSizeRef.current?.focus(); }}>
                                            {ar.plan_blocks_edit_rule}
                                        </button>
                                        <ConfirmAction
                                            tone="danger"
                                            label={ar.plan_blocks_remove_rule}
                                            message={fill(ar.plan_confirm_remove_rule, { size: ltr(`${rule.block_size_gb} GB`) })}
                                            disabled={busy}
                                            onConfirm={() => act(() => removeBlockRule(rule.id), ar.plan_done_rule_removed)}
                                        />
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {!archived && (
                    <form className="plan-subform" onSubmit={(event) => void submitRule(event)}>
                        <h4 className="plan-subform__title">{ar.plan_blocks_rule_add_title}</h4>
                        <div className="plan-fields plan-fields--compact">
                            <PlanField label={ar.plan_blocks_size}>
                                {({ id }) => <input ref={ruleSizeRef} id={id} type="number" required min="1" inputMode="numeric" value={ruleForm.block_size_gb}
                                                    onChange={(e) => setRuleForm({ ...ruleForm, block_size_gb: e.target.value })} />}
                            </PlanField>
                            <PlanField label={ar.plan_blocks_min}>
                                {({ id }) => <input id={id} type="number" min="0" inputMode="numeric" value={ruleForm.min_quantity}
                                                    onChange={(e) => setRuleForm({ ...ruleForm, min_quantity: e.target.value })} />}
                            </PlanField>
                            <PlanField label={ar.plan_blocks_max}>
                                {({ id }) => <input id={id} type="number" required min="1" inputMode="numeric" value={ruleForm.max_quantity}
                                                    onChange={(e) => setRuleForm({ ...ruleForm, max_quantity: e.target.value })} />}
                            </PlanField>
                            <PlanField label={ar.plan_blocks_product} wide>
                                {({ id }) => (
                                    <Select
                                        id={id}
                                        className="sel--wrap"
                                        listClassName="sel__list--wrap"
                                        value={ruleForm.provider_product_id}
                                        placeholder={ar.plan_blocks_no_product}
                                        options={blockProducts.map((product) => ({ value: String(product.id), label: `${product.product_id} — ${product.region_code}` }))}
                                        onChange={(value) => setRuleForm({ ...ruleForm, provider_product_id: value })}
                                    />
                                )}
                            </PlanField>
                        </div>
                        {replaces && <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_blocks_rule_replaces}</p>}
                        <div className="plan-form-actions"><button className="btn btn-secondary" type="submit" disabled={busy}>{ar.plan_blocks_save_rule}</button></div>
                    </form>
                )}
            </section>

            <section className="plan-panel-section" aria-labelledby={`plan-${plan.id}-configurations`}>
                <h3 id={`plan-${plan.id}-configurations`} className="plan-subtitle">{ar.plan_blocks_configurations}</h3>
                <p className="plan-section__hint">{ar.plan_blocks_configurations_intro}</p>
                <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_blocks_change_gated}</p>
                {details.configurations.length === 0 ? <p className="plan-empty-line">{ar.plan_blocks_none_yet}</p> : (
                    <div className="plan-configs">
                        {details.configurations.map((configuration) => (
                            <ConfigurationCard key={configuration.id} configuration={configuration} method={details.pricing_method}
                                               archived={archived} busy={busy} act={act} />
                        ))}
                    </div>
                )}
                {/* Creating a new configuration is hidden while the data-block
                    feature is disabled (its default). Existing configurations
                    stay visible above; the backend refuses creation regardless. */}
                {!archived && !allowConfigCreation && (
                    <p className="plan-section__hint">{ar.plan_blocks_creation_disabled}</p>
                )}
                {!archived && allowConfigCreation && (rules.length === 0 ? <p className="plan-section__hint">{ar.plan_blocks_rules_first}</p> : (
                    <form className="plan-subform" onSubmit={(event) => void submitConfiguration(event)}>
                        <h4 className="plan-subform__title">{ar.plan_blocks_new_configuration}</h4>
                        <div className="plan-fields plan-fields--compact">
                            {rules.map((rule) => (
                                <PlanField key={rule.id} label={fill(ar.plan_blocks_quantity_of, { size: ltr(`${rule.block_size_gb} GB`) })}
                                           help={fill(ar.plan_blocks_range, { min: rule.min_quantity, max: rule.max_quantity })}>
                                    {({ id, helpId }) => <input id={id} type="number" min="0" inputMode="numeric" aria-describedby={helpId} placeholder="0"
                                                                value={quantities[rule.block_size_gb] ?? ''}
                                                                onChange={(e) => setQuantities((old) => ({ ...old, [rule.block_size_gb]: e.target.value }))} />}
                                </PlanField>
                            ))}
                        </div>
                        <p className="plan-fact" aria-live="polite">{fill(ar.plan_blocks_totals, { blocks: totals.blocks, gb: ltr(`${totals.gb} GB`) })}</p>
                        <div className="plan-form-actions"><button className="btn btn-secondary" type="submit" disabled={busy}>{ar.plan_blocks_create_configuration}</button></div>
                    </form>
                ))}
            </section>
        </>
    );
}
