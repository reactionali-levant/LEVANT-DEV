import { useEffect, useId, useRef, useState } from 'react';
import { ar } from '../../i18n/ar';

type Props = {
    label: string;
    /** The trigger's accessible name when its visible label is short («نشر»); it must contain the label. */
    triggerLabel?: string;
    /** What will happen, in a sentence that names the thing it happens to. */
    message: string;
    tone: 'danger' | 'neutral' | 'primary';
    disabled?: boolean;
    onConfirm: () => Promise<unknown>;
};

const TRIGGER = { danger: 'btn-danger-outline', neutral: 'btn-secondary', primary: '' };
const CONFIRM = { danger: 'btn-danger', neutral: '', primary: '' };

/**
 * A state change that asks first, in the page rather than in a browser dialog.
 *
 * The plans page archived through `window.confirm` and removed mappings and
 * block rules with no question at all, from buttons sitting in the same row as
 * «حفظ». A native dialog also says nothing about WHICH plan; this names it,
 * and it keeps the question beside the button that raised it.
 */
export function ConfirmAction({ label, triggerLabel, message, tone, disabled = false, onConfirm }: Props) {
    const [asking, setAsking] = useState(false);
    const confirmRef = useRef<HTMLButtonElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const asked = useRef(false);
    const messageId = useId();

    // Focus goes to the question when it opens, and back to the button that
    // raised it when it closes — answered, backed out of or escaped — so a
    // keyboard user is not dropped at the top of the page.
    useEffect(() => {
        if (asking) {
            asked.current = true;
            confirmRef.current?.focus();
        } else if (asked.current) {
            asked.current = false;
            triggerRef.current?.focus();
        }
    }, [asking]);

    if (!asking) {
        return (
            <button ref={triggerRef} type="button" className={`btn btn-sm ${TRIGGER[tone]}`.trim()} aria-label={triggerLabel} disabled={disabled} onClick={() => setAsking(true)}>
                {label}
            </button>
        );
    }

    return (
        <div
            className={`plan-confirm plan-confirm--${tone}`}
            role="alertdialog"
            aria-label={ar.plan_confirm_title}
            aria-describedby={messageId}
            onKeyDown={(event) => { if (event.key === 'Escape') setAsking(false); }}
        >
            <p id={messageId}>{message}</p>
            <div className="plan-confirm__actions">
                <button
                    ref={confirmRef}
                    type="button"
                    className={`btn btn-sm ${CONFIRM[tone]}`.trim()}
                    disabled={disabled}
                    onClick={() => { void onConfirm().finally(() => setAsking(false)); }}
                >
                    {ar.plan_confirm_go}: {label}
                </button>
                <button type="button" className="btn btn-sm btn-secondary" onClick={() => setAsking(false)}>{ar.plan_confirm_back}</button>
            </div>
        </div>
    );
}
