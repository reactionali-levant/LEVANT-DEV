import { useEffect, useState } from 'react';
import {
    changeCommercialPlan,
    listCommercialPlanOptions,
    previewCommercialPlanChange,
    type CommercialPlanChangePreview,
    type CommercialPlanOption,
    type UnifiedAccount,
} from '../api/accounts';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { fillPlanChangeText, planChangeWarnings, planPriceLabel } from '../api/planChangeWarnings';
import { ar } from '../i18n/ar';
import { FreshTwoFactorPrompt } from './FreshTwoFactorPrompt';
import { Select } from './Select';

/**
 * What the section is doing, for the drawer that holds it.
 *
 * - `busy`: a review or a confirmation is on its way to the server. A
 *   confirmation may commit whatever happens to the page, and only its answer
 *   says whether the plan changed — so nothing may close the drawer before it
 *   arrives.
 * - `pending`: a plan is chosen, reviewed or waiting for the second factor,
 *   and nothing is in flight. Nothing is written yet; a deliberate «إلغاء»
 *   may leave, a stray Escape may not.
 */
export type PlanChangeActivity = 'idle' | 'pending' | 'busy';

/**
 * The drawer's one write at a time: its own save, or this plan change.
 * Taken synchronously by the handler that writes, so it holds whatever
 * started the write — a button, a form submit, a second-factor retry.
 */
export type DrawerWriteLock = {
    acquire: (kind: 'save' | 'plan') => boolean;
    release: (kind: 'save' | 'plan') => void;
};

/** Outside a drawer there is no other write to wait for. */
const NO_OTHER_WRITE: DrawerWriteLock = { acquire: () => true, release: () => undefined };

type Props = {
    account: UnifiedAccount;
    /** The change landed; the caller refreshes what it lists. The drawer stays open. */
    onChanged?: () => void;
    onActivity?: (activity: PlanChangeActivity) => void;
    /** The drawer's lock; the drawer always passes it. */
    writeLock?: DrawerWriteLock;
    /** The drawer's own save is on its way: the confirmation waits for it. */
    saving?: boolean;
};

/**
 * The edit form's plan change.
 *
 * Its own action, not part of «حفظ»: it sets what LEVANT bills from, so it is
 * reviewed against the server's account of what it would do — the plans and
 * prices, which of this month's payments it reaches, and what Starlink last
 * read — and confirmed on that, never on what this component assumes.
 */
