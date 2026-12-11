import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    adminCreateIntakeBotAdmin,
    adminDisableIntakeBotAdmin,
    adminGetIntakeActivationDestinations,
    adminListIntakeBotAdmins,
    adminUpdateIntakeActivationDestinations,
    adminUpdateIntakeBotAdmin,
    IntakeActivationDestinations,
    IntakeBotAdmin,
    IntakeBotAdminPayload,
} from '../api/intake';
import {
    botMaintenanceView,
    getBotMaintenance,
    INTAKE_BOT,
    setBotMaintenance,
    type BotMaintenance,
} from '../api/botMaintenance';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

const blank: IntakeBotAdminPayload = {
    telegram_id: '', name: '', is_active: true,
    can_receive_unauthorized: false,
    can_receive_operational_alerts: false,
    can_manage_senders: false,
    can_manage_operators: false,
    can_manage_parties: false,
    can_manage_groups: false,
};

// Only what a bot administrator still receives. The `can_manage_*` flags
// opened the bot's own administration commands, retired 2026-10-16: they are
// no longer offered, because a switch that changes nothing reads as a
// permission somebody holds.
const flags: Array<[keyof IntakeBotAdminPayload, string]> = [
    ['can_receive_unauthorized', ar.bot_settings_flag_unauthorized],
    ['can_receive_operational_alerts', ar.bot_settings_flag_operational],
];

export function AdminIntakeBotSettingsPage() {
    const [rows, setRows] = useState<IntakeBotAdmin[]>([]);
    // See the note on the empty state below: `rows.length` cannot tell an
    // empty answer from no answer yet.
    const [loaded, setLoaded] = useState(false);
    const [form, setForm] = useState<IntakeBotAdminPayload>(blank);
    const [destinations, setDestinations] = useState<IntakeActivationDestinations>({
        activation_group_chat_id: '', activation_group_topic_id: null,
        billing_group_chat_id: '', billing_group_topic_id: null,
        data_entry_group_topic_id: null,
    });
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // Null until read; read separately so a failure here never hides the
    // rest of the page, and never reads as «يعمل بشكل طبيعي».
    const [maintenance, setMaintenance] = useState<BotMaintenance | null>(null);
    const [maintenanceError, setMaintenanceError] = useState(false);
    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/intake/bot-settings' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function loadMaintenance() {
        setMaintenanceError(false);
        try { setMaintenance(await getBotMaintenance(INTAKE_BOT)); }
        catch { setMaintenance(null); setMaintenanceError(true); }
    }

    async function load() {
        setError(null);
        void loadMaintenance();
        try {
            const [admins, destinationSettings] = await Promise.all([
                adminListIntakeBotAdmins(), adminGetIntakeActivationDestinations(),
            ]);
            setRows(admins);
            setDestinations(destinationSettings);
        } catch (err) { handleError(err); } finally { setLoaded(true); }
    }
    useEffect(() => { void load(); /* eslint-disable-next-line */ }, []);

    function update<K extends keyof IntakeBotAdminPayload>(key: K, value: IntakeBotAdminPayload[K]) { setForm((p) => ({ ...p, [key]: value })); }

    async function add(e: FormEvent) {
        e.preventDefault(); setBusy(true); setError(null);
        try { await adminCreateIntakeBotAdmin({ ...form, telegram_id: form.telegram_id.trim(), name: form.name?.trim() || null }); setForm(blank); await load(); }
        catch (err) { handleError(err); } finally { setBusy(false); }
    }

    async function saveDestinations(e: FormEvent) {
        e.preventDefault(); setBusy(true); setError(null);
        try { setDestinations(await adminUpdateIntakeActivationDestinations(destinations)); }
        catch (err) { handleError(err); } finally { setBusy(false); }
    }

    async function patch(row: IntakeBotAdmin, patchData: Partial<IntakeBotAdminPayload>) {
        setBusy(true); setError(null);
        try { await adminUpdateIntakeBotAdmin(row.id, patchData); await load(); }
        catch (err) { handleError(err); } finally { setBusy(false); }
    }

    // Both directions are confirmed: the change reaches every user of the bot
    // on their next message.
    async function changeMaintenance(enabled: boolean) {
        if (!window.confirm(enabled ? ar.bot_status_confirm_pause : ar.bot_status_confirm_resume)) return;
        setBusy(true); setError(null);
        try { setMaintenance(await setBotMaintenance(INTAKE_BOT, enabled)); }
        catch (err) { handleError(err); await loadMaintenance(); } finally { setBusy(false); }
    }

    async function disable(row: IntakeBotAdmin) {
        if (!window.confirm('تعطيل هذا المسؤول؟')) return;
        setBusy(true); setError(null);
        try { await adminDisableIntakeBotAdmin(row.id); await load(); }
        catch (err) { handleError(err); } finally { setBusy(false); }
    }

    return <AppShell>
        <div className="page-header"><div><h1>{ar.ic_bot_settings}</h1><p className="sub">{ar.bot_settings_sub}</p></div></div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}
        <BotStatusCard
            state={maintenance}
            unreadable={maintenanceError}
            busy={busy}
            onChange={(enabled) => void changeMaintenance(enabled)}
        />
        <section className="card" style={{ marginBottom: '1rem' }}>
            <h2 style={{ marginTop: 0 }}>وجهات التفعيل</h2>
            <p className="sub">إعداد مجموعتي التفعيل وBilling فقط. لا تُعرض رموز البوت أو أسرار Webhook هنا.</p>
            <form onSubmit={saveDestinations} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(190px, 1fr))', gap: '.75rem', alignItems: 'end' }}>
                <div className="field" style={{ marginBottom: 0 }}><label>Chat ID لمجموعة التفعيل</label><input dir="ltr" required value={destinations.activation_group_chat_id ?? ''} onChange={(e) => setDestinations({ ...destinations, activation_group_chat_id: e.target.value })} /></div>
                <div className="field" style={{ marginBottom: 0 }}><label>Topic ID للتفعيل (اختياري)</label><input dir="ltr" type="number" min={1} value={destinations.activation_group_topic_id ?? ''} onChange={(e) => setDestinations({ ...destinations, activation_group_topic_id: e.target.value ? Number(e.target.value) : null })} /></div>
                <div className="field" style={{ marginBottom: 0 }}><label>Chat ID لمجموعة Billing</label><input dir="ltr" required value={destinations.billing_group_chat_id ?? ''} onChange={(e) => setDestinations({ ...destinations, billing_group_chat_id: e.target.value })} /></div>
                <div className="field" style={{ marginBottom: 0 }}><label>Topic ID لـ Billing (اختياري)</label><input dir="ltr" type="number" min={1} value={destinations.billing_group_topic_id ?? ''} onChange={(e) => setDestinations({ ...destinations, billing_group_topic_id: e.target.value ? Number(e.target.value) : null })} /></div>
                <div className="field" style={{ marginBottom: 0 }}><label>Topic ID لاستكمال البيانات (اختياري)</label><input dir="ltr" type="number" min={1} value={destinations.data_entry_group_topic_id ?? ''} onChange={(e) => setDestinations({ ...destinations, data_entry_group_topic_id: e.target.value ? Number(e.target.value) : null })} /></div>
                <button className="btn btn-sm" disabled={busy}>حفظ الوجهات</button>
            </form>
        </section>
        <section className="card" style={{ marginBottom: '1rem' }}>
            <form onSubmit={add} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '.75rem', alignItems: 'end' }}>
                <div className="field" style={{ marginBottom: 0 }}><label>Telegram ID</label><input dir="ltr" value={form.telegram_id} onChange={(e) => update('telegram_id', e.target.value)} required /></div>
                <div className="field" style={{ marginBottom: 0 }}><label>الاسم</label><input value={form.name ?? ''} onChange={(e) => update('name', e.target.value)} /></div>
                {flags.map(([key, label]) => <label key={key} style={{ display: 'flex', gap: '.4rem', alignItems: 'center' }}><input type="checkbox" checked={Boolean(form[key])} onChange={(e) => update(key, e.target.checked as never)} />{label}</label>)}
                <button className="btn btn-sm" disabled={busy}>إضافة</button>
            </form>
        </section>
        <section className="card">
            <h2 style={{ marginTop: 0 }}>مسؤولو البوت</h2>
            <p className="sub">{ar.bot_settings_admins_note}</p>
            {!loaded ? <p className="empty">{ar.loading}</p>
                : rows.length === 0 ? <p className="empty">لا توجد إعدادات بعد.</p> : <div className="admin-table-wrap admin-table-wrap--scroll"><table className="admin-table"><thead><tr><th>الاسم</th><th>Telegram</th><th>الحالة</th><th>الصلاحيات</th><th></th></tr></thead><tbody>
                {rows.map((row) => <tr key={row.id}><td>{row.name ?? '—'}</td><td><code>{row.telegram_id}</code></td><td>{row.is_active ? <span className="badge badge-ok">مفعّل</span> : <span className="badge badge-error">معطّل</span>}</td><td>{flags.map(([key, label]) => <label key={key} style={{ display: 'block' }}><input type="checkbox" checked={Boolean(row[key])} disabled={busy} onChange={(e) => void patch(row, { [key]: e.target.checked })} /> {label}</label>)}</td><td><button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => void patch(row, { is_active: !row.is_active })}>{row.is_active ? 'تعطيل' : 'تفعيل'}</button>{' '}<button className="btn btn-sm btn-danger" disabled={busy} onClick={() => void disable(row)}>حذف/تعطيل</button></td></tr>)}
            </tbody></table></div>}
        </section>
    </AppShell>;
}

