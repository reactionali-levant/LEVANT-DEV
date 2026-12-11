import { FormEvent, useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { startPairing } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

type Stage = 'idle' | 'pending' | 'show';

/**
 * Pairing page. Calling /api/platform/pairing requires fresh-2FA — the API
 * will return 403 with code='2fa_fresh_required' if the session is stale,
 * and we route the user back through the challenge.
 */
export function PairingPage() {
    const navigate = useNavigate();

    const [stage, setStage] = useState<Stage>('idle');
    const [label, setLabel] = useState('');
    const [code, setCode] = useState('');
    const [remaining, setRemaining] = useState<number>(0);
    const [error, setError] = useState<string | null>(null);
    const tickRef = useRef<number | null>(null);

    useEffect(() => () => {
        if (tickRef.current) window.clearInterval(tickRef.current);
    }, []);

    function startCountdown(expiresAtIso: string) {
        const target = new Date(expiresAtIso).getTime();
        const tick = () => {
            const r = Math.max(0, Math.round((target - Date.now()) / 1000));
            setRemaining(r);
            if (r <= 0 && tickRef.current) {
                window.clearInterval(tickRef.current);
                tickRef.current = null;
            }
        };
        tick();
        if (tickRef.current) window.clearInterval(tickRef.current);
        tickRef.current = window.setInterval(tick, 1000);
    }

    async function onGenerate(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setStage('pending');
        try {
            const r = await startPairing(label || undefined);
            setCode(r.code);
            setStage('show');
            startCountdown(r.expires_at);
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;

            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/pair' } } });
                return;
            }

            setError(friendlyMessage(err, ar.generic_error));
            setStage('idle');
        }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.pair_title}</h1>
                    <p className="sub">{ar.pair_intro}</p>
                </div>
                <div className="page-actions">
                    <Link to="/tokens" className="btn btn-sm btn-secondary">{ar.pair_open_tokens}</Link>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <div className="two-col">
                <section className="card">
                    <h2>{stage === 'show' ? ar.pair_card_title : ar.pair_title}</h2>

                    {stage !== 'show' && (
                        <form onSubmit={onGenerate} noValidate>
                            <div className="field">
                                <label htmlFor="label">{ar.pair_label_optional}</label>
                                <input
                                    id="label"
                                    type="text"
                                    value={label}
                                    placeholder={ar.pair_label_placeholder}
                                    onChange={(e) => setLabel(e.target.value)}
                                    maxLength={64}
                                />
                            </div>
                            <button type="submit" className="btn" disabled={stage === 'pending'} style={{ width: 'auto' }}>
                                {stage === 'pending'
                                    ? <><span className="spinner"></span>{ar.pair_generating}</>
                                    : ar.pair_generate}
                            </button>
                        </form>
                    )}

                    {stage === 'show' && (
                        <>
                            <p className="desc">{ar.pair_code_label}</p>
                            <div style={{
                                textAlign: 'center',
                                fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
                                fontSize: '2.4rem',
                                fontWeight: 700,
                                letterSpacing: '0.4rem',
                                color: 'var(--teal)',
                                padding: '1rem .75rem',
                                background: 'var(--card-soft)',
                                border: '1px solid var(--line)',
                                borderRadius: 14,
                                userSelect: 'all',
                            }}>{code}</div>

                            <p className="footer-note" style={{ marginTop: '.65rem' }}>
                                {remaining > 0 ? ar.pair_expires_in(remaining) : ar.pair_expired}
                            </p>

                            <div className="page-actions" style={{ marginTop: '1rem' }}>
                                <button type="button" className="btn btn-sm" onClick={() => { setStage('idle'); setCode(''); setLabel(''); }}>
                                    {remaining > 0 ? ar.pair_done_close : ar.pair_again}
                                </button>
                            </div>
                        </>
                    )}
                </section>

                <section className="card">
                    <h2>{ar.hub_step1}</h2>
                    <ol className="ext-install-steps" style={{ paddingInlineStart: '1.25rem', margin: 0 }}>
                        <li>{ar.help_pair_steps[0]}</li>
                        <li>{ar.help_pair_steps[1]}</li>
                        <li>{ar.help_pair_steps[2]}</li>
                    </ol>
                </section>
            </div>
        </AppShell>
    );
}
