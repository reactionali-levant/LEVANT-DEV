import { FormEvent, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { adminGetActivationOperation, adminRecoverActivation, ActivationOperationDetail } from '../api/intake';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { HierarchyTrail } from '../components/HierarchyTrail';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const REASON_LABELS: Record<string, string> = {
    email_used: ar.activation_reason_email_used,
    already_activated: ar.activation_reason_already_activated,
    invalid_serial: ar.activation_reason_invalid_serial,
    other: ar.activation_reason_other,
};

function reasonLabel(code: string | null): string {
    return code === null ? '—' : (REASON_LABELS[code] ?? code);
}

const NOTICE_KIND_LABELS: Record<string, string> = {
    rollover_replaced: ar.activation_notice_kind_rollover_replaced,
    rollover_waiting: ar.activation_notice_kind_rollover_waiting,
    known_serial_hold: ar.activation_notice_kind_known_serial_hold,
};

function noticeKindLabel(kind: string): string {
    return NOTICE_KIND_LABELS[kind] ?? kind;
}

export function AdminIntakeActivationDetailPage() {
    const id = Number(useParams().id);
    const navigate = useNavigate();
    const [detail, setDetail] = useState<ActivationOperationDetail | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [reconcileTarget, setReconcileTarget] = useState<{ id: number; kind: 'delivery' | 'completion'; chatId: string; topicId: number | null } | null>(null);
    const [decision, setDecision] = useState('confirmed_delivered');
    const [note, setNote] = useState('');
    const [messageId, setMessageId] = useState('');

    async function load() {
        try { setDetail(await adminGetActivationOperation(id)); setError(null); }
        catch (err) { setError(friendlyMessage(err, ar.generic_error)); }
    }
    useEffect(() => { if (Number.isInteger(id) && id > 0) void load(); }, [id]);

    async function action(path: string) {
        setBusy(true); setError(null);
        try { await adminRecoverActivation(id, path); await load(); }
        catch (err) { setError(friendlyMessage(err, ar.activation_recovery_conflict)); }
        finally { setBusy(false); }
    }

    async function reconcile(e: FormEvent) {
        e.preventDefault();
        if (!reconcileTarget) return;
        setBusy(true); setError(null);
        try {
            await adminRecoverActivation(id, `${reconcileTarget.kind === 'delivery' ? 'deliveries' : 'completion'}/${reconcileTarget.id}/reconcile`, {
                decision, evidence_note: note, telegram_chat_id: reconcileTarget.chatId,
                telegram_topic_id: reconcileTarget.topicId,
                telegram_message_id: decision === 'confirmed_delivered' && messageId ? Number(messageId) : null,
            });
            setReconcileTarget(null); setNote(''); setMessageId(''); await load();
        } catch (err) { setError(friendlyMessage(err, ar.activation_recovery_conflict)); }
        finally { setBusy(false); }
    }

    return <AppShell>
        <div className="page-header"><div><h1>{ar.activation_detail_title}</h1><p className="sub">{detail?.job.reference ?? '—'}</p></div><button className="btn btn-secondary btn-sm" onClick={() => navigate('/admin/intake/activations')}>{ar.back}</button></div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}
        {!detail && !error && <p className="empty">{ar.loading}</p>}
        {detail && <>
            <section className="card"><h2>{ar.activation_summary}</h2><div className="detail-grid">
                {/* `hierarchy` is a structured block, not a scalar — it gets its own cell. */}
                <div><span className="muted">{ar.hierarchy_trail}</span><div><HierarchyTrail hierarchy={detail.job.hierarchy} /></div></div>
                {Object.entries(detail.job).filter(([key, value]) => key !== 'id' && (value === null || typeof value !== 'object')).map(([key, value]) => <div key={key}><span className="muted">{key}</span><div>{(value as string | number | null) ?? '—'}</div></div>)}
            </div>{!detail.job.hierarchy?.resolved && <p className="sub">{ar.hierarchy_historical_hint}</p>}{detail.capabilities.recover && detail.job.status === 'waiting_for_account' && <button className="btn btn-sm" disabled={busy} onClick={() => void action('recover-allocation')}>{ar.activation_try_allocation}</button>}</section>
            {detail.hold && <section className="card alert-warn" style={{ marginTop: '1rem' }}><h2>⚠️ {ar.activation_hold_title}</h2><p>{ar.activation_hold_body}</p>{!detail.hold.active && <p className="muted">{ar.activation_hold_resolved}</p>}<div className="detail-grid"><div><span className="muted">{ar.activation_hold_reason}</span></div><div><span className="muted">{ar.activation_hold_account}</span><div>{detail.hold.account_number ?? '—'}</div></div><div><span className="muted">{ar.activation_hold_serial}</span><div>{detail.hold.serial}</div></div><div><span className="muted">{ar.activation_hold_at}</span><div>{detail.hold.held_at ? new Date(detail.hold.held_at).toLocaleString('ar') : '—'}</div></div><div><span className="muted">{ar.activation_hold_by}</span><div>{detail.hold.held_by ?? '—'}</div></div></div></section>}
            {detail.attempts.length > 1 && <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_request_attempts}</h2><p className="sub">{ar.activation_request_attempts_hint}</p><div className="admin-table-wrap"><table className="admin-table"><thead><tr><th>{ar.activation_attempt_number}</th><th>{ar.activation_attempt_status}</th><th>{ar.activation_attempt_account}</th><th>{ar.activation_attempt_account_status}</th><th>{ar.activation_attempt_reason}</th><th>{ar.activation_attempt_processed_by}</th><th>{ar.activation_attempt_processed_at}</th></tr></thead><tbody>{detail.attempts.map((attempt) => <tr key={attempt.id}><td>{attempt.id === detail.job.id ? <strong>{attempt.attempt_number} — {ar.activation_attempt_current}</strong> : <button className="btn btn-secondary btn-sm" onClick={() => navigate(`/admin/intake/activations/${attempt.id}`)}>{attempt.attempt_number}</button>}</td><td>{attempt.status}</td><td>{attempt.account_number ?? (attempt.status === 'waiting_for_account' ? ar.activation_attempt_waiting_account : '—')}</td><td>{attempt.account_service_status ?? '—'}</td><td>{reasonLabel(attempt.failure_reason_code)}{attempt.hold_code && <span className="badge badge-warn">{ar.activation_hold_badge}</span>}</td><td>{attempt.processed_by ?? '—'}</td><td>{attempt.processed_at ? new Date(attempt.processed_at).toLocaleString('ar') : '—'}</td></tr>)}</tbody></table></div></section>}
            {detail.operator_notices.length > 0 && <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_operator_notices}</h2>{detail.operator_notices.map((notice, index) => <p key={`${notice.operator ?? 'operator'}-${notice.kind}-${index}`}>{notice.operator ?? '—'} — {noticeKindLabel(notice.kind)} — {notice.status} — {ar.activation_notice_attempts}: {notice.attempt_count}{notice.error_code ? ` (${notice.error_code})` : ''}</p>)}</section>}
            <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_deliveries}</h2><div className="admin-table-wrap"><table className="admin-table"><thead><tr><th>{ar.activation_destination}</th><th>{ar.activation_delivery_status}</th><th>{ar.activation_attempts}</th><th>{ar.activation_last_attempt}</th><th></th></tr></thead><tbody>{detail.deliveries.map((row) => <tr key={row.id}><td>{row.destination}</td><td>{row.status}</td><td>{row.attempt_count}</td><td>{row.last_attempt_at ? new Date(row.last_attempt_at).toLocaleString('ar') : '—'}</td><td>{detail.capabilities.recover && <div className="actions">{row.status === 'failed' && <button className="btn btn-sm" disabled={busy} onClick={() => void action(`deliveries/${row.destination}/retry`)}>{ar.activation_retry}</button>}{row.status === 'uncertain' && <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => setReconcileTarget({ id: row.id, kind: 'delivery', chatId: row.chat_id, topicId: row.topic_id })}>{ar.activation_reconcile}</button>}</div>}</td></tr>)}</tbody></table></div></section>
            {reconcileTarget !== null && <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_reconcile}</h2><p className="sub">{ar.activation_reconcile_warning}</p><form onSubmit={reconcile}><div className="field"><label>{ar.activation_reconcile_decision}</label><Select
            value={decision}
            options={[
                { value: 'confirmed_delivered', label: ar.activation_confirmed_delivered },
                { value: 'confirmed_not_delivered', label: ar.activation_confirmed_not_delivered },
            ]}
            onChange={setDecision}
        /></div>{decision === 'confirmed_delivered' && <div className="field"><label>{ar.activation_message_id}</label><input type="number" min="1" value={messageId} onChange={(e) => setMessageId(e.target.value)} /></div>}<div className="field"><label>{ar.activation_evidence}</label><textarea required maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></div><button className="btn" disabled={busy}>{ar.confirm}</button></form></section>}
            <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_completion_deliveries}</h2>{detail.completion_deliveries.map((row) => <p key={row.id}>{row.event} — {row.status} {detail.capabilities.recover && row.status === 'failed' && <button className="btn btn-sm" disabled={busy} onClick={() => void action(`completion/${row.id}/retry`)}>{ar.activation_retry}</button>} {detail.capabilities.recover && row.status === 'uncertain' && <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => setReconcileTarget({ id: row.id, kind: 'completion', chatId: row.chat_id, topicId: row.topic_id })}>{ar.activation_reconcile}</button>}</p>)}</section>
            <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_prompts}</h2>{detail.prompts.map((row) => <p key={row.id}>{row.status} — {new Date(row.expires_at).toLocaleString('ar')} {detail.capabilities.recover && new Date(row.expires_at).getTime() <= Date.now() && <button className="btn btn-sm" disabled={busy} onClick={() => void action(`prompts/${row.id}/recover`)}>{ar.activation_recover_prompt}</button>}</p>)}</section>
            <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_actions}</h2>{detail.actions.map((row) => <p key={row.action}><code>{row.action}</code> — {row.state}</p>)}</section>
            {detail.failure_reason_visible && detail.failure_reason && <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_failure_reason}</h2><p>{detail.failure_reason}</p></section>}
            {detail.reconciliations.length > 0 && <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_reconciliations}</h2>{detail.reconciliations.map((row, index) => <p key={`${row.reconciled_at}-${index}`}><strong>{row.decision}</strong> — {row.previous_status} — {row.evidence_note} — {row.actor ?? '—'}</p>)}</section>}
            <section className="card" style={{ marginTop: '1rem' }}><h2>{ar.activation_timeline}</h2>{detail.timeline.length === 0 ? <p className="empty">{ar.analytics_no_data}</p> : detail.timeline.map((row, index) => <p key={`${row.action}-${index}`}><strong>{row.action}</strong> — {row.result} — {new Date(row.occurred_at).toLocaleString('ar')}</p>)}</section>
        </>}
    </AppShell>;
}
