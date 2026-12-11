import { useState } from 'react';
import {
    applyAccountBulkEdit,
    previewAccountBulkEdit,
    type AccountCapabilities,
    type BulkBeforeGroup,
    type BulkEditRequest,
    type BulkNamed,
    type BulkNotes,
    type BulkPreview,
    type BulkResult,
} from '../api/accounts';
import { type BulkOperation, type SelectedAccount } from '../api/accountSelection';
import { friendlyMessage } from '../api/client';
import { isOutcomeUnknown } from '../api/errors';
import { planPriceLabel, type CommercialPlanOption } from '../api/planChangeWarnings';
import { serviceStatusOptions } from '../api/serviceStatusContract';
import { ar } from '../i18n/ar';
import { BillingAccountEffect, DueDateEffect, PlanEffect } from './AccountBulkEffects';
import { HierarchyPicker, type HierarchySelection } from './HierarchyPicker';
import { Select } from './Select';

/** The bar's label for each operation, and the dialog's title. */
export const BULK_OPERATION_LABEL: Record<BulkOperation, string> = {
    service_status: ar.accounts_bulk_op_service_status,
    location: ar.accounts_bulk_op_location,
    ownership_type: ar.accounts_bulk_op_ownership_type,
    account_type: ar.accounts_bulk_op_account_type,
    financial_status: ar.accounts_bulk_op_financial_status,
    notes: ar.accounts_bulk_op_notes,
    due_date: ar.accounts_bulk_op_due_date,
    billing_account: ar.accounts_bulk_op_billing_account,
    plan: ar.accounts_bulk_op_plan,
};

const WILL: Record<BulkOperation, string> = {
    service_status: ar.accounts_bulk_will_service_status,
    location: ar.accounts_bulk_will_location,
    ownership_type: ar.accounts_bulk_will_ownership_type,
    account_type: ar.accounts_bulk_will_account_type,
    financial_status: ar.accounts_bulk_will_financial_status,
    notes: ar.accounts_bulk_will_notes,
    due_date: ar.accounts_bulk_will_due_date,
    billing_account: ar.accounts_bulk_will_billing_account,
    plan: ar.accounts_bulk_will_plan,
};

type NotesMode = BulkNotes['mode'];

const NOTES_MODES: { mode: NotesMode; label: string; hint: string }[] = [
    { mode: 'append', label: ar.accounts_bulk_notes_append, hint: ar.accounts_bulk_notes_append_hint },
    { mode: 'replace', label: ar.accounts_bulk_notes_replace, hint: ar.accounts_bulk_notes_replace_hint },
    { mode: 'clear', label: ar.accounts_bulk_notes_clear, hint: ar.accounts_bulk_notes_clear_hint },
];

/** The one financial status the invoice reads (InvoicePopulation::FREE). */
const FREE = ar.accounts_bulk_financial_free;

/** The one-row notes endpoint's ceiling, which a bulk note may not pass either. */
const NOTES_MAX = 5000;

/** Why a row refuses, in words — the reason its own one-row edit would give. */
const ROW_REASON: Record<string, string> = {
    service_status_blocked_serial_present: ar.accounts_bulk_reason_service_status_blocked_serial_present,
    service_status_blocked_activated: ar.accounts_bulk_reason_service_status_blocked_activated,
    service_status_blocked_active_job: ar.accounts_bulk_reason_service_status_blocked_active_job,
    relocation_blocked_active_job: ar.accounts_bulk_reason_relocation_blocked_active_job,
    relocation_blocked_reserved: ar.accounts_bulk_reason_relocation_blocked_reserved,
    notes_too_long: ar.accounts_bulk_reason_notes_too_long,
    notes_changed_since_preview: ar.accounts_bulk_reason_notes_changed_since_preview,
    billing_account_reservation_holding: ar.accounts_bulk_reason_billing_account_reservation_holding,
    account_plan_change_busy: ar.accounts_bulk_reason_account_plan_change_busy,
    account_plan_configuration_owned: ar.accounts_bulk_reason_account_plan_configuration_owned,
    account_plan_change_stale: ar.accounts_bulk_reason_account_plan_change_stale,
};

