import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import {
    createAccount,
    updateAccount,
    type AccountCapabilities,
    type AccountWritePayload,
    type UnifiedAccount,
} from '../api/accounts';
import { accountEditPayload, sameValue } from '../api/accountEditContract';
import {
    editFinancialStatus,
    financialStatusControl,
    FREE_FINANCIAL_STATUS,
    isFreeFinancialStatus,
    toggleFreeFinancialStatus,
} from '../api/financialStatus';
import { inferDeviceType } from '../api/accountNumberInput';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { serviceStatusOptions } from '../api/serviceStatusContract';
import { escapeDecision } from '../lib/dialogKeyboard';
import { Select } from './Select';
import { ar } from '../i18n/ar';
import { AccountPlanChangeSection, type DrawerWriteLock, type PlanChangeActivity } from './AccountPlanChangeSection';
import { FreshTwoFactorPrompt } from './FreshTwoFactorPrompt';
import { HierarchyPicker, type HierarchySelection } from './HierarchyPicker';
import { useDialogKeyboard } from './useDialogKeyboard';

type Props = {
    account: UnifiedAccount | null;
    capabilities: AccountCapabilities;
    /** Existing distinct financial statuses, offered as free-text suggestions. */
    financialStatusSuggestions?: string[];
    onClose: () => void;
    onSaved: (account: UnifiedAccount) => void;
    /** A plan change landed from the drawer's own section; the drawer stays open. */
    onPlanChanged?: () => void;
};

type FieldErrors = Record<string, string>;

const EMPTY_HIERARCHY: HierarchySelection = {
    classification_id: null,
    entity_id: null,
    distribution_place_id: null,
};

/** Service error codes that belong next to a specific control. */
const CODE_TO_FIELD: Record<string, string> = {
    account_number_taken: 'account_number',
    invalid_account_number: 'account_number',
    invalid_device_type: 'device_type',
    entity_outside_classification: 'entity_id',
    place_outside_entity: 'distribution_place_id',
    distribution_place_required: 'distribution_place_id',
    classification_not_found: 'classification_id',
    classification_inactive: 'classification_id',
    entity_not_found: 'entity_id',
    entity_inactive: 'entity_id',
    distribution_place_not_found: 'distribution_place_id',
    service_status_not_approved: 'service_status',
    service_status_blocked_active_job: 'service_status',
    service_status_blocked_serial_present: 'service_status',
    service_status_blocked_activated: 'service_status',
};

/**
 * The human name of a field, for the error summary.
 *
 * Falls back to the field key only in the sense that it returns a generic
 * word — never the key itself, which is the same rule as everywhere else.
 */
function fieldLabel(field: string): string {
    const labels: Record<string, string> = {
        account_number: ar.accounts_account_number,
        device_type: ar.accounts_device_type,
        classification_id: ar.accounts_classification,
        entity_id: ar.accounts_entity,
        distribution_place_id: ar.accounts_distribution_place,
        account_name: ar.accounts_account_name,
        type: ar.accounts_type,
        serial_number: ar.accounts_serial,
        kit_number: ar.accounts_kit,
        ut_number: ar.accounts_ut,
        acc_number: ar.accounts_acc,
        service_status: ar.accounts_service_status,
        ownership_type: ar.accounts_ownership,
        payment_due_date: ar.accounts_payment_due,
        payment_date: ar.accounts_payment_date,
        financial_status: ar.accounts_financial_status,
        billing_account: ar.accounts_billing_account,
        ameen_code: ar.accounts_ameen_code,
    };

    return labels[field] ?? ar.form_error_field;
}

/**
 * One form for create and edit. Fields the viewer may not write are not
 * rendered at all — the server is authoritative, but showing a control that
 * always 403s is its own kind of lie.
 */
