import { FormEvent, useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { acceptInvite, fetchInvite, InvitePreview } from '../api/auth';
import { useAuth } from '../state/AuthContext';
import { friendlyMessage } from '../api/client';
import { AuthLayout } from '../components/AuthLayout';
import { ar } from '../i18n/ar';

export function InviteAcceptPage() {
    const [params] = useSearchParams();
    const token = params.get('t') ?? '';
    const navigate = useNavigate();
    const { refresh } = useAuth();

    const [preview, setPreview] = useState<InvitePreview | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [password, setPassword] = useState('');
    const [confirm, setConfirm] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!token) {
            setLoadError(ar.invite_invalid);
            return;
        }
        fetchInvite(token)
            .then(setPreview)
            .catch(() => setLoadError(ar.invite_invalid));
    }, [token]);

    async function onSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);

        if (password !== confirm) {
            setError(ar.password_mismatch);
            return;
        }

        setBusy(true);
        try {
            await acceptInvite(token, password, confirm);
            await refresh();
            // After invite acceptance the user has no 2FA yet → setup page.
            navigate('/setup-2fa', { replace: true });
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            if (status === 422) {
                setError(friendlyMessage(err, ar.password_too_weak));
            } else if (status === 410) {
                setError(ar.invite_invalid);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setBusy(false);
        }
    }

    if (loadError) {
        return (
            <AuthLayout title={ar.invite_title}>
                <div className="alert alert-error">{loadError}</div>
            </AuthLayout>
        );
    }
    if (!preview) {
        return (
            <AuthLayout title={ar.invite_title}>
                <p className="footer-note">{ar.loading}</p>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout title={ar.invite_title} subtitle={ar.invite_subtitle}>
                {error && <div className="alert alert-error">{error}</div>}

                <form onSubmit={onSubmit} noValidate>
                    <div className="field">
                        <label>{ar.email}</label>
                        <input type="email" value={preview.email} disabled />
                    </div>
                    <div className="field">
                        <label htmlFor="pw">{ar.new_password}</label>
                        <input
                            id="pw"
                            type="password"
                            autoComplete="new-password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            required
                        />
                        <p className="hint">{ar.password_too_weak}</p>
                    </div>
                    <div className="field">
                        <label htmlFor="pwc">{ar.confirm_password}</label>
                        <input
                            id="pwc"
                            type="password"
                            autoComplete="new-password"
                            value={confirm}
                            onChange={(e) => setConfirm(e.target.value)}
                            required
                        />
                    </div>
                    <button type="submit" className="btn" disabled={busy}>
                        {busy ? <><span className="spinner"></span>{ar.creating}</> : ar.create_account}
                    </button>
                </form>
        </AuthLayout>
    );
}
