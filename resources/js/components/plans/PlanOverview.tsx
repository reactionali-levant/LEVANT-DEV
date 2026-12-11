import { FormEvent, useState } from 'react';
import { CommercialPlan, updateCommercialPlan } from '../../api/commercialPlans';
import { isPlanFormDirty, isPlanReadOnly, planFormFrom, updatePlanPayload } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { PlanFormSections } from './PlanFormSections';
import { PlanLifecycle } from './PlanLifecycle';
import type { PlanAct } from './planAct';

type Props = { plan: CommercialPlan; busy: boolean; act: PlanAct };

/**
 * A plan's settings and its status. The form starts from the plan as the
 * server holds it — the parent re-mounts it when those fields change — so a
 * save sends what is on screen and nothing nobody edited.
 */
export function PlanOverview({ plan, busy, act }: Props) {
    const [form, setForm] = useState(() => planFormFrom(plan));
    const archived = isPlanReadOnly(plan);
    const dirty = isPlanFormDirty(plan, form);

    async function submit(event: FormEvent) {
        event.preventDefault();
        await act(() => updateCommercialPlan(plan.id, updatePlanPayload(form)), ar.plan_done_saved);
    }

    return (
        <>
            {archived && <p className="alert alert-warn plan-inline-alert" role="note">{ar.plan_admin_archived_readonly}</p>}
            <form className="plan-overview" onSubmit={(event) => void submit(event)}>
                <PlanFormSections
                    form={form}
                    onChange={setForm}
                    mode="edit"
                    savedPricingMethod={plan.data_blocks?.pricing_method}
                    disabled={busy || archived}
                />
                {!archived && (
                    <div className="plan-form-actions">
                        <button className="btn" type="submit" disabled={busy || !dirty}>{ar.plan_admin_save_changes}</button>
                        {dirty && <button className="btn btn-ghost" type="button" onClick={() => setForm(planFormFrom(plan))}>{ar.plan_admin_discard_changes}</button>}
                    </div>
                )}
            </form>
            <PlanLifecycle plan={plan} busy={busy} act={act} />
        </>
    );
}
