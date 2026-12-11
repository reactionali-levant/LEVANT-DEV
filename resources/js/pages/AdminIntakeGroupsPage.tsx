import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    adminCreateIntakeGroup, adminDisableIntakeGroup, adminListIntakeGroups, adminUpdateIntakeGroup,
    IntakeGroup, IntakeGroupPayload,
} from '../api/intake';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

type GroupForm = {
    name: string;
    telegram_chat_id: string;
    thread_new_activation: string;
    thread_fault: string;
    thread_password_change: string;
    thread_violations: string;
    is_active: boolean;
};

const blankForm: GroupForm = {
    name: '',
    telegram_chat_id: '',
    thread_new_activation: '',
    thread_fault: '',
    thread_password_change: '',
    thread_violations: '',
    is_active: true,
};

function toPayload(form: GroupForm): IntakeGroupPayload {
    const intOrNull = (value: string) => (value.trim() === '' ? null : Number(value));
    return {
        name: form.name.trim(),
        telegram_chat_id: form.telegram_chat_id.trim(),
        thread_new_activation: intOrNull(form.thread_new_activation),
        thread_fault: intOrNull(form.thread_fault),
        thread_password_change: intOrNull(form.thread_password_change),
        thread_violations: intOrNull(form.thread_violations),
        is_active: form.is_active,
    };
}

function fromGroup(group: IntakeGroup): GroupForm {
    return {
        name: group.name,
        telegram_chat_id: group.telegram_chat_id,
        thread_new_activation: group.thread_new_activation?.toString() ?? '',
        thread_fault: group.thread_fault?.toString() ?? '',
        thread_password_change: group.thread_password_change?.toString() ?? '',
        thread_violations: group.thread_violations?.toString() ?? '',
        is_active: group.is_active,
    };
}

export function AdminIntakeGroupsPage() {
    const [rows, setRows] = useState<IntakeGroup[] | null>(null);
    const [form, setForm] = useState<GroupForm>(blankForm);
    const [editing, setEditing] = useState<IntakeGroup | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/intake/groups' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load() {
        setError(null);
        try { setRows(await adminListIntakeGroups()); }
        catch (err) { handleError(err); }
    }

    useEffect(() => { void load(); /* eslint-disable-next-line */ }, []);

    function update<K extends keyof GroupForm>(key: K, value: GroupForm[K]) {
        setForm((prev) => ({ ...prev, [key]: value }));
    }

    function resetForm() {
        setEditing(null);
        setForm(blankForm);
    }

    async function onSubmit(e: FormEvent) {
        e.preventDefault();
        setBusy(true); setError(null);
        try {
            if (editing) await adminUpdateIntakeGroup(editing.id, toPayload(form));
            else await adminCreateIntakeGroup(toPayload(form));
            resetForm();
            await load();
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    async function onDisable(group: IntakeGroup) {
        if (!window.confirm(ar.intake_group_disable_confirm)) return;
        setBusy(true); setError(null);
        try { await adminDisableIntakeGroup(group.id); await load(); }
        catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.intake_groups_title}</h1>
                    <p className="sub">{ar.intake_groups_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <form onSubmit={onSubmit} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '.75rem', alignItems: 'end' }}>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_name}</label>
                        <input value={form.name} onChange={(e) => update('name', e.target.value)} required maxLength={120} />
                    </div>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_chat_id}</label>
                        <input value={form.telegram_chat_id} onChange={(e) => update('telegram_chat_id', e.target.value)} required dir="ltr" placeholder="-1001234567890" />
                    </div>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_thread_new_activation}</label>
                        <input type="number" min="1" value={form.thread_new_activation} onChange={(e) => update('thread_new_activation', e.target.value)} />
                    </div>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_thread_fault}</label>
                        <input type="number" min="1" value={form.thread_fault} onChange={(e) => update('thread_fault', e.target.value)} />
                    </div>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_thread_password}</label>
                        <input type="number" min="1" value={form.thread_password_change} onChange={(e) => update('thread_password_change', e.target.value)} />
                    </div>
                    <div className="field" style={{ marginBottom: 0 }}>
                        <label>{ar.intake_group_thread_violations}</label>
                        <input type="number" min="1" value={form.thread_violations} onChange={(e) => update('thread_violations', e.target.value)} />
                    </div>
                    <label style={{ display: 'flex', gap: '.4rem', alignItems: 'center', paddingBottom: '.6rem' }}>
                        <input type="checkbox" checked={form.is_active} onChange={(e) => update('is_active', e.target.checked)} />
                        {ar.intake_group_active}
                    </label>
                    <div style={{ display: 'flex', gap: '.5rem' }}>
                        <button type="submit" className="btn btn-sm" disabled={busy}>{editing ? ar.intake_save : ar.intake_group_add}</button>
                        {editing && <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={resetForm}>{ar.admin_ext_cancel}</button>}
                    </div>
                </form>
            </section>

            {rows === null && <p className="empty">{ar.loading}</p>}
            {rows && rows.length === 0 && <p className="empty">{ar.intake_no_groups}</p>}

            {rows && rows.length > 0 && (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.intake_group_name}</th>
                                <th>{ar.intake_group_chat_id}</th>
                                <th>{ar.intake_group_threads}</th>
                                <th>{ar.admin_user_status}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((g) => (
                                <tr key={g.id}>
                                    <td>{g.name}</td>
                                    <td dir="ltr">{g.telegram_chat_id}</td>
                                    <td dir="ltr">{[g.thread_new_activation, g.thread_fault, g.thread_password_change, g.thread_violations].filter(Boolean).join(' / ') || '—'}</td>
                                    <td>{g.is_active ? ar.intake_sender_active : ar.intake_sender_inactive}</td>
                                    <td style={{ display: 'flex', gap: '.4rem' }}>
                                        <button type="button" className="btn btn-sm" disabled={busy} onClick={() => { setEditing(g); setForm(fromGroup(g)); }}>{ar.admin_ext_edit}</button>
                                        <button type="button" className="btn btn-sm btn-danger" disabled={busy || !g.is_active} onClick={() => onDisable(g)}>{ar.admin_disable}</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppShell>
    );
}
