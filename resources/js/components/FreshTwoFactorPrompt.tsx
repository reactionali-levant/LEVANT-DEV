import { useEffect, useRef, useState } from 'react';
import { challenge2FA } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { ar } from '../i18n/ar';

type Props = {
    /** Called once the session is verified again; the caller retries its write. */
    onVerified: () => void;
    onCancel: () => void;
};

/**
 * Re-verify the second factor without leaving the form.
 *
 * Account writes sit behind `2fa.fresh:15`. Every other page answers
 * `2fa_fresh_required` by navigating to /two-factor, which for a half-filled
 * account drawer threw the operator's typing away — and the drawer did not
 * even do that: it showed "re-verify and try again" with no way to. This asks
 * for the code in place through the same challenge endpoint the page uses, so
 * the form, and everything in it, stays where it is.
 */
export function FreshTwoFactorPrompt({ onVerified, onCancel }: Props) {
    const [mode, setMode] = useState<'totp' | 'recovery'>('totp');
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    // A challenge may finish after its drawer/confirmation was dismissed.
    // Authentication can complete, but it must not resurrect a cancelled write.
    const generation = useRef(0);
    const inFlight = useRef(false);
    const verified = useRef(onVerified);
    verified.current = onVerified;
    useEffect(() => () => { generation.current += 1; }, []);

    const verify = async () => {
        if (code.trim() === '' || inFlight.current) return;
        inFlight.current = true;
        const attempt = generation.current;
        setBusy(true);
        setError(null);
        try {
            const result = await challenge2FA(mode, code.trim());
            if (attempt !== generation.current) return;
            if (result.ok) {
                verified.current();
                return;
            }
            setError(ar.fresh2fa_invalid);
        } catch (err) {
            if (attempt === generation.current) setError(friendlyMessage(err, ar.fresh2fa_invalid));
        } finally {
            if (attempt === generation.current) {
                inFlight.current = false;
                setBusy(false);
            }
        }
    };

    return (
        <div className="alert alert-warn fresh-2fa" role="group" aria-labelledby="fresh-2fa-title">
            <p id="fresh-2fa-title"><strong>{ar.fresh2fa_title}</strong> {ar.fresh2fa_body}</p>
            <div className="field">
                <label htmlFor="fresh-2fa-code">{mode === 'totp' ? ar.fresh2fa_code : ar.fresh2fa_recovery_code}</label>
                <input
                    id="fresh-2fa-code"
                    autoFocus
                    autoComplete="one-time-code"
                    inputMode={mode === 'totp' ? 'numeric' : 'text'}
                    value={code}
                    onChange={(e) => setCode(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            void verify();
                        }
                    }}
                />
                {error && <p className="err" role="alert">{error}</p>}
            </div>
            <div className="row">
                <button type="button" className="btn btn-sm" disabled={busy || code.trim() === ''} onClick={() => void verify()}>
                    {busy ? ar.saving : ar.fresh2fa_verify_and_save}
                </button>
                <button
                    type="button"
                    className="btn btn-sm btn-ghost"
                    onClick={() => { setMode(mode === 'totp' ? 'recovery' : 'totp'); setCode(''); setError(null); }}
                >
                    {mode === 'totp' ? ar.fresh2fa_use_recovery : ar.fresh2fa_use_totp}
                </button>
                <button type="button" className="btn btn-sm btn-secondary" onClick={onCancel} disabled={busy}>{ar.cancel}</button>
            </div>
        </div>
    );
}
