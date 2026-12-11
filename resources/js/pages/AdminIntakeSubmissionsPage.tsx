import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    adminDeleteIntakeSubmission, adminListIntakeSubmissions, adminUpdateIntakeSubmission,
    IntakeApprovalStatus, IntakeSubmission, SubmissionFilter, SubmissionPage,
} from '../api/intake';
import { bookNumberDisplay } from '../api/bookNumber';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { HierarchyTrail } from '../components/HierarchyTrail';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const STATUS_LABELS: Record<string, { done: string; not_done: string }> = {
    new_activation: { done: ar.intake_status_activation_done, not_done: ar.intake_status_activation_notdone },
    fault: { done: ar.intake_status_fault_done, not_done: ar.intake_status_fault_notdone },
    password_change: { done: ar.intake_status_password_done, not_done: ar.intake_status_password_notdone },
};

function statusText(command: string, status: string): string {
    if (status === 'pending') return ar.intake_status_pending;
    const m = STATUS_LABELS[command] ?? STATUS_LABELS.new_activation;
    return status === 'done' ? m.done : m.not_done;
}

const typeLabel: Record<string, string> = {
    mini: ar.intake_type_mini,
    standard: ar.intake_type_standard,
};
const commandLabel: Record<string, string> = {
    new_activation: ar.intake_cmd_new_activation,
    fault: ar.intake_cmd_fault,
    password_change: ar.intake_cmd_password_change,
};

const approvalLabel: Record<IntakeApprovalStatus, string> = {
    not_required: ar.intake_approval_not_required,
    pending: ar.intake_approval_pending,
    approved: ar.intake_approval_approved,
    rejected: ar.intake_approval_rejected,
};

function packageText(row: IntakeSubmission): string | null {
    const pkg = row.payload && typeof row.payload.package === 'string' ? row.payload.package : '';
    if (pkg === '100gb') return 'باقة 100 GB';
    if (pkg === 'unlimited') return 'الباقة المفتوحة';
    return null;
}

function rowDetails(row: IntakeSubmission): string {
    const pkg = packageText(row);
    if (row.holder_name) {
        const book = bookNumberDisplay(row.book_number);
        return [
            row.holder_name,
            book === null ? null : `${ar.book_number_label}: ${book}`,
            row.customer_party,
            pkg,
            row.priority_label,
        ].filter(Boolean).join(' — ');
    }
    const problem = row.payload && typeof row.payload.problem === 'string' ? row.payload.problem : '';
    return [problem || null, row.priority_label].filter(Boolean).join(' — ') || '—';
}

