import { useState } from 'react';
import type { SupplierHandoff } from '../api/requestCenter';
import { ar } from '../i18n/ar';

const REASON_TEXT_MAX = 500;

function answer(handoff: SupplierHandoff, positive: boolean): string {
    if (handoff.reasonCode === 'payment_due') {
        return positive ? ar.handoff_answer_payment_yes : ar.handoff_answer_payment_no;
    }

    return positive ? ar.handoff_answer_other_yes : ar.handoff_answer_other_no;
}

function reason(handoff: SupplierHandoff): string {
    return handoff.reasonCode === 'payment_due'
        ? ar.handoff_reason_payment_due
        : `${ar.handoff_reason_other}: ${handoff.reasonText ?? ''}`;
}

/** What a «✅» did to the request, or null when it says nothing worth drawing. */
function completionLine(handoff: SupplierHandoff): string | null {
    switch (handoff.completionOutcome) {
        case 'request_completed': return ar.handoff_completed_request;
        case 'account_not_matched': return ar.handoff_returned_account_not_matched;
        case 'draft_staged':
        case 'not_actionable': return ar.handoff_returned;
        default: return null;
    }
}

function deliveryWarning(delivery: string | null): string | null {
    switch (delivery) {
        case 'pending': return ar.handoff_delivery_pending;
        case 'failed': return ar.handoff_delivery_failed;
        case 'uncertain': return ar.handoff_delivery_uncertain;
        default: return null;
    }
}

/**
 * «إحالة للمورد» in the row's type cell: the question waiting on the supplier,
 * or the last answer they gave. Only the Operator's rows carry handoffs; for
 * any other row this renders nothing.
 */
export function SupplierHandoffNote({ handoffs }: { handoffs: SupplierHandoff[] }) {
    const latest = handoffs[0];
    if (latest === undefined) return null;

    if (latest.status === 'active') {
        const warning = deliveryWarning(latest.supplierDelivery);

        return (
            <div className="request-conversion-note">
                <strong>{ar.handoff_waiting}</strong>
                <span>{reason(latest)}</span>
                {latest.requestedBy !== null && <span>{ar.handoff_by(latest.requestedBy)}</span>}
                {latest.requestedAt !== null && <span>{ar.handoff_since(latest.requestedAt.slice(0, 16).replace('T', ' '))}</span>}
                {warning !== null && <span role="status">{warning}</span>}
            </div>
        );
    }

    if (latest.status === 'cancelled') {
        return (
            <div className="request-conversion-note request-conversion-note--settled">
                <strong>{ar.handoff_cancelled}</strong>
                <span>{reason(latest)}</span>
                {latest.decidedBy !== null && <span>{ar.handoff_cancelled_by(latest.decidedBy)}</span>}
            </div>
        );
    }

    const positive = latest.status === 'resolved';
    const completion = positive ? completionLine(latest) : null;

    return (
        <div className="request-conversion-note request-conversion-note--settled">
            <strong>{positive ? ar.handoff_resolved : ar.handoff_unresolved} {answer(latest, positive)}</strong>
            <span>{reason(latest)}</span>
            {latest.outcomeNote !== null && <span>{ar.handoff_supplier_note} {latest.outcomeNote}</span>}
            {completion !== null && <span>{completion}</span>}
        </div>
    );
}

/**
 * The question to put to the supplier. «عليه دفع» needs nothing more; «سبب
 * آخر» needs the words the supplier will read. Nothing is sent until submit,
 * and cancelling makes no request.
 */
export function SupplierHandoffModal({
    busy,
    onCancel,
    onSubmit,
}: {
    busy: boolean;
    onCancel: () => void;
    onSubmit: (reasonCode: 'payment_due' | 'other', reasonText: string) => void;
}) {
    const [reasonCode, setReasonCode] = useState<'payment_due' | 'other'>('payment_due');
    const [reasonText, setReasonText] = useState('');
    const trimmed = reasonText.trim();
    const ready = reasonCode === 'payment_due' || (trimmed.length > 0 && trimmed.length <= REASON_TEXT_MAX);

    return (
        <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="handoff-title">
            <div className="card modal-card">
                <h2 className="card-title" id="handoff-title">{ar.handoff_title}</h2>
                <p className="sub">{ar.handoff_hint}</p>
                <fieldset className="handoff-reasons">
                    <legend className="sr-only">{ar.handoff_title}</legend>
                    <label>
                        <input
                            type="radio"
                            name="handoff-reason"
                            checked={reasonCode === 'payment_due'}
                            onChange={() => setReasonCode('payment_due')}
                        />
                        {ar.handoff_reason_payment_due}
                    </label>
                    <label>
                        <input
                            type="radio"
                            name="handoff-reason"
                            checked={reasonCode === 'other'}
                            onChange={() => setReasonCode('other')}
                        />
                        {ar.handoff_reason_other}
                    </label>
                </fieldset>
                {reasonCode === 'other' && (
                    <label className="handoff-text">
                        <span>{ar.handoff_reason_text}</span>
                        <textarea
                            value={reasonText}
                            rows={3}
                            maxLength={REASON_TEXT_MAX}
                            autoFocus
                            placeholder={ar.handoff_reason_text_ph}
                            onChange={(e) => setReasonText(e.target.value)}
                        />
                    </label>
                )}
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem' }}>
                    <button
                        type="button"
                        className="btn btn-sm btn-primary"
                        disabled={busy || !ready}
                        onClick={() => onSubmit(reasonCode, trimmed)}
                    >
                        {ar.handoff_submit}
                    </button>
                    <button type="button" className="btn btn-sm" disabled={busy} onClick={onCancel}>
                        {ar.approvals_cancel}
                    </button>
                </div>
            </div>
        </div>
    );
}

/**
 * The confirmation before «إلغاء الإحالة للمورد»: one click must not cancel a
 * question the supplier may be working on. Says what it does and what it does
 * not — the request itself stays, and nobody is notified.
 */
export function WithdrawHandoffModal({
    busy,
    onCancel,
    onConfirm,
}: {
    busy: boolean;
    onCancel: () => void;
    onConfirm: () => void;
}) {
    return (
        <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="handoff-withdraw-title">
            <div className="card modal-card">
                <h2 className="card-title" id="handoff-withdraw-title">{ar.handoff_withdraw_title}</h2>
                <p className="sub">{ar.handoff_withdraw_body}</p>
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem' }}>
                    <button type="button" className="btn btn-sm btn-danger" disabled={busy} onClick={onConfirm}>
                        {ar.handoff_withdraw_confirm}
                    </button>
                    <button type="button" className="btn btn-sm" disabled={busy} onClick={onCancel} autoFocus>
                        {ar.approvals_cancel}
                    </button>
                </div>
            </div>
        </div>
    );
}
