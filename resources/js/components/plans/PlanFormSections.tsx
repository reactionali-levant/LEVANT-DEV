import type { PlanForm, PlanKind, PricingMethod } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { PlanCheck, PlanChoices, PlanField } from './PlanFormControls';

type Props = {
    form: PlanForm;
    onChange: (form: PlanForm) => void;
    /** Creating chooses the key and the kind; editing shows them, because neither ever changes. */
    mode: 'create' | 'edit';
    /** The method the plan is saved with, to warn when an edit would change it. */
    savedPricingMethod?: PricingMethod;
    /** When false, the data-block kind is not offered (the feature is disabled). */
    allowDataBlocks?: boolean;
    disabled?: boolean;
};

/**
 * One plan's settings in three sections — who it is, what it sells and how it
 * is priced, and where it is offered — shared by the create form and a plan's
 * overview so the two cannot drift. Only the fields of the plan's kind are
 * shown: a data-block plan has no allowance of its own, and a fixed plan has
 * no pricing method.
 */
export function PlanFormSections({ form, onChange, mode, savedPricingMethod, allowDataBlocks = true, disabled = false }: Props) {
    const set = <K extends keyof PlanForm>(key: K, value: PlanForm[K]) => onChange({ ...form, [key]: value });
    const blocks = form.configuration_kind === 'data_blocks';
    const kindTitle = blocks ? ar.plan_kind_data_blocks : ar.plan_kind_fixed;

    return (
        <>
            <fieldset className="plan-section" disabled={disabled}>
                <legend className="plan-section__title">{ar.plan_section_identity}</legend>
                <p className="plan-section__hint">{ar.plan_section_identity_hint}</p>
                <div className="plan-fields">
                    <PlanField label={ar.plan_admin_name}>
                        {({ id }) => <input id={id} type="text" required maxLength={120} value={form.name_ar} onChange={(e) => set('name_ar', e.target.value)} />}
                    </PlanField>
                    {mode === 'create' ? (
                        <PlanField label={ar.plan_admin_key} help={ar.plan_admin_key_hint}>
                            {({ id, helpId }) => (
                                <input
                                    id={id}
                                    type="text"
                                    dir="ltr"
                                    className="plan-ltr"
                                    required
                                    maxLength={64}
                                    pattern="[a-z0-9][a-z0-9\-]{0,63}"
                                    aria-describedby={helpId}
                                    value={form.key}
                                    onChange={(e) => set('key', e.target.value.toLowerCase())}
                                />
                            )}
                        </PlanField>
                    ) : (
                        <div className="plan-readonly">
                            <span className="plan-readonly__label">{ar.plan_admin_key} · {ar.plan_admin_kind}</span>
                            <span><bdi dir="ltr" className="plan-code">{form.key}</bdi> · {kindTitle}</span>
                            <span className="field-help">{ar.plan_admin_kind_locked}</span>
                        </div>
                    )}
                    <PlanField label={ar.plan_admin_description} wide>
                        {({ id }) => <textarea id={id} rows={2} maxLength={1000} value={form.description} onChange={(e) => set('description', e.target.value)} />}
                    </PlanField>
                </div>
                {/* The kind chooser appears only when data-block plans are
                    enabled. Disabled (the default), every new plan is fixed and
                    the choice is not offered — the form keeps its 'fixed'
                    default. */}
                {mode === 'create' && allowDataBlocks && (
                    <PlanChoices<PlanKind>
                        legend={ar.plan_admin_kind}
                        value={form.configuration_kind}
                        options={[
                            { value: 'fixed', title: ar.plan_kind_fixed, hint: ar.plan_kind_fixed_hint },
                            { value: 'data_blocks', title: ar.plan_kind_data_blocks, hint: ar.plan_kind_data_blocks_hint },
                        ]}
                        onChange={(kind) => set('configuration_kind', kind)}
                    />
                )}
            </fieldset>

            <fieldset className="plan-section" disabled={disabled}>
                <legend className="plan-section__title">{ar.plan_section_pricing}</legend>
                <p className="plan-section__hint">{blocks ? ar.plan_section_pricing_hint_blocks : ar.plan_section_pricing_hint_fixed}</p>
                {blocks ? (
                    <>
                        <PlanChoices<PricingMethod>
                            legend={ar.plan_admin_pricing_method}
                            value={form.pricing_method}
                            options={[
                                { value: 'component', title: ar.plan_pricing_component, hint: ar.plan_pricing_component_hint },
                                { value: 'fixed', title: ar.plan_pricing_fixed, hint: ar.plan_pricing_fixed_hint },
                            ]}
                            onChange={(method) => set('pricing_method', method)}
                        />
                        {savedPricingMethod !== undefined && savedPricingMethod !== form.pricing_method && (
                            <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_pricing_change_warning}</p>
                        )}
                        <div className="plan-fields">
                            <PlanField label={ar.plan_admin_min_total_blocks} help={ar.plan_admin_min_total_blocks_hint}>
                                {({ id, helpId }) => (
                                    <input id={id} type="number" min="1" max="10000" required inputMode="numeric" aria-describedby={helpId}
                                           value={form.min_total_blocks} onChange={(e) => set('min_total_blocks', e.target.value)} />
                                )}
                            </PlanField>
                        </div>
                    </>
                ) : (
                    <>
                        <PlanCheck label={ar.plan_admin_unlimited} checked={form.is_unlimited} onChange={(checked) => set('is_unlimited', checked)} />
                        {!form.is_unlimited && (
                            <div className="plan-fields">
                                <PlanField label={ar.plan_admin_gb}>
                                    {({ id }) => (
                                        <input id={id} type="number" min="1" inputMode="numeric" required
                                               value={form.data_allowance_gb} onChange={(e) => set('data_allowance_gb', e.target.value)} />
                                    )}
                                </PlanField>
                            </div>
                        )}
                    </>
                )}
            </fieldset>

            <fieldset className="plan-section" disabled={disabled}>
                <legend className="plan-section__title">{ar.plan_section_availability}</legend>
                <p className="plan-section__hint">{ar.plan_admin_change_hidden_note}</p>
                <div className="plan-check-groups">
                    <div className="plan-check-group" role="group" aria-label={ar.plan_admin_visibility_group}>
                        <span className="plan-check-group__title">{ar.plan_admin_visibility_group}</span>
                        <PlanCheck label={ar.plan_admin_activation} checked={form.visible_in_new_activation} onChange={(v) => set('visible_in_new_activation', v)} />
                        <PlanCheck label={ar.plan_admin_change} checked={form.visible_in_plan_change} onChange={(v) => set('visible_in_plan_change', v)} />
                    </div>
                    <div className="plan-check-group" role="group" aria-label={ar.plan_admin_timing_group}>
                        <span className="plan-check-group__title">{ar.plan_admin_timing_group}</span>
                        <PlanCheck label={ar.plan_admin_timing_immediate} checked={form.plan_change_immediate_enabled} onChange={(v) => set('plan_change_immediate_enabled', v)} />
                        <PlanCheck label={ar.plan_admin_timing_next_cycle} checked={form.plan_change_next_cycle_enabled} onChange={(v) => set('plan_change_next_cycle_enabled', v)} />
                    </div>
                </div>
                {/* Set at creation only, as before: an edit sends exactly what the old page's edit sent. */}
                {mode === 'create' && (
                    <div className="plan-fields">
                        <PlanField label={ar.plan_admin_order} help={ar.plan_admin_order_hint}>
                            {({ id, helpId }) => (
                                <input id={id} type="number" min="0" max="100000" required inputMode="numeric" aria-describedby={helpId}
                                       value={form.sort_order} onChange={(e) => set('sort_order', e.target.value)} />
                            )}
                        </PlanField>
                    </div>
                )}
            </fieldset>
        </>
    );
}
