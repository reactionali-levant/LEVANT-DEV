import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    adminCreateIntakeAnnouncement,
    adminListIntakeAnnouncementDeliveries,
    adminListIntakeAnnouncementRuns,
    adminListIntakeAnnouncements,
    adminPreviewIntakeAnnouncementAudience,
    adminSendIntakeAnnouncementTest,
    adminStartIntakeAnnouncementRun,
    adminUpdateIntakeAnnouncement,
    IntakeAnnouncement,
    IntakeAnnouncementAudience,
    IntakeAnnouncementDelivery,
    IntakeAnnouncementPage,
    IntakeAnnouncementPreview,
    IntakeAnnouncementRun,
} from '../api/intake';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { AnnouncementAudienceBuilder, NamedPerson } from '../components/AnnouncementAudienceBuilder';
import { ar } from '../i18n/ar';

const MAX_LENGTH = 4000;

const NEW_AUDIENCE: IntakeAnnouncementAudience = { classification_ids: null, recipient_types: ['sender'], user_ids: [] };

const RECIPIENT_LABEL: Record<string, string> = {
    sender: ar.ann_kind_sender,
    supervisor: ar.ann_kind_supervisor,
    operator: ar.ann_kind_operator,
    user: ar.ann_kind_user,
    admin_user: ar.ann_kind_admin_user,
};

/** One recipient of one delivery: «مرسل #2», not «المرسلون #2». */
const ONE_RECIPIENT: Record<string, string> = {
    sender: ar.ann_one_sender,
    supervisor: ar.ann_one_supervisor,
    operator: ar.ann_one_operator,
    user: ar.ann_one_user,
    admin_user: ar.ann_one_admin_user,
};

const STATUS_LABEL: Record<string, string> = {
    sending: ar.ann_status_sending,
    sent: ar.ann_status_sent,
    partial_failed: ar.ann_status_partial_failed,
    failed: ar.ann_status_failed,
    pending: ar.ann_status_pending,
    skipped: ar.ann_status_skipped,
};

const DELIVERY_ERROR: Record<string, string> = {
    no_telegram_chat: ar.ann_error_no_chat,
    run_abandoned: ar.ann_error_abandoned,
};

const STATUS_BADGE: Record<string, string> = {
    sending: 'badge badge-soft', sent: 'badge badge-ok', partial_failed: 'badge badge-warn', failed: 'badge badge-error',
};

function when(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('ar') : '—';
}

function previewLine(preview: IntakeAnnouncementPreview): string {
    const parts = Object.entries(preview.by_type).map(([type, n]) => `${RECIPIENT_LABEL[type] ?? type}: ${n ?? 0}`);
    return `${ar.ann_preview_line.replace(':total', String(preview.total))}${parts.length ? ` (${parts.join('، ')})` : ''}`;
}

function audienceSummary(row: IntakeAnnouncement): string {
    const where = row.audience.classification_ids === null
        ? ar.ann_audience_all
        : ar.ann_audience_count.replace(':count', String(row.audience.classification_ids.length));
    const kinds = row.audience.recipient_types.map((k) => RECIPIENT_LABEL[k]).join('، ');
    const people = row.audience.user_ids.length ? ar.ann_audience_people.replace(':count', String(row.audience.user_ids.length)) : '';
    return [kinds && `${kinds} — ${where}`, people].filter(Boolean).join(' + ');
}

/**
 * «الإعلانات العامة»: an announcement is content with a saved audience; each
 * send is a run with its own history. A send — first or again — is confirmed
 * against the audience as it resolves now.
 */
