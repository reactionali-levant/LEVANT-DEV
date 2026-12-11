import { FormEvent, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    changeOwnPassword, fetchProfileSecurity, ProfileSecurity,
    regenerateRecoveryCodes, updateOwnProfile,
} from '../api/auth';
import { useAuth } from '../state/AuthContext';
import { can } from '../api/workspaceContract';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

/**
 * Self-service security page.
 *
 *   - View account basics + 2FA status.
 *   - Change own password (server requires fresh 2FA via the route stack).
 *   - Regenerate recovery codes.
 *   - Disable / re-enrol 2FA (delegated to the existing 2fa pages).
 */
export function ProfileSecurityPage() {
    const navigate = useNavigate();
    const { user: me, refresh: refreshAuth, workspace } = useAuth();
    // Server-computed, never inferred from a role name here. The three
    // paired-device endpoints enforce the same permission, so this only
    // keeps somebody off a card that would 403 — it is not the guard.
    const canManagePairedDevices = can(workspace, 'can_manage_paired_devices');
    const [data, setData] = useState<ProfileSecurity | null>(null);
    const [error, setError] = useState<string | null>(null);

    const [nameDraft, setNameDraft] = useState('');
    const [nameBusy, setNameBusy] = useState(false);
    const [nameSaved, setNameSaved] = useState(false);

    const [pwCurrent, setPwCurrent] = useState('');
    const [pwNew,     setPwNew]     = useState('');
    const [pwConfirm, setPwConfirm] = useState('');
    const [pwBusy,    setPwBusy]    = useState(false);
    const [pwOk,      setPwOk]      = useState(false);
    const [pwFieldErrors, setPwFieldErrors] = useState<Record<string, string>>({});

    const [regen,         setRegen]         = useState<string[] | null>(null);
    const [regenBusy,     setRegenBusy]     = useState(false);

    async function load() {
        try {
            const r = await fetchProfileSecurity();
            setData(r);
            setNameDraft(r.user.name);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    }
    useEffect(() => { void load(); }, []);

    async function onSaveName(e: FormEvent) {
        e.preventDefault();
        if (!data) return;
        const trimmed = nameDraft.trim();
        if (trimmed === '' || trimmed === data.user.name) return;
        setNameSaved(false);
        setError(null);
        setNameBusy(true);
        try {
            await updateOwnProfile(trimmed);
            await refreshAuth(); // sync sidebar / topbar greeting
            await load();
            setNameSaved(true);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setNameBusy(false);
        }
    }

    async function onChangePassword(e: FormEvent) {
        e.preventDefault();
        setPwOk(false);
        setPwFieldErrors({});
        setError(null);
        setPwBusy(true);
        try {
            await changeOwnPassword(pwCurrent, pwNew, pwConfirm);
            setPwOk(true);
            setPwCurrent(''); setPwNew(''); setPwConfirm('');
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            const errors = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors;

            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/profile/security' } } });
                return;
            }
            if (errors) {
                const flat: Record<string, string> = {};
                for (const [k, msgs] of Object.entries(errors)) flat[k] = msgs[0];
                setPwFieldErrors(flat);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setPwBusy(false);
        }
    }

    async function onRegen() {
        setError(null);
        setRegenBusy(true);
        try {
            const codes = await regenerateRecoveryCodes();
            setRegen(codes);
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/profile/security' } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setRegenBusy(false);
        }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.pse_title}</h1>
                    <p className="sub">{ar.pse_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {!data && !error && <p className="empty">{ar.loading}</p>}

            {data && (
                <>
                    {/* Editable display name (self-serve) */}
                    <section className="section-card">
                        <h2>{ar.profile_my_name_card}</h2>
                        <p className="desc">{ar.profile_my_name_intro}</p>
                        {nameSaved && <div className="alert alert-success">{ar.saved}</div>}
                        <form onSubmit={onSaveName} noValidate style={{ maxWidth: 520 }}>
                            <div className="field">
                                <label>{ar.field_name}</label>
                                <input type="text" value={nameDraft} maxLength={120}
                                       onChange={(e) => { setNameDraft(e.target.value); setNameSaved(false); }} />
                            </div>
                            <button type="submit" className="btn btn-sm" style={{ width: 'auto' }}
                                    disabled={nameBusy || nameDraft.trim() === '' || nameDraft.trim() === data.user.name}>
                                {nameBusy ? ar.saving : ar.save_btn}
                            </button>
                        </form>
                    </section>

                    {/* Account basics (read-only) */}
                    <section className="section-card">
                        <h2>{ar.pse_card_account}</h2>
                        <dl className="kv">
                            <dt>{ar.email}</dt><dd><code>{data.user.email}</code></dd>
                            <dt>{ar.admin_user_name}</dt><dd>{me?.name ?? data.user.name}</dd>
                            <dt>{ar.admin_user_last_login}</dt>
                            <dd>{data.user.last_login_at ? new Date(data.user.last_login_at).toLocaleString('ar') : '—'}</dd>
                        </dl>
                    </section>

                    {/* Password */}
                    <section className="section-card">
                        <h2>{ar.pse_card_password}</h2>
                        <p className="desc">{ar.pse_password_rule}</p>

                        {pwOk && <div className="alert" style={{ background: '#e7f5ec', borderColor: 'rgba(26,127,55,.3)', color: '#1a7f37' }}>{ar.pse_changed}</div>}

                        <form onSubmit={onChangePassword} noValidate style={{ maxWidth: 520 }}>
                            <div className="field">
                                <label>{ar.pse_field_current}</label>
                                <input type="password" value={pwCurrent} onChange={(e) => setPwCurrent(e.target.value)} required autoComplete="current-password" />
                                {pwFieldErrors.current_password && <div className="err" style={{ color: 'var(--danger)', fontSize: '.85rem', marginTop: '.25rem' }}>{ar.pse_password_wrong}</div>}
                            </div>
                            <div className="field">
                                <label>{ar.pse_field_new}</label>
                                <input type="password" value={pwNew} onChange={(e) => setPwNew(e.target.value)} required autoComplete="new-password" />
                                {pwFieldErrors.new_password && <div className="err" style={{ color: 'var(--danger)', fontSize: '.85rem', marginTop: '.25rem' }}>{pwFieldErrors.new_password}</div>}
                            </div>
                            <div className="field">
                                <label>{ar.pse_field_confirm}</label>
                                <input type="password" value={pwConfirm} onChange={(e) => setPwConfirm(e.target.value)} required autoComplete="new-password" />
                            </div>
                            <button type="submit" className="btn btn-sm" disabled={pwBusy} style={{ width: 'auto' }}>
                                {pwBusy ? ar.pse_changing : ar.pse_change_pw}
                            </button>
                        </form>
                    </section>

                    {/* 2FA */}
                    <section className="section-card">
                        <h2>{ar.pse_card_2fa}</h2>
                        <dl className="kv">
                            <dt>{ar.admin_user_status}</dt>
                            <dd>{data.two_factor.enrolled
                                ? <span className="badge badge-ok">{ar.pse_2fa_status_on}</span>
                                : <span className="badge badge-warn">{ar.pse_2fa_status_off}</span>}
                            </dd>
                            {data.two_factor.enrolled && (
                                <>
                                    <dt>—</dt>
                                    <dd style={{ color: 'var(--ink-soft)' }}>{ar.pse_2fa_remaining(data.two_factor.recovery_codes_remaining)}</dd>
                                </>
                            )}
                        </dl>

                        {regen && (
                            <div className="alert" style={{ marginTop: '.75rem' }}>
                                <strong>{ar.twofa_recovery_title}</strong>
                                <p className="desc">{ar.twofa_recovery_intro}</p>
                                <div className="recovery-grid">
                                    {regen.map((c) => <code key={c} className="recovery-code">{c}</code>)}
                                </div>
                                <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto', marginTop: '.5rem' }} onClick={() => setRegen(null)}>
                                    {ar.invite_close}
                                </button>
                            </div>
                        )}

                        <div className="page-actions" style={{ marginTop: '.75rem' }}>
                            {data.two_factor.enrolled
                                ? (
                                    <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }}
                                            onClick={onRegen} disabled={regenBusy}>
                                        {regenBusy ? ar.admin_disabling : ar.pse_2fa_regen}
                                    </button>
                                )
                                : (
                                    <Link to="/setup-2fa" className="btn btn-sm" style={{ width: 'auto' }}>
                                        {ar.pse_2fa_setup}
                                    </Link>
                                )}
                        </div>
                    </section>

                    {/* Sessions / paired devices — links to the existing tokens page.
                        Rendered unconditionally until a sender was found holding it:
                        the card was visible, and so were all three endpoints behind
                        it, including the one that mints an extension token. */}
                    {canManagePairedDevices && (
                        <section className="section-card">
                            <h2>{ar.tokens_title}</h2>
                            <p className="desc">{ar.dash_quick_devices}</p>
                            <Link to="/tokens" className="btn btn-sm btn-secondary" style={{ width: 'auto' }}>
                                {ar.tokens_title}
                            </Link>
                        </section>
                    )}

                    {/* Danger zone — disable 2FA */}
                    {data.two_factor.enrolled && (
                        <section className="danger-zone">
                            <h3>{ar.danger_zone_title}</h3>
                            <p className="desc">{ar.danger_zone_intro}</p>
                            <Link to="/two-factor" className="btn btn-sm btn-danger-outline" style={{ width: 'auto' }}>
                                {ar.pse_2fa_disable}
                            </Link>
                        </section>
                    )}
                </>
            )}
        </AppShell>
    );
}
