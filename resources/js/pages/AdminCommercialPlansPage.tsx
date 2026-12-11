import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { CommercialCatalog, CommercialPlan, listCommercialCatalog } from '../api/commercialPlans';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { EmptyState } from '../components/EmptyState';
import { Icon } from '../components/Icon';
import { PlanCard } from '../components/plans/PlanCard';
import { PlanCreateForm } from '../components/plans/PlanCreateForm';
import { ProviderProductsPanel } from '../components/plans/ProviderProductsPanel';
import { text } from '../components/plans/planText';
import type { PlanAct } from '../components/plans/planAct';
import { ar } from '../i18n/ar';

type Filter = 'all' | CommercialPlan['status'];

const FILTERS: Filter[] = ['all', 'active', 'draft', 'disabled', 'archived'];

/** How long a success message stays. An error stays until it is dismissed. */
const SUCCESS_MS = 5000;

export function AdminCommercialPlansPage() {
    const navigate = useNavigate();
    const [catalog, setCatalog] = useState<CommercialCatalog | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [creating, setCreating] = useState(false);
    const [filter, setFilter] = useState<Filter>('all');
    const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);

    const load = useCallback(async () => {
        try {
            setCatalog(await listCommercialCatalog());
            setLoadError(null);
        } catch (err) {
            setLoadError(friendlyMessage(err, ar.generic_error));
        }
    }, []);
    useEffect(() => { void load(); }, [load]);

    useEffect(() => {
        if (notice?.tone !== 'success') return undefined;
        const timer = window.setTimeout(() => setNotice(null), SUCCESS_MS);

        return () => window.clearTimeout(timer);
    }, [notice]);

    /*
     * The outcome is reported in a fixed message at the foot of the screen,
     * not at the top of the page: the old page printed a refused price or
     * mapping above the create form, a screen or two away from the form that
     * was refused, so a failed write looked like a button that did nothing.
     */
    const act: PlanAct = async (operation, done) => {
        setBusy(true);
        setNotice(null);
        try {
            await operation();
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/plans' } } });
            } else {
                setNotice({ tone: 'error', text: friendlyMessage(err, ar.generic_error) });
            }
            setBusy(false);

            return false;
        }
        await load();
        setNotice({ tone: 'success', text: done });
        setBusy(false);

        return true;
    };

    const plans = catalog?.plans ?? [];
    const counted = (status: Filter) => (status === 'all' ? plans.length : plans.filter((plan) => plan.status === status).length);
    const shown = filter === 'all' ? plans : plans.filter((plan) => plan.status === filter);

    return (
        <AppShell>
            <div className="page-header">
                <div><h1>{ar.plan_admin_title}</h1><p className="sub">{ar.plan_admin_intro}</p></div>
                <div className="page-actions">
                    <button className="btn btn-secondary" type="button" onClick={() => void load()} disabled={busy}>{ar.plan_admin_refresh}</button>
                    {catalog !== null && !creating && (
                        <button className="btn" type="button" onClick={() => setCreating(true)}><Icon name="plus" size={16} />{ar.plan_admin_create}</button>
                    )}
                </div>
            </div>
            <div className="gold-rule" />

            <div className="plan-flag-note" role="note">
                <Icon name="alert" size={18} className="plan-flag-note__icon" />
                <div>
                    <strong>{ar.plan_admin_flag_title}</strong>
                    <p>{ar.plan_admin_flag_body}</p>
                </div>
            </div>

            {catalog !== null && loadError !== null && (
                <div className="alert alert-error plan-load-error" role="alert">
                    <span>{loadError}</span>
                    <button className="btn btn-secondary btn-sm" type="button" onClick={() => void load()}>{ar.plan_admin_retry}</button>
                </div>
            )}

            {creating && <PlanCreateForm busy={busy} act={act} onClose={() => setCreating(false)} allowDataBlocks={catalog?.dynamic_plans_enabled ?? false} />}

            {catalog === null ? (
                loadError === null
                    ? <div className="card plan-state" role="status">{ar.plan_admin_loading}</div>
                    : (
                        <div className="card">
                            <EmptyState icon="alert" title={ar.plan_admin_load_failed} body={loadError}
                                        action={<button className="btn btn-secondary" type="button" onClick={() => void load()}>{ar.plan_admin_retry}</button>} />
                        </div>
                    )
            ) : (
                <>
                    {plans.length === 0 ? (
                        <div className="card">
                            <EmptyState icon="database" title={ar.plan_admin_empty} body={ar.plan_admin_empty_body}
                                        action={creating ? undefined : <button className="btn" type="button" onClick={() => setCreating(true)}>{ar.plan_admin_create}</button>} />
                        </div>
                    ) : (
                        <section aria-label={ar.plan_admin_title}>
                            <div className="segmented plan-segmented" role="group" aria-label={ar.plan_admin_filter_label}>
                                {FILTERS.map((status) => (
                                    <button key={status} type="button" aria-pressed={filter === status}
                                            className={`segmented__item${filter === status ? ' is-active' : ''}`} onClick={() => setFilter(status)}>
                                        {status === 'all' ? ar.plan_admin_filter_all : text(`plan_status_${status}`)} ({counted(status)})
                                    </button>
                                ))}
                            </div>
                            {shown.length === 0 ? <p className="plan-empty-line">{ar.plan_admin_filter_empty}</p> : (
                                <div className="plan-list">
                                    {shown.map((plan) => (
                                        <PlanCard key={plan.id} plan={plan} providerProducts={catalog.provider_products} busy={busy} act={act} allowConfigCreation={catalog.dynamic_plans_enabled} />
                                    ))}
                                </div>
                            )}
                        </section>
                    )}
                    <ProviderProductsPanel products={catalog.provider_products} busy={busy} act={act} />
                </>
            )}

            <div className="plan-toast-region" aria-live="polite">
                {notice !== null && (
                    <div className={`plan-toast plan-toast--${notice.tone}`} role={notice.tone === 'error' ? 'alert' : undefined}>
                        <Icon name={notice.tone === 'error' ? 'alert' : 'check'} size={18} />
                        <span className="plan-toast__text">{notice.text}</span>
                        <button type="button" className="link-btn plan-toast__close" aria-label={ar.plan_admin_dismiss} onClick={() => setNotice(null)}>×</button>
                    </div>
                )}
            </div>
        </AppShell>
    );
}