export function AdminIntakeAnnouncementsPage() {
    const [page, setPage] = useState<IntakeAnnouncementPage | null>(null);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [text, setText] = useState('');
    const [audience, setAudience] = useState<IntakeAnnouncementAudience>(NEW_AUDIENCE);
    const [named, setNamed] = useState<NamedPerson[]>([]);
    const [preview, setPreview] = useState<IntakeAnnouncementPreview | null>(null);
    const [selected, setSelected] = useState<IntakeAnnouncement | null>(null);
    const [runs, setRuns] = useState<IntakeAnnouncementRun[] | null>(null);
    const [problemsOf, setProblemsOf] = useState<number | null>(null);
    const [problems, setProblems] = useState<IntakeAnnouncementDelivery[] | null>(null);
    const [confirm, setConfirm] = useState<{ row: IntakeAnnouncement; preview: IntakeAnnouncementPreview } | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    // Which read failed, so its section says so rather than loading for ever.
    const [failed, setFailed] = useState({ list: false, runs: false, problems: false });
    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/intake/announcements' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function run(action: () => Promise<void>) {
        setBusy(true); setError(null); setMessage(null);
        try { await action(); } catch (err) { handleError(err); } finally { setBusy(false); }
    }

    async function load() {
        try {
            setPage(await adminListIntakeAnnouncements());
            setFailed((f) => ({ ...f, list: false }));
        } catch (err) {
            setFailed((f) => ({ ...f, list: true }));
            handleError(err);
        }
    }

    async function open(row: IntakeAnnouncement) {
        setSelected(row); setRuns(null); setProblemsOf(null); setProblems(null);
        setFailed((f) => ({ ...f, runs: false }));
        try {
            const history = await adminListIntakeAnnouncementRuns(row.id);
            setSelected(history.announcement); setRuns(history.runs);
        } catch (err) {
            setFailed((f) => ({ ...f, runs: true }));
            throw err;
        }
    }

    useEffect(() => { void load(); /* eslint-disable-next-line */ }, []);

    function changeAudience(next: IntakeAnnouncementAudience, people: NamedPerson[]) {
        setAudience(next); setNamed(people); setPreview(null);
    }

    function startEditing(row: IntakeAnnouncement) {
        setEditingId(row.id); setText(row.text); setAudience(row.audience); setNamed(row.named_users); setPreview(null);
        setMessage(null); setError(null);
    }

    function resetEditor() {
        setEditingId(null); setText(''); setAudience(NEW_AUDIENCE); setNamed([]); setPreview(null);
    }

    const audienceIsEmpty = audience.recipient_types.length === 0 && audience.user_ids.length === 0;
    const scopeIsEmpty = audience.classification_ids !== null && audience.classification_ids.length === 0 && audience.recipient_types.length > 0;

    function save(e: FormEvent) {
        e.preventDefault();
        void run(async () => {
            const saved = editingId === null
                ? await adminCreateIntakeAnnouncement(text, audience)
                : await adminUpdateIntakeAnnouncement(editingId, { text, audience });
            resetEditor(); setMessage(ar.ann_saved);
            await load(); await open(saved);
        });
    }

    function askToSend(row: IntakeAnnouncement) {
        void run(async () => { setConfirm({ row, preview: await adminPreviewIntakeAnnouncementAudience(row.audience) }); });
    }

    function send(row: IntakeAnnouncement) {
        setConfirm(null);
        void run(async () => {
            await adminStartIntakeAnnouncementRun(row.id);
            setMessage(ar.ann_started);
            await load(); await open(row);
        });
    }

    function sendTest(row: IntakeAnnouncement) {
        void run(async () => {
            const result = await adminSendIntakeAnnouncementTest(row.id);
            setMessage(ar.ann_test_done.replace(':status', STATUS_LABEL[result.status] ?? result.status));
            await load(); await open(row);
        });
    }

    function showProblems(row: IntakeAnnouncement, runId: number) {
        setProblemsOf(runId); setProblems(null);
        setFailed((f) => ({ ...f, problems: false }));
        void run(async () => {
            try {
                setProblems((await adminListIntakeAnnouncementDeliveries(row.id, runId, true)).items);
            } catch (err) {
                setFailed((f) => ({ ...f, problems: true }));
                throw err;
            }
        });
    }

    const items = page?.items ?? [];

    return (
        <AppShell>
            <div className="page-header"><div><h1>{ar.ann_title}</h1><p className="sub">{ar.ann_sub}</p></div></div>
            <div className="gold-rule"></div>
            {error && <div className="alert alert-error">{error}</div>}
            {message && <div className="alert alert-success">{message}</div>}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <h2 style={{ marginTop: 0 }}>{editingId === null ? ar.ann_new : ar.ann_editing.replace(':id', String(editingId))}</h2>
                <form onSubmit={save}>
                    <div className="field">
                        <label htmlFor="ann-text">{ar.ann_text_label}</label>
                        <textarea id="ann-text" className="input" rows={7} value={text} maxLength={MAX_LENGTH} onChange={(e) => setText(e.target.value)} placeholder={ar.ann_text_ph} />
                        <p className="desc">{ar.ann_text_count.replace(':used', String(text.length)).replace(':max', String(MAX_LENGTH)).replace(':left', String(MAX_LENGTH - text.length))}</p>
                    </div>
                    <AnnouncementAudienceBuilder audience={audience} named={named} classifications={page?.audience_options.classifications ?? []}
                        disabled={busy} onChange={changeAudience} />
                    {/* Each gap its own sentence: a ticked category beside «يجب اختيار فئة» read as a fault. */}
                    {(audienceIsEmpty || scopeIsEmpty) && (
                        <p className="desc" style={{ color: 'var(--warn)' }}>{audienceIsEmpty ? ar.ann_empty_audience : ar.ann_empty_scope}</p>
                    )}
                    {preview && (
                        <p className="desc">
                            {previewLine(preview)}
                            {preview.skipped > 0 && <> — {ar.ann_preview_skipped.replace(':count', String(preview.skipped))}</>}
                        </p>
                    )}
                    <div style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', marginBlockStart: '.75rem' }}>
                        <button type="button" className="btn btn-secondary" disabled={busy || audienceIsEmpty || scopeIsEmpty}
                            onClick={() => void run(async () => { setPreview(await adminPreviewIntakeAnnouncementAudience(audience)); })}>{ar.ann_preview}</button>
                        <button type="submit" className="btn btn-primary" disabled={busy || text.trim().length === 0 || audienceIsEmpty || scopeIsEmpty}>
                            {editingId === null ? ar.ann_save_new : ar.ann_save_edit}
                        </button>
                        {editingId !== null && <button type="button" className="btn btn-secondary" disabled={busy} onClick={resetEditor}>{ar.ann_cancel_edit}</button>}
                    </div>
                </form>
            </section>

            {confirm && (
                <section className="card" role="alertdialog" aria-labelledby="ann-confirm" style={{ marginBottom: '1rem', borderColor: 'var(--warn)' }}>
                    <h2 id="ann-confirm" style={{ marginTop: 0 }}>{confirm.row.last_send ? ar.ann_confirm_resend_title : ar.ann_confirm_title}</h2>
                    <p>
                        {(confirm.row.last_send ? ar.ann_confirm_resend_body : ar.ann_confirm_body)
                            .replace(':id', String(confirm.row.id))
                            .replace(':runs', String(confirm.row.runs_count))
                            .replace(':total', String(confirm.preview.total))}
                    </p>
                    <p className="desc">{previewLine(confirm.preview)}{confirm.preview.skipped > 0 && <> — {ar.ann_preview_skipped.replace(':count', String(confirm.preview.skipped))}</>}</p>
                    {confirm.preview.total === 0 && <p className="desc" style={{ color: 'var(--warn)' }}>{ar.ann_confirm_nobody}</p>}
                    <div style={{ display: 'flex', gap: '.5rem' }}>
                        <button type="button" className="btn btn-primary" disabled={busy} onClick={() => send(confirm.row)}>{ar.ann_confirm_go}</button>
                        <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setConfirm(null)}>{ar.ann_confirm_cancel}</button>
                    </div>
                </section>
            )}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <h2 style={{ marginTop: 0 }}>{ar.ann_list}</h2>
                {page === null ? <p className="empty">{failed.list ? ar.ic_load_failed : ar.loading}</p>
                    : items.length === 0 ? <p className="empty">{ar.ann_none}</p> : (
                    <div className="admin-table-wrap"><table className="admin-table"><thead><tr>
                        <th>{ar.ann_col_text}</th><th>{ar.ann_col_audience}</th><th>{ar.ann_col_last}</th><th>{ar.ann_col_runs}</th><th></th>
                    </tr></thead><tbody>
                        {items.map((row) => <tr key={row.id}>
                            {/* A floor as well as a ceiling: on a phone the text was squeezed to a word per line. */}
                            <td style={{ minInlineSize: '14rem', maxInlineSize: '22.5rem' }}>#{row.id} — {row.text.slice(0, 120)}{row.text.length > 120 ? '…' : ''}</td>
                            <td>{audienceSummary(row)}</td>
                            <td>{row.last_send
                                ? <><span className={STATUS_BADGE[row.last_send.status] ?? 'badge badge-soft'}>{STATUS_LABEL[row.last_send.status] ?? row.last_send.status}</span> {row.last_send.sent_count}/{row.last_send.recipient_count}</>
                                : <span className="badge badge-soft">{ar.ann_never_sent}</span>}</td>
                            <td>{row.runs_count}</td>
                            {/*
                              * The send first, beside the row's data: four buttons on one
                              * line ran past the table's edge at desktop width, and the one
                              * cut off was the send. The row is already as tall as its text,
                              * so the rest wraps underneath at no cost.
                              */}
                            <td>
                                <div className="ann-row-actions">
                                    <button className="btn btn-sm btn-primary" disabled={busy || row.last_send?.status === 'sending'} onClick={() => askToSend(row)}>
                                        {row.last_send ? ar.ann_resend : ar.ann_send}
                                    </button>
                                    <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => void run(() => open(row))}>{ar.ann_open}</button>
                                    <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => startEditing(row)}>{ar.ann_edit}</button>
                                    <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => sendTest(row)}>{ar.ann_test}</button>
                                </div>
                            </td>
                        </tr>)}
                    </tbody></table></div>
                )}
            </section>

            {selected && <section className="card" style={{ marginBottom: '1rem' }}>
                <h2 style={{ marginTop: 0 }}>{ar.ann_runs.replace(':id', String(selected.id))}</h2>
                {runs === null ? <p className="empty">{failed.runs ? ar.ic_load_failed : ar.loading}</p>
                    : runs.length === 0 ? <p className="empty">{ar.ann_runs_none}</p> : (
                    <div className="admin-table-wrap"><table className="admin-table"><thead><tr>
                        <th>{ar.ann_col_kind}</th><th>{ar.ann_col_status}</th><th>{ar.ann_col_by}</th><th>{ar.ann_col_total}</th><th>{ar.ann_col_sent}</th>
                        <th>{ar.ann_col_failed}</th><th>{ar.ann_col_skipped}</th><th>{ar.ann_col_started}</th><th>{ar.ann_col_finished}</th><th></th>
                    </tr></thead><tbody>
                        {runs.map((r) => <tr key={r.id}>
                            <td>{r.kind === 'test' ? ar.ann_run_test : ar.ann_run_send} #{r.id}</td>
                            <td><span className={STATUS_BADGE[r.status] ?? 'badge badge-soft'}>{STATUS_LABEL[r.status] ?? r.status}</span></td>
                            <td>{r.started_by_name ?? '—'}</td>
                            <td>{r.recipient_count}</td><td>{r.sent_count}</td><td>{r.failed_count}</td><td>{r.skipped_count}</td>
                            <td>{when(r.started_at)}</td><td>{when(r.finished_at)}</td>
                            <td>{(r.failed_count + r.skipped_count) > 0 && (
                                <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => showProblems(selected, r.id)}>{ar.ann_show_problems}</button>
                            )}</td>
                        </tr>)}
                    </tbody></table></div>
                )}
            </section>}

            {selected && problemsOf !== null && <section className="card">
                <h2 style={{ marginTop: 0 }}>{ar.ann_problems.replace(':id', String(problemsOf))}</h2>
                {problems === null ? <p className="empty">{failed.problems ? ar.ic_load_failed : ar.loading}</p>
                    : problems.length === 0 ? <p className="empty">{ar.ann_problems_none}</p> : (
                    <div className="admin-table-wrap"><table className="admin-table"><thead><tr>
                        <th>{ar.ann_col_recipient}</th><th>{ar.ann_col_status}</th><th>{ar.ann_col_error}</th><th>{ar.ann_col_attempted}</th>
                    </tr></thead><tbody>
                        {problems.map((d) => <tr key={d.id}>
                            <td>{ONE_RECIPIENT[d.recipient_type] ?? d.recipient_type} #{d.recipient_id ?? '—'}</td>
                            <td>{STATUS_LABEL[d.status] ?? d.status}</td>
                            <td>{DELIVERY_ERROR[d.error_code ?? ''] ?? ar.ann_error_telegram}</td>
                            <td>{when(d.attempted_at)}</td>
                        </tr>)}
                    </tbody></table></div>
                )}
            </section>}
        </AppShell>
    );
}
