import { FormEvent, useState } from 'react';
import { createCommercialPlan } from '../../api/commercialPlans';
import { BLANK_PLAN_FORM, createPlanPayload } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { PlanFormSections } from './PlanFormSections';
import type { PlanAct } from './planAct';

type Props = {
    busy: boolean;
    act: PlanAct;
    onClose: () => void;
    /** When false, the data-block kind is not offered (the feature is disabled). */
    allowDataBlocks: boolean;
};

/** A new plan, always created as a draft (the server's rule): nothing is published from here. */
export function PlanCreateForm({ busy, act, onClose, allowDataBlocks }: Props) {
    const [form, setForm] = useState(BLANK_PLAN_FORM);

    async function submit(event: FormEvent) {
        event.preventDefault();
        if (await act(() => createCommercialPlan(createPlanPayload(form)), ar.plan_done_created)) {
            setForm(BLANK_PLAN_FORM);
            onClose();
        }
    }

    return (
        <form className="card plan-create" onSubmit={(event) => void submit(event)} aria-labelledby="plan-create-title">
            <h2 id="plan-create-title">{ar.plan_admin_create_title}</h2>
            <p className="desc">{ar.plan_admin_create_intro}</p>
            <PlanFormSections form={form} onChange={setForm} mode="create" allowDataBlocks={allowDataBlocks} disabled={busy} />
            <div className="plan-form-actions">
                <button className="btn" type="submit" disabled={busy}>{ar.plan_admin_create_submit}</button>
                <button className="btn btn-ghost" type="button" onClick={onClose}>{ar.cancel}</button>
            </div>
        </form>
    );
}
