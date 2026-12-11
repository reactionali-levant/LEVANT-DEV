import { useCallback, useEffect, useState } from 'react';
import {
    EMPTY_SUPPLIER_TASKS,
    createSupplierTask,
    fetchSupplierTasks,
    withdrawSupplierTask,
    type SupplierTask,
    type SupplierTaskPage,
} from '../api/requestCenter';
import { errorCode, errorStatus, friendlyMessage, isFresh2faError } from '../api/client';
import { ar } from '../i18n/ar';

const NOTE_MAX = 500;

function typeLabel(type: SupplierTask['type']): string {
    return type === 'add_card' ? ar.supplier_task_type_add_card : ar.supplier_task_type_payment;
}

function statusLabel(status: SupplierTask['status']): string {
    switch (status) {
        case 'done': return ar.supplier_task_status_done;
        case 'not_done': return ar.supplier_task_status_not_done;
        case 'cancelled': return ar.supplier_task_status_cancelled;
        default: return ar.supplier_task_status_open;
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

/** A card-number refusal comes back as `errors.note = ['card_number']`. */
function isCardNumberRefusal(err: unknown): boolean {
    const errors = (err as { response?: { data?: { errors?: Record<string, unknown> } } })?.response?.data?.errors;
    const note = errors?.note;
    return Array.isArray(note) && note.includes('card_number');
}

/**
 * «طلبات المورد» on the Operator's view of the Request Center: what their
 * Classifications asked the supplier, and a new request. The server decides
 * everything — who may ask, which device, whether one is already waiting —
 * and an unknown device reads exactly like one outside the Operator's
 * Classifications.
 */
export function SupplierTasksPanel({ onFresh2faRequired }: { onFresh2faRequired: () => void }) {
    const [page, setPage] = useState<SupplierTaskPage>(EMPTY_SUPPLIER_TASKS);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [identifier, setIdentifier] = useState('');
    const [type, setType] = useState<SupplierTask['type']>('payment');
    const [note, setNote] = useState('');
    // The task whose «سحب الطلب» awaits a second press — never one click.
    const [confirming, setConfirming] = useState<string | null>(null);

    const load = useCallback(async (number: number) => {
        setLoading(true);
        try {
            setPage(await fetchSupplierTasks(number));
            setError(null);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void load(1);
    }, [load]);

    function reset() {
        setOpen(false);
        setIdentifier('');
        setType('payment');
        setNote('');
    }

    async function submit() {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            await createSupplierTask({ identifier: identifier.trim(), type, ...(note.trim() === '' ? {} : { note: note.trim() }) });
            reset();
            setNotice(ar.supplier_task_sent);
            await load(1);
        } catch (err) {
            if (isFresh2faError(err)) {
                onFresh2faRequired();
                return;
            }
            if (isCardNumberRefusal(err)) {
                setError(ar.supplier_task_card_number);
            } else if (errorCode(err) === 'entity_bound_disabled') {
                setError(ar.supplier_task_intake_off);
            } else if (errorStatus(err) === 404 && errorCode(err) === 'account_not_matched') {
                setError(ar.supplier_task_not_found);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setBusy(false);
        }
    }

    async function withdraw(id: string) {
        setConfirming(null);
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            await withdrawSupplierTask(id);
            setNotice(ar.supplier_task_withdrawn);
            await load(page.page);
        } catch (err) {
            if (isFresh2faError(err)) {
                onFresh2faRequired();
                return;
            }
            const refusal = errorStatus(err) === 409 && errorCode(err) === 'state_conflict'
                ? ar.supplier_task_withdraw_stale
                : friendlyMessage(err, ar.generic_error);
            // Reload first, then say why: `load()` clears the error when it
            // succeeds, so the refusal set before it never stayed on screen
            // (FE-13).
            await load(page.page);
            setError(refusal);
        } finally {
            setBusy(false);
        }
    }

    const ready = identifier.trim() !== '' && note.trim().length <= NOTE_MAX;

    return (
        <section className="card" style={{ marginTop: '1rem' }} aria-labelledby="supplier-tasks-title">
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '.5rem', flexWrap: 'wrap' }}>
                <h2 className="card-title" id="supplier-tasks-title">{ar.supplier_tasks_title}</h2>
                <button type="button" className="btn btn-sm btn-primary" disabled={busy || !page.canCreate} onClick={() => setOpen(true)}>
                    {ar.supplier_tasks_new}
                </button>
            </div>
            <p className="sub">{page.canCreate || loading ? ar.supplier_tasks_intro : ar.supplier_tasks_unavailable}</p>

            {notice !== null && <div className="alert alert-success" role="status">{notice}</div>}
            {error !== null && <div className="alert alert-error" role="alert">{error}</div>}

            {loading && <p className="sub">{ar.loading}</p>}
            {!loading && page.items.length === 0 && error === null && <p className="empty">{ar.supplier_tasks_empty}</p>}
            {!loading && page.items.length > 0 && (
                <ul className="supplier-tasks">
                    {page.items.map((task) => {
                        const warning = task.status === 'open' ? deliveryWarning(task.supplierDelivery) : null;
                        return (
                            <li key={task.id} className="request-conversion-note">
                                <strong>{typeLabel(task.type)} — {ar.supplier_task_account(task.accountNumber)}</strong>
                                <span>{statusLabel(task.status)}</span>
                                {task.note !== null && <span>{task.note}</span>}
                                {task.outcomeNote !== null && <span>{ar.supplier_task_reason} {task.outcomeNote}</span>}
                                {task.requestedBy !== null && <span>{ar.supplier_task_by(task.requestedBy)}</span>}
                                {task.requestedAt !== null && <span>{task.requestedAt.slice(0, 16).replace('T', ' ')}</span>}
                                {/* Who withdrew it, as a handoff's note says who cancelled it (FE-13). */}
                                {task.status === 'cancelled' && task.decidedBy !== null && <span>{ar.supplier_task_withdrawn_by(task.decidedBy)}</span>}
                                {task.status === 'cancelled' && task.decidedAt !== null && <span>{task.decidedAt.slice(0, 16).replace('T', ' ')}</span>}
                                {warning !== null && <span role="status">{warning}</span>}
                                {task.canWithdraw && confirming !== task.id && (
                                    <button type="button" className="btn btn-sm" disabled={busy} onClick={() => setConfirming(task.id)}>
                                        {ar.supplier_task_withdraw}
                                    </button>
                                )}
                                {task.canWithdraw && confirming === task.id && (
                                    <span role="group" aria-label={ar.supplier_task_withdraw_confirm_label} style={{ display: 'inline-flex', gap: '.5rem' }}>
                                        <button type="button" className="btn btn-sm btn-danger" disabled={busy} onClick={() => void withdraw(task.id)}>
                                            {ar.supplier_task_withdraw_confirm}
                                        </button>
                                        <button type="button" className="btn btn-sm" disabled={busy} onClick={() => setConfirming(null)}>
                                            {ar.approvals_cancel}
                                        </button>
                                    </span>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {page.lastPage > 1 && (
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '.5rem' }}>
                    <button type="button" className="btn btn-sm" disabled={loading || page.page <= 1} onClick={() => void load(page.page - 1)}>
                        {ar.pager_prev}
                    </button>
                    <button type="button" className="btn btn-sm" disabled={loading || page.page >= page.lastPage} onClick={() => void load(page.page + 1)}>
                        {ar.pager_next}
                    </button>
                </div>
            )}

            {open && (
                <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="supplier-task-title">
                    <div className="card modal-card">
                        <h2 className="card-title" id="supplier-task-title">{ar.supplier_tasks_new}</h2>
                        <p className="sub">{ar.supplier_tasks_intro}</p>
                        <label className="handoff-text">
                            <span>{ar.supplier_task_identifier}</span>
                            <input value={identifier} maxLength={64} autoFocus onChange={(e) => setIdentifier(e.target.value)} />
                        </label>
                        <fieldset className="handoff-reasons">
                            <legend className="sr-only">{ar.supplier_tasks_new}</legend>
                            <label>
                                <input type="radio" name="supplier-task-type" checked={type === 'payment'} onChange={() => setType('payment')} />
                                {ar.supplier_task_type_payment}
                            </label>
                            <label>
                                <input type="radio" name="supplier-task-type" checked={type === 'add_card'} onChange={() => setType('add_card')} />
                                {ar.supplier_task_type_add_card}
                            </label>
                        </fieldset>
                        <label className="handoff-text">
                            <span>{ar.supplier_task_note}</span>
                            <textarea value={note} rows={3} maxLength={NOTE_MAX} placeholder={ar.supplier_task_note_ph} onChange={(e) => setNote(e.target.value)} />
                        </label>
                        <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem' }}>
                            <button type="button" className="btn btn-sm btn-primary" disabled={busy || !ready} onClick={() => void submit()}>
                                {ar.supplier_task_submit}
                            </button>
                            <button type="button" className="btn btn-sm" disabled={busy} onClick={reset}>
                                {ar.approvals_cancel}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}