export function AccountPlanChangeSection({ account, onChanged, onActivity, writeLock = NO_OTHER_WRITE, saving = false }: Props) {
    const [options, setOptions] = useState<CommercialPlanOption[] | null>(null);
    const [choice, setChoice] = useState('');
    const [preview, setPreview] = useState<CommercialPlanChangePreview | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [done, setDone] = useState(false);
    const [needsFresh2fa, setNeedsFresh2fa] = useState(false);
    // The plan the account is on as far as this drawer knows — moved on a
    // successful change so the next choice is offered from the right plan.
    const [current, setCurrent] = useState(account.commercial_plan ? { id: account.commercial_plan.id, name: account.commercial_plan.name_ar } : null);

    useEffect(() => {
        let live = true;
        listCommercialPlanOptions(account.id)
            .then((loaded) => { if (live) setOptions(loaded); })
            .catch((err) => { if (live) { setOptions([]); setError(friendlyMessage(err, ar.combobox_load_failed)); } });

        return () => { live = false; };
    }, [account.id]);

    const choices = (options ?? []).filter((option) => option.plan_id !== current?.id);

    /*
     * The drawer's close guard did not know about this section: Escape on a
     * clean form, ×, and «إلغاء» all closed the drawer while the confirmation
     * PUT was still out — the plan changed, and nobody was there to be told.
     */
    // A chosen plan covers every pending moment: a review and its second-factor
    // prompt only ever stand on a choice, and a landed change clears it.
    const activity: PlanChangeActivity = busy ? 'busy' : choice !== '' ? 'pending' : 'idle';
    useEffect(() => { onActivity?.(activity); }, [activity, onActivity]);

    const review = async () => {
        if (choice === '' || busy) return;
        setBusy(true);
        setError(null);
        setDone(false);
        try {
            setPreview(await previewCommercialPlanChange(account.id, Number(choice)));
        } catch (err) {
            setPreview(null);
            setError(friendlyMessage(err, ar.plan_change_failed));
        } finally {
            setBusy(false);
        }
    };

    const confirm = async () => {
        if (preview === null || busy) return;
        // Not beside the drawer's save: that save closes the drawer on
        // success, and the plan's answer would have nobody to reach. The
        // reviewed change stays; it is confirmed again once the save is done.
        if (!writeLock.acquire('plan')) {
            setError(ar.plan_change_wait_for_save);
            return;
        }
        setBusy(true);
        setError(null);
        try {
            await changeCommercialPlan(preview);
            setCurrent({ id: preview.target.plan_id, name: preview.target.plan_name });
            setPreview(null);
            setChoice('');
            setDone(true);
            onChanged?.();
        } catch (err) {
            if (isFresh2faError(err)) {
                // Nothing was written; the reviewed change is confirmed again once verified.
                setNeedsFresh2fa(true);
                return;
            }
            const code = (err as { response?: { data?: { code?: string } } }).response?.data?.code;
            // A plan or price that moved since the warning is reviewed again,
            // never confirmed on facts that no longer hold.
            if (code === 'account_plan_change_stale') setPreview(null);
            setError(friendlyMessage(err, ar.plan_change_failed));
        } finally {
            setBusy(false);
            writeLock.release('plan');
        }
    };

    return (
        <section className="plan-change" aria-labelledby="plan-change-title">
            <h4 id="plan-change-title">{ar.plan_change_title}</h4>
            <p>
                <strong>{ar.plan_change_current}:</strong> {current?.name ?? ar.plan_change_none}
            </p>
            <p className="hint">{ar.plan_change_saved_separately}</p>

            {options !== null && choices.length === 0 && error === null && <p className="hint">{ar.plan_change_no_options}</p>}
            {choices.length > 0 && (
                <div className="row plan-change__pick">
                    <div className="field">
                        <label htmlFor="plan_change_target">{ar.plan_change_target}</label>
                        <Select
                            id="plan_change_target"
                            value={choice}
                            placeholder={ar.plan_change_choose}
                            options={choices.map((option) => ({ value: String(option.plan_id), label: `${option.plan_name} — ${planPriceLabel(ar, option.sell_price, option.currency)}` }))}
                            onChange={(next) => { setNeedsFresh2fa(false); setChoice(next); setPreview(null); setDone(false); }}
                        />
                    </div>
                    <button type="button" className="btn btn-secondary" onClick={review} disabled={choice === '' || busy}>
                        {ar.plan_change_review}
                    </button>
                </div>
            )}

            {error && <div className="alert alert-error" role="alert">{error}</div>}
            {done && <div className="alert alert-success" role="status">{ar.plan_change_done}</div>}
            {needsFresh2fa && (
                <FreshTwoFactorPrompt
                    onVerified={() => { setNeedsFresh2fa(false); void confirm(); }}
                    onCancel={() => setNeedsFresh2fa(false)}
                />
            )}

            {preview && (
                <div className="alert alert-warn plan-change__warning" role="alert" aria-labelledby="plan-change-warning-title">
                    <p id="plan-change-warning-title"><strong>{ar.plan_change_warning_title}</strong></p>
                    <p>
                        <strong>{ar.plan_change_account}:</strong>{' '}
                        {[preview.account.account_number, preview.account.acc_number, preview.account.account_name].filter(Boolean).join(' — ')}
                    </p>
                    <p>{fillPlanChangeText(ar.plan_change_from_to, {
                        from: preview.current?.plan_name ?? ar.plan_change_none,
                        from_price: planPriceLabel(ar, preview.current?.sell_price ?? null, preview.current?.currency ?? null),
                        to: preview.target.plan_name,
                        to_price: planPriceLabel(ar, preview.target.sell_price, preview.target.currency),
                    })}</p>
                    <ul>
                        {planChangeWarnings(ar, preview).map((line) => <li key={line}>{line}</li>)}
                    </ul>
                    <div className="row">
                        <button type="button" className="btn btn-secondary" onClick={() => { setNeedsFresh2fa(false); setPreview(null); }} disabled={busy}>{ar.cancel}</button>
                        <button type="button" className="btn" onClick={confirm} disabled={busy || saving}>
                            {busy ? ar.plan_change_confirming : ar.plan_change_confirm}
                        </button>
                    </div>
                </div>
            )}
        </section>
    );
}