export function AccountFormDrawer({ account, capabilities, financialStatusSuggestions = [], onClose, onSaved, onPlanChanged }: Props) {
    const isEdit = account !== null;
    const [hierarchy, setHierarchy] = useState<HierarchySelection>(EMPTY_HIERARCHY);
    const [form, setForm] = useState<AccountWritePayload>({});
    /*
     * The free-text financial status the operator last had, kept so toggling
     * «مجاني» on and back off restores it instead of clearing it. The «مجاني»
     * value itself is never kept here — unchecking should reveal the OTHER
     * status, not re-propose free.
     */
    const [lastNonFreeStatus, setLastNonFreeStatus] = useState('');
    /*
     * What the drawer loaded, kept so a save can send the difference.
     *
     * The form used to post its whole hydrated record on every save. That made
     * three separate promises the endpoint could not keep: an account whose
     * hierarchy history left incomplete could not be edited at all, because the
     * partial trio read as a move; a field another workflow had changed since
     * the drawer opened was overwritten with the stale value this form loaded;
     * and every save re-asserted permissions the operator had no reason to
     * exercise. A PATCH that carries only what the operator touched has none of
     * those problems.
     */
    const [loaded, setLoaded] = useState<{ form: AccountWritePayload; hierarchy: HierarchySelection }>({
        form: {},
        hierarchy: EMPTY_HIERARCHY,
    });
    const [errors, setErrors] = useState<FieldErrors>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    // The 15-minute 2FA window lapsed mid-edit: ask for the code in place.
    const [needsFresh2fa, setNeedsFresh2fa] = useState(false);
    // Where every refusal is shown. A long drawer is usually scrolled to Save
    // when one arrives, so a message drawn at its top was off screen and a
    // refused save looked like a button that did nothing.
    const alertsRef = useRef<HTMLDivElement | null>(null);
    // Bumped on every refusal; the effect scrolls AFTER the refusal is drawn
    // (scrolling from the catch block ran before React rendered the message,
    // so the empty container was brought into view and the message then
    // pushed itself above it).
    const [refusals, setRefusals] = useState(0);
    useEffect(() => {
        if (refusals === 0) return;
        alertsRef.current?.scrollIntoView({ block: 'start' });
        // Focus follows, so a keyboard or screen-reader user starts from the
        // reasons rather than from a Save that now sits beside them. Not while
        // the 2FA prompt asks for its code: that field takes the focus.
        if (!needsFresh2fa) alertsRef.current?.focus({ preventScroll: true });
    }, [refusals]);
    // Escape on unsaved edits says so instead of closing (escapeDecision()).
    const [escapeWarned, setEscapeWarned] = useState(false);
    // The plan change is its own action with its own requests (see PlanChangeActivity).
    const [planActivity, setPlanActivity] = useState<PlanChangeActivity>('idle');
    /*
     * One write at a time: the save (PATCH) or the plan change (PUT). They
     * ran side by side — a save that succeeded closed the drawer while the
     * plan's PUT was still out, and a plan confirmation went out beside a
     * save. A ref, taken and released synchronously by the handlers, so it
     * holds against a submit no button stands in front of and the retry a
     * second factor fires on its own; the disabled buttons only show it.
     */
    const writing = useRef<'save' | 'plan' | null>(null);
    const writeLock = useMemo<DrawerWriteLock>(() => ({
        acquire: (kind) => {
            if (writing.current !== null) return false;
            writing.current = kind;
            return true;
        },
        release: (kind) => {
            if (writing.current === kind) writing.current = null;
        },
    }), []);
    const dialogRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        if (account === null) {
            setHierarchy(EMPTY_HIERARCHY);
            setForm({ device_type: 'standard' });
            setLoaded({ form: {}, hierarchy: EMPTY_HIERARCHY });
            setLastNonFreeStatus('');
            return;
        }
        const hydratedHierarchy: HierarchySelection = {
            classification_id: account.classification_id,
            entity_id: account.entity_id,
            distribution_place_id: account.distribution_place_id,
        };
        const hydratedForm: AccountWritePayload = {
            account_name: account.account_name,
            type: account.type,
            serial_number: account.serial_number,
            kit_number: account.kit_number,
            ut_number: account.ut_number,
            acc_number: account.acc_number,
            service_status: account.service_status,
            ownership_type: account.ownership_type,
            payment_due_date: account.payment_due_date,
            payment_date: account.payment_date,
            financial_status: account.financial_status ?? null,
            billing_account: account.billing_account ?? null,
            ameen_code: account.ameen_code ?? null,
        };
        setHierarchy(hydratedHierarchy);
        setForm(hydratedForm);
        setLoaded({ form: hydratedForm, hierarchy: hydratedHierarchy });
        // Remember the non-free status so unchecking «مجاني» can restore it.
        setLastNonFreeStatus(financialStatusControl(account.financial_status).lastNonFree);
    }, [account]);

    const set = <K extends keyof AccountWritePayload>(key: K, value: AccountWritePayload[K]) => {
        setForm((prev) => ({ ...prev, [key]: value }));
    };

    const showRefusal = () => setRefusals((n) => n + 1);

    const submit = async (event?: FormEvent) => {
        event?.preventDefault();
        if (!writeLock.acquire('save')) {
            // Said, not swallowed: the edits stay, and Save works again once
            // the plan's answer is in (or this very save's, on a double submit).
            if (writing.current === 'plan') {
                setFormError(ar.accounts_form_wait_for_plan);
                showRefusal();
            }
            return;
        }
        setErrors({});
        setFormError(null);
        setNeedsFresh2fa(false);
        setSaving(true);

        try {
            const payload: AccountWritePayload = isEdit
                ? accountEditPayload(
                    loaded.form as Record<string, unknown>,
                    form as Record<string, unknown>,
                    loaded.hierarchy,
                    hierarchy,
                    capabilities.can_update_location,
                ) as AccountWritePayload
                : { ...form };
            if (!isEdit) {
                payload.account_number = form.account_number ?? '';
                payload.device_type = form.device_type ?? 'standard';
                payload.classification_id = hierarchy.classification_id;
                payload.entity_id = hierarchy.entity_id;
                payload.distribution_place_id = hierarchy.distribution_place_id;
            }
            if (!capabilities.can_view_sensitive) {
                delete payload.financial_status;
                delete payload.billing_account;
                delete payload.ameen_code;
            }
            // On create the status is optional, and naming it at all demands
            // the status permission — even as an empty value. Not sent when
            // empty, and never by somebody without the permission (whose
            // control is disabled anyway).
            if (!isEdit && (!capabilities.can_update_service_status || !payload.service_status)) {
                delete payload.service_status;
            }

            const saved = isEdit
                ? await updateAccount(account.id, payload)
                : await createAccount(payload);
            onSaved(saved);
        } catch (err) {
            showRefusal();
            if (isFresh2faError(err)) {
                // Nothing was written; the form keeps every value, and Save
                // is retried from the same state once the code is accepted.
                setNeedsFresh2fa(true);
                return;
            }
            const response = (err as { response?: { status?: number; data?: { code?: string; errors?: Record<string, string[]> } } }).response;
            const validation = response?.data?.errors;
            if (validation) {
                const mapped: FieldErrors = {};
                Object.entries(validation).forEach(([field, messages]) => {
                    // Field messages follow the same Arabic/no-raw-code rule
                    // as the form's general error, including old endpoints.
                    mapped[field] = friendlyMessage({
                        response: { status: 422, data: { message: messages[0] } },
                    }, ar.generic_error);
                });
                setErrors(mapped);
            }
            const code = response?.data?.code;
            // `?? code` used to sit at the end of both branches, so a refusal
            // with no `err_*` translation put the identifier itself into the
            // field — `account_number_taken` under the account number box.
            // `friendlyMessage` knows every actionable code and, failing that,
            // describes the kind of failure; it never echoes an identifier.
            const sentence = code
                ? (ar[`err_${code}` as keyof typeof ar] as string | undefined)
                    ?? friendlyMessage(err, ar.generic_error)
                : friendlyMessage(err, ar.generic_error);

            if (code && CODE_TO_FIELD[code]) {
                setErrors((prev) => ({ ...prev, [CODE_TO_FIELD[code]]: sentence }));
            } else if (code || !validation) {
                setFormError(sentence);
            }
        } finally {
            setSaving(false);
            writeLock.release('save');
        }
    };

    const canEditFields = isEdit ? capabilities.can_update : capabilities.can_create;
    // The table also opens this drawer for the location-only action. That
    // permission enables its hierarchy picker and must enable Save as well;
    // the ordinary fields remain disabled under their own permission.
    const canSave = canEditFields || (isEdit && capabilities.can_update_location);

    /*
     * Anything a close would lose. An edit compares by the same rule the save
     * sends (`accountEditPayload`), so a box clicked into and out of is not a
     * change; a new account is dirty once anything beyond the defaults is set.
     */
    const dirty = isEdit
        ? Object.keys(accountEditPayload(
            loaded.form as Record<string, unknown>,
            form as Record<string, unknown>,
            loaded.hierarchy,
            hierarchy,
            capabilities.can_update_location,
        )).length > 0
        : Object.entries(form).some(([key, value]) => key !== 'device_type' && !sameValue(value, null))
            || Object.values(hierarchy).some((id) => id !== null);

    useEffect(() => setEscapeWarned(false), [form, hierarchy, planActivity]);

    // Nothing closes the drawer while either of its writes is out.
    const closeLocked = saving || planActivity === 'busy';

    useDialogKeyboard(
        dialogRef,
        (event) => {
            const decision = escapeDecision({ handled: event.defaultPrevented, busy: closeLocked, dirty: dirty || planActivity === 'pending' });
            if (decision === 'ignore') return;
            event.preventDefault();
            if (decision === 'close') onClose();
            else setEscapeWarned(true);
        },
        // The first control of the form, not the header's close button.
        () => dialogRef.current?.querySelector<HTMLElement>('.modal__body :is(input, button):not(:disabled)') ?? null,
    );

    const formId = `account-form-${account?.id ?? 'new'}`;
    const errorId = (field: string) => `${formId}-${field}-error`;
    /** Ties a control to its message, so the message is read with the control. */
    const describedBy = (field: string) => (errors[field]
        ? { 'aria-invalid': true as const, 'aria-describedby': errorId(field) }
        : {});
    const fieldError = (field: string) => (errors[field]
        ? <p className="err" id={errorId(field)}>{errors[field]}</p>
        : null);
    const refused = formError !== null || Object.keys(errors).length > 0;
    const showReasons = () => {
        alertsRef.current?.scrollIntoView({ block: 'start' });
        alertsRef.current?.focus({ preventScroll: true });
    };

    return (
        <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={isEdit ? ar.accounts_edit : ar.accounts_create}>
            {/*
              * A sheet: the title and the actions stay in view and only the
              * fields scroll. On a 13-inch laptop the old single scrolling
              * box put «حفظ» some 950px down a 1,190px form — below the fold
              * at 1280×800 and 1366×768 — and the plan change below it.
              */}
            <div className="modal modal--sheet account-form" ref={dialogRef}>
                <header className="modal__head">
                    <h3>{isEdit ? `${ar.accounts_edit} — ${account.account_number}` : ar.accounts_create}</h3>
                    <button type="button" className="modal__close" aria-label={ar.accounts_close} onClick={onClose} disabled={closeLocked}>×</button>
                </header>

                <div className="modal__body">
                <div ref={alertsRef} tabIndex={-1} className="account-form__alerts">
                {needsFresh2fa && (
                    <FreshTwoFactorPrompt
                        onVerified={() => { setNeedsFresh2fa(false); void submit(); }}
                        onCancel={() => setNeedsFresh2fa(false)}
                    />
                )}
                {formError && <div className="alert alert-error" role="alert">{formError}</div>}

                {/*
                  * Every refusal stays visible, even when only one field is
                  * wrong. The old >1 condition hid a lone error on most
                  * ordinary fields, whose controls had no inline message, and
                  * left only the instruction to check unspecified fields.
                  */}
                {Object.keys(errors).length > 0 && (
                    <div className="alert alert-error form-error-summary" role="alert">
                        <p>{Object.keys(errors).length === 1
                            ? ar.form_error_summary
                            : ar.form_errors_summary.replace(':count', String(Object.keys(errors).length))}</p>
                        <ul>
                            {/* Named, not linked. The hierarchy controls live
                                inside HierarchySelect and this component does
                                not own their ids, so half the anchors would
                                have gone nowhere — and a link that does
                                nothing is worse than plain text. */}
                            {Object.entries(errors).map(([field, message]) => (
                                <li key={field}><strong>{fieldLabel(field)}</strong> — {message}</li>
                            ))}
                        </ul>
                    </div>
                )}
                </div>

                <form id={formId} onSubmit={submit}>
                    <fieldset className="account-form__grid account-form__grid--4" disabled={!canEditFields}>
                        <legend>{ar.accounts_group_identity}</legend>

                        {!isEdit && (
                            <>
                                <div className="field">
                                    <label htmlFor="account_number">{ar.accounts_account_number}</label>
                                    <input
                                        id="account_number"
                                        value={form.account_number ?? ''}
                                        onChange={(e) => {
                                            set('account_number', e.target.value);
                                            const inferred = inferDeviceType(e.target.value);
                                            if (inferred !== null) set('device_type', inferred);
                                        }}
                                        required
                                        {...describedBy('account_number')}
                                    />
                                    {fieldError('account_number')}
                                    <p className="hint">{ar.accounts_account_number_hint}</p>
                                </div>
                                <div className="field">
                                    <label htmlFor="device_type">{ar.accounts_device_type}</label>
                                    <Select
                                        id="device_type"
                                        value={form.device_type ?? 'standard'}
                                        options={['standard', 'mini']}
                                        onChange={(next) => set('device_type', next)}
                                    />
                                    {fieldError('device_type')}
                                </div>
                            </>
                        )}

                        <div className="field account-form__span-2">
                            <label htmlFor="account_name">{ar.accounts_account_name}</label>
                            <input id="account_name" value={form.account_name ?? ''} onChange={(e) => set('account_name', e.target.value)} {...describedBy('account_name')} />
                            {fieldError('account_name')}
                        </div>
                        <div className="field">
                            <label htmlFor="type">{ar.accounts_type}</label>
                            <input id="type" value={form.type ?? ''} onChange={(e) => set('type', e.target.value)} {...describedBy('type')} />
                            {fieldError('type')}
                        </div>
                    </fieldset>

                    <fieldset disabled={!(isEdit ? capabilities.can_update_location : capabilities.can_create)}>
                        <legend>{ar.accounts_group_assignment}</legend>
                        <HierarchyPicker
                            value={hierarchy}
                            onChange={setHierarchy}
                            capabilities={capabilities}
                            errors={{
                                classification_id: errors.classification_id,
                                entity_id: errors.entity_id,
                                distribution_place_id: errors.distribution_place_id,
                            }}
                            current={{
                                classification: account?.classification_id ? { id: account.classification_id, name: account.classification_name ?? '' } : null,
                                entity: account?.entity_id ? { id: account.entity_id, name: account.entity_name ?? '' } : null,
                                distribution_place: account?.distribution_place_id ? { id: account.distribution_place_id, name: account.distribution_place_name ?? '' } : null,
                            }}
                            inactiveCurrent={{
                                classification: account && account.classification_is_active === false && account.classification_id
                                    ? { id: account.classification_id, name: account.classification_name ?? '' } : null,
                                entity: account && account.entity_is_active === false && account.entity_id
                                    ? { id: account.entity_id, name: account.entity_name ?? '' } : null,
                                distribution_place: account && account.distribution_place_is_active === false && account.distribution_place_id
                                    ? { id: account.distribution_place_id, name: account.distribution_place_name ?? '' } : null,
                            }}
                        />
                    </fieldset>

                    <fieldset className="account-form__grid account-form__grid--4" disabled={!canEditFields}>
                        <legend>{ar.accounts_group_device}</legend>
                        <div className="field">
                            <label htmlFor="serial_number">{ar.accounts_serial}</label>
                            <input id="serial_number" value={form.serial_number ?? ''} onChange={(e) => set('serial_number', e.target.value)} {...describedBy('serial_number')} />
                            {fieldError('serial_number')}
                        </div>
                        <div className="field">
                            <label htmlFor="kit_number">{ar.accounts_kit}</label>
                            <input id="kit_number" value={form.kit_number ?? ''} onChange={(e) => set('kit_number', e.target.value)} {...describedBy('kit_number')} />
                            {fieldError('kit_number')}
                        </div>
                        <div className="field">
                            <label htmlFor="ut_number">{ar.accounts_ut}</label>
                            <input id="ut_number" value={form.ut_number ?? ''} onChange={(e) => set('ut_number', e.target.value)} {...describedBy('ut_number')} />
                            {fieldError('ut_number')}
                        </div>
                        <div className="field">
                            <label htmlFor="acc_number">{ar.accounts_acc}</label>
                            <input id="acc_number" value={form.acc_number ?? ''} onChange={(e) => set('acc_number', e.target.value)} {...describedBy('acc_number')} />
                            {fieldError('acc_number')}
                        </div>
                    </fieldset>

                    <fieldset className="account-form__grid account-form__grid--4" disabled={!canEditFields}>
                        <legend>{ar.accounts_group_operational}</legend>
                        <div className="field">
                            <label htmlFor="service_status">{ar.accounts_service_status}</label>
                            {/* A closed list, not free text with suggestions.
                                `محجوز` on this field decides whether a device
                                can be handed to a customer, and the server
                                refuses anything outside the approved seven — so
                                a text box would only let somebody type a value
                                and be told no on save. A legacy status the row
                                already carries stays in the list so it can be
                                seen and re-sent unchanged. */}
                            <Select
                                id="service_status"
                                value={form.service_status ?? ''}
                                options={serviceStatusOptions(account?.service_status)}
                                placeholder="—"
                                disabled={!capabilities.can_update_service_status}
                                onChange={(next) => set('service_status', next || null)}
                            />
                            {fieldError('service_status')}
                        </div>
                        <div className="field">
                            <label htmlFor="ownership_type">{ar.accounts_ownership}</label>
                            <input id="ownership_type" value={form.ownership_type ?? ''} onChange={(e) => set('ownership_type', e.target.value)} {...describedBy('ownership_type')} />
                            {fieldError('ownership_type')}
                        </div>
                        {/* The billing day before the date, because the date is
                            computed from it: every day the scheduler projects
                            `payment_date` into the current month
                            (CurrentMonthDueDateRefresher), and Provider Sync
                            writes both. The hints say so, so a date typed
                            alone is not mistaken for a lasting change. */}
                        <div className="field">
                            <label htmlFor="payment_date">{ar.accounts_payment_date}</label>
                            <input id="payment_date" value={form.payment_date ?? ''} onChange={(e) => set('payment_date', e.target.value)} {...describedBy('payment_date')} />
                            {fieldError('payment_date')}
                            <p className="hint">{ar.accounts_payment_date_hint}</p>
                        </div>
                        <div className="field">
                            <label htmlFor="payment_due_date">{ar.accounts_payment_due}</label>
                            <input id="payment_due_date" type="date" value={form.payment_due_date ?? ''} onChange={(e) => set('payment_due_date', e.target.value)} {...describedBy('payment_due_date')} />
                            {fieldError('payment_due_date')}
                            <p className="hint">{ar.accounts_payment_due_hint}</p>
                        </div>
                    </fieldset>
                    {capabilities.can_view_sensitive && (
                        <fieldset className="account-form__grid account-form__grid--3" disabled={!canEditFields}>
                            <legend>{ar.accounts_group_financial}</legend>
                            <div className="field">
                                {/*
                                    «مجاني» is the one free-account signal and the
                                    only thing billing reads. The toggle makes it
                                    one click and writes the exact value; every
                                    other status stays free text (with the existing
                                    values offered as suggestions), so no value is
                                    lost or converted.
                                */}
                                <label className="choice" htmlFor="financial_status_free">
                                    <input
                                        id="financial_status_free"
                                        type="checkbox"
                                        checked={isFreeFinancialStatus(form.financial_status)}
                                        onChange={(e) => {
                                            const next = toggleFreeFinancialStatus(
                                                { status: form.financial_status ?? '', lastNonFree: lastNonFreeStatus },
                                                e.target.checked,
                                            );
                                            set('financial_status', next.status);
                                            setLastNonFreeStatus(next.lastNonFree);
                                        }}
                                    />
                                    <span>{ar.accounts_financial_free_toggle}</span>
                                </label>
                                {isFreeFinancialStatus(form.financial_status) ? (
                                    <p className="hint">{ar.accounts_financial_free_hint}</p>
                                ) : (
                                    <>
                                        <label htmlFor="financial_status">{ar.accounts_financial_status}</label>
                                        <input
                                            id="financial_status"
                                            {...describedBy('financial_status')}
                                            list="financial_status_suggestions"
                                            value={form.financial_status ?? ''}
                                            onChange={(e) => {
                                                const next = editFinancialStatus(e.target.value);
                                                set('financial_status', next.status);
                                                setLastNonFreeStatus(next.lastNonFree);
                                            }}
                                        />
                                        <datalist id="financial_status_suggestions">
                                            {[FREE_FINANCIAL_STATUS, ...financialStatusSuggestions.filter((s) => s && !isFreeFinancialStatus(s))]
                                                .filter((s, i, all) => all.indexOf(s) === i)
                                                .map((s) => <option key={s} value={s} />)}
                                        </datalist>
                                    </>
                                )}
                                {fieldError('financial_status')}
                            </div>
                            <div className="field">
                                <label htmlFor="billing_account">{ar.accounts_billing_account}</label>
                                <input id="billing_account" value={form.billing_account ?? ''} onChange={(e) => set('billing_account', e.target.value)} {...describedBy('billing_account')} />
                                {fieldError('billing_account')}
                            </div>
                            <div className="field">
                                <label htmlFor="ameen_code">{ar.accounts_ameen_code}</label>
                                {/* Plain text, and nothing that hints otherwise.
                                    `type="number"` would drop the leading zeros,
                                    offer a spinner for a value nothing
                                    increments, and round anything past fifteen
                                    digits. `inputMode="numeric"` was here too
                                    and has been removed: it restricted nothing,
                                    but it put a digits-only keypad in front of
                                    the operator and so told them the field is
                                    numeric. It is not — Finance issues whatever
                                    code they issue, and the UI must not narrow
                                    that domain by suggestion any more than by
                                    validation. */}
                                <input
                                    id="ameen_code"
                                    {...describedBy('ameen_code')}
                                    type="text"
                                    autoComplete="off"
                                    value={form.ameen_code ?? ''}
                                    onChange={(e) => set('ameen_code', e.target.value)}
                                />
                                <p className="hint">{ar.accounts_ameen_code_hint}</p>
                                {fieldError('ameen_code')}
                            </div>
                        </fieldset>
                    )}
                </form>

                {/* Its own reviewed action, outside the form: a plan change is
                    confirmed on the server's warning, never sent with «حفظ». */}
                {isEdit && capabilities.can_change_commercial_plan && (
                    <AccountPlanChangeSection account={account} onChanged={onPlanChanged} onActivity={setPlanActivity} writeLock={writeLock} saving={saving} />
                )}
                </div>

                <footer className="modal__foot">
                    {refused ? (
                        <p className="modal__foot-status modal__foot-status--error" role="status">
                            {ar.accounts_form_not_saved}{' '}
                            <button type="button" className="btn btn-ghost btn-sm" onClick={showReasons}>{ar.accounts_form_show_reasons}</button>
                        </p>
                    ) : escapeWarned ? (
                        <p className="modal__foot-status" role="status">{dirty ? ar.accounts_form_unsaved_hint : ar.accounts_form_plan_pending_hint}</p>
                    ) : planActivity === 'busy' ? (
                        <p className="modal__foot-status" role="status">{ar.accounts_form_plan_in_flight}</p>
                    ) : null}
                    <button type="button" className="btn btn-secondary" onClick={onClose} disabled={closeLocked}>
                        {ar.cancel}
                    </button>
                    {/* `form=`: the footer sits outside the form so it can stay
                        in view, and still submits it — Enter in a field too. */}
                    <button type="submit" form={formId} className="btn" disabled={saving || planActivity === 'busy' || !canSave}>
                        {saving ? ar.saving : ar.save}
                    </button>
                </footer>
            </div>
        </div>
    );
}