/**
 * «حالة البوت»: what the bot is doing now, and the one switch this page has.
 * The status is the server's decision, so a bot the server keeps in
 * maintenance never reads as running here.
 */
function BotStatusCard({ state, unreadable, busy, onChange }: {
    state: BotMaintenance | null;
    unreadable: boolean;
    busy: boolean;
    onChange: (enabled: boolean) => void;
}) {
    if (state === null) {
        return <section className="card bot-status-card">
            <h2>{ar.bot_status_title}</h2>
            <p className={unreadable ? 'alert alert-error' : 'empty'}>{unreadable ? ar.bot_status_unreadable : ar.loading}</p>
        </section>;
    }
    const view = botMaintenanceView(state);

    return <section className={`card bot-status-card bot-status-card--${view.status}`}>
        <div className="bot-status-line">
            <strong>{view.status === 'running' ? ar.bot_status_running : ar.bot_status_maintenance}</strong>
            {view.action === 'pause' && <button type="button" className="btn btn-danger" disabled={busy} onClick={() => onChange(true)}>{ar.bot_status_pause}</button>}
            {view.action === 'resume' && <button type="button" className="btn" disabled={busy} onClick={() => onChange(false)}>{ar.bot_status_resume}</button>}
        </div>
        {view.serverEnforced && <p className="alert alert-warn">{ar.bot_status_server_enforced}</p>}
        {view.status === 'maintenance' && <p className="sub">{ar.bot_status_admins_pass}</p>}
        {state.changedAt !== null && <p className="sub">{ar.bot_status_changed} {state.changedAt.slice(0, 16).replace('T', ' ')}{state.changedBy !== null ? ` — ${state.changedBy}` : ''}</p>}
    </section>;
}