export function AdminIntakeSubmissionsPage() {
    const [page, setPage] = useState<SubmissionPage | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [draft, setDraft] = useState<SubmissionFilter>({});
    const [active, setActive] = useState<SubmissionFilter>({});
    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/intake/submissions' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load(filter: SubmissionFilter) {
        setError(null); setBusy(true);
        try { setPage(await adminListIntakeSubmissions(filter)); }
        catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    useEffect(() => { void load({}); /* eslint-disable-next-line */ }, []);

    function onApply(e: FormEvent) {
        e.preventDefault();
        const next = { ...draft, page: 1 };
        setActive(next); void load(next);
    }
    function gotoPage(p: number) { const next = { ...active, page: p }; setActive(next); void load(next); }

    async function saveRow(row: IntakeSubmission, status: string, note: string) {
        setBusy(true); setError(null);
        try {
            await adminUpdateIntakeSubmission(row.id, { status, note });
            await load({ ...active, page: page?.page ?? 1 });
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    async function deleteRow(row: IntakeSubmission) {
        if (!window.confirm(ar.intake_submission_delete_confirm)) return;
        setBusy(true); setError(null);
        try {
            await adminDeleteIntakeSubmission(row.id);
            await load({ ...active, page: page?.page ?? 1 });
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.intake_subs_title}</h1>
                    <p className="sub">{ar.intake_subs_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <form onSubmit={onApply} style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                    <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                        <label>{ar.intake_col_status}</label>
                        <Select
                            value={draft.status ?? ''}
                            placeholder={ar.intake_filter_all_status}
                            options={[
                                { value: 'pending', label: ar.intake_status_pending },
                                { value: 'done', label: ar.intake_status_done_generic },
                                { value: 'not_done', label: ar.intake_status_notdone_generic },
                            ]}
                            onChange={(next) => setDraft({ ...draft, status: next || undefined })}
                        />
                    </div>
                    <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                        <label>{ar.intake_col_approval_status}</label>
                        <Select
                            value={draft.approval_status ?? ''}
                            placeholder={ar.intake_filter_all_status}
                            options={[
                                { value: 'not_required', label: ar.intake_approval_not_required },
                                { value: 'pending', label: ar.intake_approval_pending },
                                { value: 'approved', label: ar.intake_approval_approved },
                                { value: 'rejected', label: ar.intake_approval_rejected },
                            ]}
                            onChange={(next) => setDraft({ ...draft, approval_status: next || undefined })}
                        />
                    </div>
                    <div className="field" style={{ flex: '1 1 130px', marginBottom: 0 }}>
                        <label>{ar.intake_col_type}</label>
                        <Select
                            value={draft.type ?? ''}
                            placeholder={ar.intake_filter_all_status}
                            options={[
                                { value: 'mini', label: ar.intake_type_mini },
                                { value: 'standard', label: ar.intake_type_standard },
                            ]}
                            onChange={(next) => setDraft({ ...draft, type: next || undefined })}
                        />
                    </div>
                    <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                        <label>{ar.intake_col_sender}</label>
                        <input value={draft.sender ?? ''} onChange={(e) => setDraft({ ...draft, sender: e.target.value || undefined })} />
                    </div>
                    <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                        <label>{ar.cr_filter_since}</label>
                        <input type="date" value={draft.since ?? ''} onChange={(e) => setDraft({ ...draft, since: e.target.value || undefined })} />
                    </div>
                    <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                        <label>{ar.cr_filter_until}</label>
                        <input type="date" value={draft.until ?? ''} onChange={(e) => setDraft({ ...draft, until: e.target.value || undefined })} />
                    </div>
                    <button type="submit" className="btn btn-sm" disabled={busy}>{ar.cr_apply}</button>
                </form>
            </section>

            {page === null && <p className="empty">{ar.loading}</p>}
            {page && page.items.length === 0 && <p className="empty">{ar.intake_subs_no_results}</p>}

            {page && page.items.length > 0 && (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.intake_col_when}</th>
                                <th>{ar.intake_col_command}</th>
                                <th>{ar.intake_col_type}</th>
                                <th>{ar.intake_col_identifier}</th>
                                <th>{ar.intake_col_reference}</th>
                                <th>{ar.intake_col_details}</th>
                                <th>{ar.hierarchy_trail}</th>
                                <th>{ar.intake_col_sender}</th>
                                <th>{ar.intake_col_owner}</th>
                                <th>{ar.intake_col_status}</th>
                                <th>{ar.intake_col_approval_status}</th>
                                <th>{ar.intake_col_note}</th>
                                <th>{ar.admin_user_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.items.map((row) => (
                                <SubmissionRow key={row.id} row={row} busy={busy} onSave={saveRow} onDelete={deleteRow} />
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {page && page.last_page > 1 && (
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '1rem', alignItems: 'center' }}>
                    <button type="button" className="link-btn" disabled={page.page <= 1 || busy} onClick={() => gotoPage(page.page - 1)}>{ar.pager_prev}</button>
                    <span style={{ color: 'var(--ink-soft)' }}>{ar.pager_page(page.page, page.last_page)}</span>
                    <button type="button" className="link-btn" disabled={page.page >= page.last_page || busy} onClick={() => gotoPage(page.page + 1)}>{ar.pager_next}</button>
                </div>
            )}
        </AppShell>
    );
}

function SubmissionRow({ row, busy, onSave, onDelete }: {
    row: IntakeSubmission;
    busy: boolean;
    onSave: (row: IntakeSubmission, status: string, note: string) => void;
    onDelete: (row: IntakeSubmission) => void;
}) {
    const [status, setStatus] = useState(row.status);
    const [note, setNote] = useState(row.note ?? '');
    const dirty = status !== row.status || note !== (row.note ?? '');

    return (
        <tr>
            <td>{row.created_at ? new Date(row.created_at).toLocaleString('ar') : '—'}</td>
            <td>{commandLabel[row.command] ?? row.command}</td>
            <td>{row.device_type ? (typeLabel[row.device_type] ?? row.device_type) : '—'}</td>
            <td><code>{row.identifier_value}</code></td>
            <td><code style={{ fontSize: '.8rem' }}>{row.reference ?? '—'}</code></td>
            <td>{rowDetails(row)}</td>
            <td><HierarchyTrail hierarchy={row.hierarchy} compact /></td>
            <td>{row.sender_label || '—'}<br /><code style={{ fontSize: '.8rem' }}>#{row.sender_telegram_id}</code></td>
            <td>{row.owner_name ?? '—'}</td>
            <td>
                <Select
                    value={status}
                    options={[
                        { value: 'pending', label: ar.intake_status_pending },
                        { value: 'done', label: statusText(row.command, 'done') },
                        { value: 'not_done', label: statusText(row.command, 'not_done') },
                    ]}
                    onChange={(next) => setStatus(next as IntakeSubmission['status'])}
                />
            </td>
            <td>
                <div>{approvalLabel[row.approval_status] ?? row.approval_status}</div>
                {(row.approved_by_supervisor_name ?? row.approved_by_operator_name) && <div className="sub">{ar.intake_approved_by}: {row.approved_by_supervisor_name ?? row.approved_by_operator_name}</div>}
                {(row.rejected_by_supervisor_name ?? row.rejected_by_operator_name) && <div className="sub">{ar.intake_rejected_by}: {row.rejected_by_supervisor_name ?? row.rejected_by_operator_name}</div>}
                {row.rejection_reason && <div className="sub">{ar.intake_rejection_reason}: {row.rejection_reason}</div>}
            </td>
            <td style={{ display: 'flex', gap: '.4rem', alignItems: 'center' }}>
                <input value={note} onChange={(e) => setNote(e.target.value)} style={{ minWidth: 140 }} />
                <button type="button" className="btn btn-sm" disabled={busy || !dirty} onClick={() => onSave(row, status, note)}>{ar.intake_save}</button>
            </td>
            <td>
                <button type="button" className="btn btn-sm btn-danger" disabled={busy} onClick={() => onDelete(row)}>{ar.intake_submission_delete}</button>
            </td>
        </tr>
    );
}
