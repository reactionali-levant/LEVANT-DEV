import { ReactNode } from 'react';
import { CommercialPlan, PlanReadMap } from '../../api/commercialPlans';
import { formatMinor } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { fill, text } from './planText';

const STATE_TONE: Record<PlanReadMap['state'], string> = {
    active: 'badge-ok', duplicate_signature: 'badge-warn', signature_unreadable: 'badge-warn',
    inactive: 'badge-soft', price_needs_update: 'badge-warn', target_not_bindable: 'badge-warn',
};

/**
 * The card's one-line answer, for a fixed plan. Recognition (the reviewed read
 * signatures a sync binds by) and the legacy write mapping are different
 * facts; one badge read the legacy mapping alone until 2026-11-12, so a
 * Priority plan the sync binds every day was flagged «غير مربوطة». A
 * duplicate is named first: the sync binds no line on it, whatever else the
 * plan carries.
 */
export function syncRecognitionSummary(plan: CommercialPlan): ReactNode {
    const { active_count: active, needs_update_count: stale, duplicate_count: duplicates } = plan.sync_recognition;

    return (
        <>
            {duplicates > 0
                ? <span className="plan-card__warn">{fill(ar.plan_sync_summary_duplicate, { count: duplicates })}</span>
                : stale > 0
                    ? <span className="plan-card__warn">{fill(ar.plan_sync_summary_needs_update, { count: stale })}</span>
                    : active > 0
                        ? <span>{fill(ar.plan_sync_summary_active, { count: active })}</span>
                        : <span className="plan-card__warn">{ar.plan_sync_summary_none}</span>}
            <span>{text(`plan_legacy_mapping_${plan.sync_recognition.legacy_write_mapping}`)}</span>
        </>
    );
}

function blockLine(block: PlanReadMap['blocks'][number]): string {
    const size = block.unit_bytes ? ` (${Math.round(block.unit_bytes / 1e9)} GB)` : '';
    return `${block.units} × ${block.product_id}${size}`;
}

/** Read-only: approving or re-pointing a signature stays the CLI's. */
export function PlanSyncRecognitionPanel({ plan }: { plan: CommercialPlan }) {
    const { read_maps: rows } = plan.sync_recognition;

    return (
        <section className="plan-panel-section">
            <h3 className="plan-subtitle">{ar.plan_sync_title}</h3>
            <p className="plan-section__hint">{ar.plan_sync_intro}</p>
            {rows.length === 0 ? <p className="plan-empty-line">{ar.plan_sync_none}</p> : (
                <ul className="plan-rows">
                    {rows.map((row) => (
                        <li key={row.id} className="plan-row">
                            <div className="plan-row__main">
                                <bdi dir="ltr" className="plan-code plan-code--wrap">{row.base_product_id}</bdi>
                                <span className="plan-row__meta">
                                    <span className={`badge ${STATE_TONE[row.state]}`}>{text(`plan_sync_state_${row.state}`)}</span>
                                    {row.blocks.length > 0 && <span>{ar.plan_sync_blocks}: <bdi dir="ltr">{row.blocks.map(blockLine).join(' + ')}</bdi></span>}
                                    <span>
                                        {ar.plan_sync_pinned_price}: <bdi dir="ltr">{row.price_sell_minor === null ? '—' : `${formatMinor(row.price_sell_minor, 2)} ${row.approved_currency}`}</bdi>
                                    </span>
                                </span>
                                {row.state === 'duplicate_signature' && (
                                    <p className="plan-section__hint">{fill(ar.plan_sync_duplicate_hint, { ids: row.duplicate_of.map((id) => `#${id}`).join('، ') })}</p>
                                )}
                                {row.state === 'signature_unreadable' && <p className="plan-section__hint">{ar.plan_sync_unreadable_hint}</p>}
                                {row.state === 'price_needs_update' && <p className="plan-section__hint">{ar.plan_sync_needs_update_hint}</p>}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
