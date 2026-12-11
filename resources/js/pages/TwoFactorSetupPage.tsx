import { FormEvent, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import QRCode from 'qrcode';
import { confirm2FASetup, start2FASetup } from '../api/auth';
import { useAuth } from '../state/AuthContext';
import { friendlyMessage } from '../api/client';
import { AuthLayout } from '../components/AuthLayout';
import { ar } from '../i18n/ar';

type Stage = 'loading' | 'show' | 'codes';

export function TwoFactorSetupPage() {
    const { refresh } = useAuth();
    const navigate = useNavigate();

    const [stage, setStage] = useState<Stage>('loading');
    const [secret, setSecret] = useState('');
    const [qrDataUrl, setQrDataUrl] = useState('');
    const [code, setCode] = useState('');
    const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        let cancelled = false;
        start2FASetup()
            .then(async (s) => {
                if (cancelled) return;
                setSecret(s.secret);
                const dataUrl = await QRCode.toDataURL(s.otpauth, { width: 192, margin: 1 });
                if (cancelled) return;
                setQrDataUrl(dataUrl);
                setStage('show');
            })
            .catch((err) => {
                const status = (err as { response?: { status?: number } })?.response?.status;
                if (status === 409) {
                    // Already enrolled — bounce to dashboard.
                    navigate('/dashboard', { replace: true });
                    return;
                }
                setError(friendlyMessage(err, ar.generic_error));
                setStage('show');
            });
        return () => { cancelled = true; };
    }, [navigate]);

    async function onConfirm(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setBusy(true);
        try {
            const codes = await confirm2FASetup(code);
            setRecoveryCodes(codes);
            setStage('codes');
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            setError(friendlyMessage(err, status === 429 ? ar.twofa_throttled : ar.twofa_invalid_code));
            setCode('');
            inputRef.current?.focus();
        } finally {
            setBusy(false);
        }
    }

    async function onDone() {
        await refresh();
        navigate('/dashboard', { replace: true });
    }

    if (stage === 'loading') {
        return <AuthLayout title={ar.twofa_setup_title}><p className="footer-note">{ar.loading}</p></AuthLayout>;
    }

    if (stage === 'codes') {
        return (
            <AuthLayout title={ar.twofa_recovery_title} subtitle={ar.twofa_recovery_intro} wide>
                    <div className="recovery-grid">
                        {recoveryCodes.map((c) => (
                            <code key={c} className="recovery-code">{c}</code>
                        ))}
                    </div>

                    <div style={{ display: 'flex', gap: '.5rem', marginTop: '1rem' }}>
                        <button type="button" className="btn" onClick={() => window.print()}>{ar.twofa_recovery_print}</button>
                        <button type="button" className="btn" onClick={onDone}>{ar.twofa_recovery_done}</button>
                    </div>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout title={ar.twofa_setup_title} wide>
                {error && <div className="alert alert-error">{error}</div>}

                <ol style={{ paddingInlineStart: '1.25rem', color: 'var(--ink-soft)', fontSize: '.92rem' }}>
                    <li>{ar.twofa_setup_step1}</li>
                    <li>{ar.twofa_setup_step2}</li>
                </ol>

                {qrDataUrl && (
                    <div style={{ display: 'flex', justifyContent: 'center', margin: '1rem 0' }}>
                        <img src={qrDataUrl} alt={ar.twofa_qr_alt} width={192} height={192} style={{ border: '1px solid var(--line)', borderRadius: 8 }} />
                    </div>
                )}

                <div className="field">
                    <label>{ar.twofa_secret_label}</label>
                    <input type="text" value={secret} readOnly onFocus={(e) => e.currentTarget.select()} />
                </div>

                <p style={{ color: 'var(--ink-soft)', fontSize: '.92rem' }}>{ar.twofa_setup_step3}</p>

                <form onSubmit={onConfirm} noValidate>
                    <div className="field">
                        <label htmlFor="code">{ar.twofa_code_label}</label>
                        <input
                            id="code"
                            ref={inputRef}
                            type="text"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={10}
                            value={code}
                            onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
                            required
                            autoFocus
                        />
                    </div>
                    <button type="submit" className="btn" disabled={busy || code.length < 6}>
                        {busy ? <><span className="spinner"></span>{ar.twofa_confirming}</> : ar.twofa_confirm}
                    </button>
                </form>
        </AuthLayout>
    );
}