const NO_LOCATION: HierarchySelection = { classification_id: null, entity_id: null, distribution_place_id: null };

type Props = {
    operation: BulkOperation;
    ids: number[];
    capabilities: AccountCapabilities;
    ownershipTypes: string[];
    /** The `type` values already in use, offered as one-click choices. */
    accountTypes?: string[];
    /** The financial statuses already in use (only for somebody who may see them). */
    financialStatuses?: string[];
    /** The plans a bulk plan change may set (only for somebody offered it). */
    planOptions?: CommercialPlanOption[];
    onClose: () => void;
    onApplied: (result: BulkResult) => void;
    /** Chosen accounts the server last said it would not take: named, until removed. */
    unavailable?: SelectedAccount[];
    /** Asks the server which chosen accounts are gone; resolves to how many. */
    onCheckAvailability?: () => Promise<number>;
    onRemoveUnavailable?: () => void;
};

/** The refusal for a selection naming an id that is gone or out of scope — said without saying which. */
const isNotFound = (err: unknown): boolean =>
    (err as { response?: { status?: number; data?: { code?: string } } })?.response?.data?.code === 'account_not_found';

/**
 * One change to the selected rows: choose the value, read the server's
 * preview, confirm. The preview is the server's reading of the rows NOW; the
 * confirmation sends the same change again and the server decides every row
 * again, so nothing here is trusted as an authorization. A refusal keeps the
 * dialog — and the page keeps the selection — so nobody re-selects 40 rows.
 */
