import { FormEvent, useState } from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { loginRequest } from '../api/auth';
import { useAuth } from '../state/AuthContext';
import { friendlyMessage } from '../api/client';
import { safeInternalPath } from '../api/safeInternalPath';
import { AuthLayout } from '../components/AuthLayout';
import { ar } from '../i18n/ar';

type LocationState = { from?: { pathname?: string } };

export function LoginPage() {
    const { user, refresh } = useAuth();
    const navigate = useNavigate();
    const location = useLocation();
    const state = (location.state as LocationState | null) ?? null;

    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    if (user) {
        return <Navigate to="/dashboard" replace />;
    }

    async function onSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setBusy(true);
        try {
            const result = await loginRequest(email, password);
            await refresh();
            /*
             * `state.from.pathname` is the address bar, so it is attacker-
             * supplied: a visitor sent to `/\evil.example` while logged out is
             * bounced here by RequireAuth carrying that path, and navigating
             * back to it lands them off-site in the second after they typed
             * their password. `safeInternalPath` refuses anything that is not a
             * single-slash internal path; the two 2FA destinations are literals
             * and need no guarding.
             */
            const dest = result.next === 'setup_2fa'
                ? '/setup-2fa'
                : result.next === 'challenge_2fa'
                    ? '/two-factor'
                    : safeInternalPath(state?.from?.pathname, '/dashboard');
            navigate(dest, { replace: true });
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            if (status === 429) {
                setError(friendlyMessage(err, ar.too_many_attempts));
            } else if (status === 422) {
                setError(friendlyMessage(err, ar.bad_credentials));
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setBusy(false);
        }
    }

    return (
        <AuthLayout title={ar.login_title}>
                {error && <div className="alert alert-error">{error}</div>}

                <form onSubmit={onSubmit} noValidate>
                    <div className="field">
                        <label htmlFor="email">{ar.email}</label>
                        <input
                            id="email"
                            type="email"
                            autoComplete="username"
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            required
                            autoFocus
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="password">{ar.password}</label>
                        <input
                            id="password"
                            type="password"
                            autoComplete="current-password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            required
                        />
                    </div>
                    <button type="submit" className="btn" disabled={busy}>
                        {busy ? <><span className="spinner"></span>{ar.signing_in}</> : ar.sign_in}
                    </button>
                </form>
        </AuthLayout>
    );
}
