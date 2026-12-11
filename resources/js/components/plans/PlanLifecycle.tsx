import { CommercialPlan, transitionCommercialPlan } from '../../api/commercialPlans';
import { isPlanReadOnly } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { ConfirmAction } from './ConfirmAction';
import { fill } from './planText';
import type { PlanAct } from './planAct';

type Props = { plan: CommercialPlan; busy: boolean; act: PlanAct };

const STATE: Record<CommercialPlan['status'], string> = {
    draft: ar.plan_lifecycle_draft,
    active: ar.plan_lifecycle_active,
    disabled: ar.plan_lifecycle_disabled,
    archived: ar.plan_lifecycle_archived,
};

/**
 * The plan's catalog status, apart from the settings form.
 *
 * Activate, disable and archive used to sit in a row under «حفظ» as three
 * full-width buttons, archive among them. Each now asks first and names the
 * plan; activation also says what it does NOT do — it does not turn on
 * dynamic plans, which is a server setting this page never touches.
 */
export function PlanLifecycle({ plan, busy, act }: Props) {
    const transition = (action: 'activate' | 'disable' | 'archive') => act(() => transitionCommercialPlan(plan.id, action), ar.plan_done_status);
    const name = { name: plan.name_ar };

    return (
        <section className="plan-lifecycle" aria-labelledby={`plan-${plan.id}-lifecycle`}>
            <h3 id={`plan-${plan.id}-lifecycle`} className="plan-subtitle">{ar.plan_lifecycle_title}</h3>
            <p className="plan-lifecycle__state">{STATE[plan.status]}</p>
            {!isPlanReadOnly(plan) && (
                <div className="plan-lifecycle__actions">
                    {plan.status !== 'active' && (
                        <ConfirmAction
                            tone="primary"
                            label={plan.status === 'disabled' ? ar.plan_admin_reactivate : ar.plan_admin_activate}
                            message={fill(ar.plan_confirm_activate, name)}
                            disabled={busy}
                            onConfirm={() => transition('activate')}
                        />
                    )}
                    {plan.status === 'active' && (
                        <ConfirmAction tone="neutral" label={ar.plan_admin_disable} message={fill(ar.plan_confirm_disable, name)}
                                       disabled={busy} onConfirm={() => transition('disable')} />
                    )}
                    <ConfirmAction tone="danger" label={ar.plan_admin_archive} message={fill(ar.plan_admin_archive_confirm, name)}
                                   disabled={busy} onConfirm={() => transition('archive')} />
                </div>
            )}
        </section>
    );
}