export function AccountBulkDialog({
    operation, ids, capabilities, ownershipTypes, accountTypes = [], financialStatuses = [], planOptions = [], onClose, onApplied,
    unavailable = [], onCheckAvailability, onRemoveUnavailable,
}: Props) {
    const [status, setStatus] = useState('');
    const [location, setLocation] = useState<HierarchySelection>(NO_LOCATION);
    const [ownership, setOwnership] = useState('');
    const [accountType, setAccountType] = useState('');
    const [financial, setFinancial] = useState('');
    const [notesMode, setNotesMode] = useState<NotesMode>('append');
    const [notesText, setNotesText] = useState('');
    const [dueDate, setDueDate] = useState('');
    const [billingAccount, setBillingAccount] = useState('');
    const [planId, setPlanId] = useState('');
    const change = request();
    /*
     * Bind a preview to the whole request, not only the selected ids. Fields
     * remain editable while the preview is loading: an older response may
     * arrive after edited() cleared it. Its captured key cannot match the new
     * value, so it cannot show old warnings beside a different apply target.
     * The selection is included for the same late-availability-response rule.
     */
    const requestKey = JSON.stringify([ids, change]);
    const [reviewed, setReviewed] = useState<{ key: string; preview: BulkPreview } | null>(null);
    const preview = reviewed !== null && reviewed.key === requestKey ? reviewed.preview : null;
    /** Captures the identity of the render that sent the request. */
    const setPreview = (next: BulkPreview | null): void => setReviewed(next === null ? null : { key: requestKey, preview: next });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    /**
     * `account_not_found` refuses the whole selection without saying which
     * account; the server's selection read says which, and the dialog names
     * them with a way to take them out. Anything else is said as it was.
     */
    async function explain(err: unknown): Promise<void> {
        if (isNotFound(err) && onCheckAvailability !== undefined && await onCheckAvailability() > 0) {
            setPreview(null);
            setError(null);
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }
    const title = ar.accounts_bulk_title
        .replace(':operation', BULK_OPERATION_LABEL[operation])
        .replace(':count', ids.length.toLocaleString('ar'));

    /** The change as the server takes it, or null while the value is incomplete. */
    function request(): BulkEditRequest | null {
        switch (operation) {
            case 'service_status':
                return status === '' ? null : { operation, value: status };
            case 'location':
                // The Place may stay empty: the rows then belong to the Entity
                // as a whole. Classification and Entity are still required.
                return location.classification_id !== null && location.entity_id !== null
                    ? { operation, value: { classification_id: location.classification_id, entity_id: location.entity_id, distribution_place_id: location.distribution_place_id } }
                    : null;
            case 'ownership_type':
                return { operation, value: ownership.trim() === '' ? null : ownership.trim() };
            case 'account_type':
                return { operation, value: accountType.trim() === '' ? null : accountType.trim() };
            case 'financial_status':
                return { operation, value: financial.trim() === '' ? null : financial.trim() };
            case 'notes':
                // Append and replace need text: a blank one is not a clear the
                // operator chose, so the change is simply not ready yet.
                if (notesMode === 'clear') return { operation, value: { mode: 'clear' } };
                return notesText.trim() === '' ? null : { operation, value: { mode: notesMode, text: notesText.trim() } };
            case 'due_date':
                return dueDate === '' ? null : { operation, value: dueDate };
            case 'billing_account':
                return billingAccount.trim() === '' ? null : { operation, value: billingAccount.trim() };
            case 'plan':
                return planId === '' ? null : { operation, value: Number(planId) };
        }
    }

    /** Any edit of the value invalidates a preview of the old one. */
    function edited(apply: () => void): void {
        apply();
        setPreview(null);
        setError(null);
    }

    async function runPreview(): Promise<void> {
        if (change === null) return;
        setBusy(true); setError(null);
        try { setPreview(await previewAccountBulkEdit(ids, change)); }
        catch (err) { await explain(err); }
        finally { setBusy(false); }
    }

    async function confirm(): Promise<void> {
        if (change === null || preview === null || !preview.can_apply || busy) return;
        setBusy(true); setError(null);
        try {
            onApplied(await applyAccountBulkEdit(ids, change, preview?.preview_token));
        } catch (err) {
            // A whole-request refusal names the rows: shown as the preview
            // shows them, and said once rather than twice.
            const rows = (err as { response?: { data?: { rows?: BulkPreview['blocked'] } } })?.response?.data?.rows;
            if (preview !== null && Array.isArray(rows) && rows.length > 0) {
                setPreview({ ...preview, blocked: rows, can_apply: false });
            } else if (isNotFound(err)) {
                await explain(err);
            } else if (isOutcomeUnknown(err) && preview !== null) {
                // No answer, or a 5xx: the edit may have landed. The preview
                // stays, so the retry is the same request — a set lands on
                // what is already there, an append on its token — never a
                // guess that nothing changed.
                setError(ar.accounts_bulk_outcome_unknown);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={title}>
            <div className="modal modal--wide account-bulk">
                <h3>{title}</h3>

                {preview === null ? (
                    <div className="account-bulk__value">
                        {operation === 'service_status' && (
                            <Select
                                label={ar.accounts_service_status}
                                value={status}
                                options={serviceStatusOptions(null)}
                                placeholder="—"
                                onChange={(next) => edited(() => setStatus(next ?? ''))}
                            />
                        )}
                        {operation === 'location' && (
                            <>
                                <p className="desc">{ar.accounts_bulk_location_hint}</p>
                                <HierarchyPicker
                                    value={location}
                                    onChange={(next) => edited(() => setLocation(next))}
                                    // A bulk move files rows into branches that exist; it never creates one.
                                    capabilities={{ ...capabilities, can_manage_classifications: false, can_manage_entities: false, can_manage_distribution_places: false }}
                                />
                            </>
                        )}
                        {operation === 'account_type' && (
                            <TextChoice
                                id="bulk-account-type"
                                label={ar.accounts_type}
                                hint={ar.accounts_bulk_account_type_hint}
                                value={accountType}
                                choices={accountTypes}
                                onChange={(next) => edited(() => setAccountType(next))}
                            />
                        )}
                        {operation === 'financial_status' && (
                            <TextChoice
                                id="bulk-financial-status"
                                label={ar.accounts_financial_status}
                                hint={ar.accounts_bulk_financial_hint}
                                value={financial}
                                // «مجاني» first: the one value billing reads.
                                choices={[FREE, ...financialStatuses.filter((s) => s.trim() !== FREE)]}
                                onChange={(next) => edited(() => setFinancial(next))}
                            />
                        )}
                        {operation === 'notes' && (
                            <div className="account-bulk__notes">
                                <fieldset className="account-bulk__modes">
                                    <legend>{ar.accounts_bulk_notes_mode}</legend>
                                    {NOTES_MODES.map((option) => (
                                        <label key={option.mode} className="choice">
                                            <input
                                                type="radio"
                                                name="bulk-notes-mode"
                                                value={option.mode}
                                                checked={notesMode === option.mode}
                                                onChange={() => edited(() => setNotesMode(option.mode))}
                                            />
                                            <span>{option.label}</span>
                                        </label>
                                    ))}
                                </fieldset>
                                <p className="desc">{NOTES_MODES.find((option) => option.mode === notesMode)?.hint}</p>
                                {notesMode !== 'clear' && (
                                    <div className="field">
                                        <label htmlFor="bulk-notes-text">{ar.accounts_bulk_notes_text}</label>
                                        <textarea
                                            id="bulk-notes-text"
                                            rows={4}
                                            maxLength={NOTES_MAX}
                                            value={notesText}
                                            onChange={(e) => edited(() => setNotesText(e.target.value))}
                                        />
                                    </div>
                                )}
                            </div>
                        )}
                        {operation === 'due_date' && (
                            <div className="field">
                                <label htmlFor="bulk-due-date">{ar.accounts_bulk_due_label}</label>
                                <input id="bulk-due-date" type="date" value={dueDate} onChange={(e) => edited(() => setDueDate(e.target.value))} />
                                <p className="desc">{ar.accounts_bulk_due_hint}</p>
                            </div>
                        )}
                        {operation === 'billing_account' && (
                            <div className="field">
                                <label htmlFor="bulk-billing-account">{ar.accounts_billing_account}</label>
                                <input
                                    id="bulk-billing-account"
                                    dir="ltr"
                                    value={billingAccount}
                                    maxLength={64}
                                    placeholder="bg.15.02"
                                    onChange={(e) => edited(() => setBillingAccount(e.target.value))}
                                />
                                <p className="desc">{ar.accounts_bulk_billing_account_hint}</p>
                            </div>
                        )}
                        {operation === 'plan' && (
                            <div className="field">
                                <label htmlFor="bulk-plan">{ar.accounts_bulk_plan_label}</label>
                                {planOptions.length === 0 ? (
                                    <p className="desc">{ar.plan_change_no_options}</p>
                                ) : (
                                    <Select
                                        id="bulk-plan"
                                        value={planId}
                                        placeholder={ar.plan_change_choose}
                                        options={planOptions.map((option) => ({ value: String(option.plan_id), label: `${option.plan_name} — ${planPriceLabel(ar, option.sell_price, option.currency)}` }))}
                                        onChange={(next) => edited(() => setPlanId(next))}
                                    />
                                )}
                                <p className="desc">{ar.accounts_bulk_plan_hint}</p>
                            </div>
                        )}
                        {operation === 'ownership_type' && (
                            <div className="field">
                                <label htmlFor="bulk-ownership">{ar.accounts_bulk_op_ownership_type}</label>
                                <input id="bulk-ownership" value={ownership} maxLength={120} onChange={(e) => edited(() => setOwnership(e.target.value))} />
                                <p className="desc">{ar.accounts_bulk_ownership_hint}</p>
                                {ownershipTypes.length > 0 && (
                                    <div className="chips">
                                        {ownershipTypes.slice(0, 12).map((type) => (
                                            <button key={type} type="button" className={`chip${ownership === type ? ' chip--active' : ''}`} onClick={() => edited(() => setOwnership(type))}>
                                                {type}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                ) : (
                    <BulkPreviewSummary operation={operation} preview={preview} />
                )}

                {unavailable.length > 0 && (
                    <div className="alert alert-warn account-bulk__unavailable" role="alert">
                        <p>{ar.accounts_bulk_unavailable.replace(':count', unavailable.length.toLocaleString('ar'))}</p>
                        <ul>
                            {unavailable.map((account) => <li key={account.id}><bdi className="accounts-mono">{account.account_number}</bdi></li>)}
                        </ul>
                        {onRemoveUnavailable !== undefined && (
                            <button type="button" className="btn btn-sm" disabled={busy} onClick={onRemoveUnavailable}>
                                {ar.accounts_selection_remove_unavailable.replace(':count', unavailable.length.toLocaleString('ar'))}
                            </button>
                        )}
                    </div>
                )}
                {error && <div className="alert alert-error" role="alert">{error}</div>}

                <div className="row">
                    <button type="button" className="btn btn-secondary" disabled={busy} onClick={onClose}>{ar.cancel}</button>
                    {preview === null ? (
                        <button type="button" className="btn" disabled={busy || change === null || unavailable.length > 0} onClick={() => void runPreview()}>
                            {ar.accounts_bulk_preview}
                        </button>
                    ) : (
                        <>
                            <button type="button" className="btn btn-ghost" disabled={busy} onClick={() => { setPreview(null); setError(null); }}>
                                {ar.accounts_bulk_back}
                            </button>
                            <button type="button" className="btn" disabled={busy || !preview.can_apply || unavailable.length > 0} onClick={() => void confirm()}>
                                {ar.accounts_bulk_confirm}
                            </button>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}

/** The server's preview, in sentences: how many, to what, from what, and anything refusing. */
function BulkPreviewSummary({ operation, preview }: { operation: BulkOperation; preview: BulkPreview }) {
    const count = (n: number) => n.toLocaleString('ar');

    return (
        <div className="account-bulk__preview" aria-live="polite">
            {preview.changes > 0 ? (
                <p className="account-bulk__headline">{WILL[operation].replace(':count', count(preview.changes))}</p>
            ) : (
                preview.blocked.length === 0 && <p className="account-bulk__headline">{ar.accounts_bulk_nothing}</p>
            )}

            <div className="account-bulk__target">
                {/* A move's headline already ends in «إلى:». */}
                {operation !== 'location' && <span className="muted">{ar.accounts_bulk_to} </span>}
                <TargetValue operation={operation} preview={preview} />
            </div>

            {preview.before.length > 0 && (
                <div className="account-bulk__before">
                    <span className="muted">{ar.accounts_bulk_from}{preview.before.length > 1 ? ` (${ar.accounts_bulk_from_many})` : ''}</span>
                    <ul>
                        {preview.before.map((group, index) => (
                            <li key={index}>
                                {beforeLabel(group)} — {count(group.count)}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {preview.billing && <BillingEffect billing={preview.billing} />}
            {preview.due_date && <DueDateEffect effect={preview.due_date} />}
            {preview.billing_account && <BillingAccountEffect effect={preview.billing_account} />}
            {preview.plan && <PlanEffect effect={preview.plan} />}

            {preview.unchanged > 0 && preview.changes > 0 && (
                <p className="desc">{ar.accounts_bulk_unchanged.replace(':count', count(preview.unchanged))}</p>
            )}

            {preview.blocked.length > 0 ? (
                <div className="alert alert-error account-bulk__blocked">
                    <strong>{ar.accounts_bulk_blocked_title}</strong>
                    <ul>
                        {preview.blocked.map((row) => (
                            <li key={row.account_id}>
                                <bdi className="accounts-mono">{row.account_number}</bdi> — {ROW_REASON[row.code] ?? ar.accounts_bulk_reason_other}
                            </li>
                        ))}
                    </ul>
                    <span>{ar.accounts_bulk_blocked_hint}</span>
                </div>
            ) : (
                preview.can_apply && <p className="desc">{ar.accounts_bulk_recheck}</p>
            )}
        </div>
    );
}

function TargetValue({ operation, preview }: { operation: BulkOperation; preview: BulkPreview }) {
    const target = preview.target as Record<string, unknown>;
    if (operation === 'location') {
        const named = (key: string) => (target[key] as BulkNamed)?.name ?? '—';
        return (
            <ul className="account-bulk__location">
                <li><span className="muted">{ar.accounts_classification}:</span> {named('classification')}</li>
                <li><span className="muted">{ar.accounts_entity}:</span> {named('entity')}</li>
                <li><span className="muted">{ar.accounts_distribution_place}:</span> {named('distribution_place')}</li>
            </ul>
        );
    }
    if (operation === 'notes') {
        const notes = target.notes as { mode: NotesMode; text: string | null };
        if (notes.mode === 'clear') return <strong>{ar.accounts_bulk_notes_will_clear}</strong>;
        return (
            <>
                <span>{notes.mode === 'append' ? ar.accounts_bulk_notes_will_append : ar.accounts_bulk_notes_will_replace}</span>
                <blockquote className="account-bulk__note">{notes.text}</blockquote>
            </>
        );
    }
    if (operation === 'due_date') {
        return <strong>{ar.accounts_bulk_due_target.replace(':date', String(target.due_date)).replace(':day', Number(target.payment_day).toLocaleString('ar'))}</strong>;
    }
    if (operation === 'plan') {
        const plan = target.plan as CommercialPlanOption;
        return <strong>{`${plan.plan_name} — ${planPriceLabel(ar, plan.sell_price, plan.currency)}`}</strong>;
    }
    const value = target[operation] as string | null | undefined;
    return <strong>{value ?? ar.accounts_bulk_empty_value}</strong>;
}

/**
 * What a financial status change does to money, said before it is confirmed:
 * «مجاني» is the one value the invoice reads, so only rows entering or leaving
 * it move an amount, and only on payments no issued invoice holds yet.
 */
function BillingEffect({ billing }: { billing: NonNullable<BulkPreview['billing']> }) {
    const count = (n: number) => n.toLocaleString('ar');
    const moves = billing.becomes_free > 0 || billing.stops_free > 0;

    return (
        <div className={`alert${moves ? ' alert-warn' : ''} account-bulk__billing`} role="note">
            <strong>{ar.accounts_bulk_billing_title}</strong>
            {moves ? (
                <ul>
                    {billing.becomes_free > 0 && <li>{ar.accounts_bulk_billing_becomes_free.replace(':count', count(billing.becomes_free))}</li>}
                    {billing.stops_free > 0 && <li>{ar.accounts_bulk_billing_stops_free.replace(':count', count(billing.stops_free))}</li>}
                    <li>{ar.accounts_bulk_billing_issued}</li>
                </ul>
            ) : (
                <p>{ar.accounts_bulk_billing_none}</p>
            )}
        </div>
    );
}

/** A free-text value with the values already in use as one-click choices. */
function TextChoice({ id, label, hint, value, choices, onChange }: {
    id: string;
    label: string;
    hint: string;
    value: string;
    choices: string[];
    onChange: (next: string) => void;
}) {
    const offered = choices.map((choice) => choice.trim()).filter((choice, index, all) => choice !== '' && all.indexOf(choice) === index).slice(0, 12);

    return (
        <div className="field">
            <label htmlFor={id}>{label}</label>
            <input id={id} value={value} maxLength={120} onChange={(e) => onChange(e.target.value)} />
            <p className="desc">{hint}</p>
            {offered.length > 0 && (
                <div className="chips">
                    {offered.map((choice) => (
                        <button key={choice} type="button" className={`chip${value.trim() === choice ? ' chip--active' : ''}`} onClick={() => onChange(choice)}>
                            {choice}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function beforeLabel(group: BulkBeforeGroup): string {
    if (group.other) return ar.accounts_bulk_other_values;
    if (group.notes !== undefined) return group.notes === 'written' ? ar.accounts_bulk_notes_written : ar.accounts_bulk_notes_empty;
    if ('classification' in group) {
        return [group.classification, group.entity, group.distribution_place].map((name) => name ?? '—').join(' › ');
    }

    if (group.payment_day !== undefined) {
        return ar.accounts_bulk_due_before.replace(':date', group.value ?? '—').replace(':day', group.payment_day ?? '—');
    }

    return group.value ?? ar.accounts_bulk_empty_value;
}
