import { FormEvent, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { challenge2FA } from '../api/auth';
import { useAuth } from '../state/AuthContext';
import { friendlyMessage } from '../api/client';
import { AuthLayout } from '../components/AuthLayout';
import { ar } from '../i18n/ar';

type Mode = 'totp' | 'recovery';

export function TwoFactorChallengePage() {
    const { refresh } = useAuth();
    const navigate = useNavigate();

    const [mode, setMode] = useState<Mode>('totp');
    const [code, setCode] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    async function onSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setBusy(true);
        try {
            await challenge2FA(mode, code);
            await refresh();
            navigate('/dashboard', { replace: true });
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            setError(friendlyMessage(err, status === 429 ? ar.twofa_throttled : ar.twofa_invalid_code));
            setCode('');
            inputRef.current?.focus();
        } finally {
            setBusy(false);
        }
    }

    function switchMode() {
        setMode(mode === 'totp' ? 'recovery' : 'totp');
        setCode('');
        setError(null);
    }

    return (
        <AuthLayout title={ar.twofa_challenge_title} subtitle={ar.twofa_challenge_subtitle}>
                {error && <div className="alert alert-error">{error}</div>}

                <form onSubmit={onSubmit} noValidate>
                    <div className="field">
                        <label htmlFor="code">
                            {mode === 'totp' ? ar.twofa_code_label : ar.twofa_recovery_label}
                        </label>
                        <input
                            id="code"
                            ref={inputRef}
                            type="text"
                            inputMode={mode === 'totp' ? 'numeric' : 'text'}
                            autoComplete="one-time-code"
                            maxLength={mode === 'totp' ? 10 : 16}
                            value={code}
                            onChange={(e) => setCode(mode === 'totp'
                                ? e.target.value.replace(/\D/g, '')
                                : e.target.value)}
                            required
                            autoFocus
                        />
                    </div>
                    <button type="submit" className="btn" disabled={busy || code.length < (mode === 'totp' ? 6 : 8)}>
                        {busy ? <><span className="spinner"></span>{ar.twofa_verifying}</> : ar.twofa_verify}
                    </button>
                </form>

                <p className="footer-note">
                    <button type="button" className="link-btn" onClick={switchMode}>
                        {mode === 'totp' ? ar.twofa_use_recovery : ar.twofa_use_totp}
                    </button>
                </p>
        </AuthLayout>
    );
}
