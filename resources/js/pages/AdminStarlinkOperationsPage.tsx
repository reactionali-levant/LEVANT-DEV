import { FormEvent, useEffect, useState } from 'react';
import {
    listStarlinkOperationActors, listStarlinkOperations,
    type OperationPerson, type StarlinkOperation, type StarlinkOperationEvent, type StarlinkOperationFilters,
    type StarlinkOperationPage, type StarlinkOperationResult, type StarlinkOperationSource,
} from '../api/starlinkOperations';
import { describeOperationRow, type OperationRowView } from '../api/starlinkOperationsView';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const OPERATION_LABELS: Record<StarlinkOperation, string> = {
    billing_contact_create: ar.sol_op_billing_contact_create,
    billing_contact_keep: ar.sol_op_billing_contact_keep,
    billing_contact_replace: ar.sol_op_billing_contact_replace,
    billing_contact_access: ar.sol_op_billing_contact_access,
    data_sharing_change: ar.sol_op_data_sharing_change,
    service_pause: ar.sol_op_service_pause,
    service_pause_cancelled: ar.sol_op_service_pause_cancelled,
    service_reactivate: ar.sol_op_service_reactivate,
    service_plan_change: ar.sol_op_service_plan_change,
    subscription_update: ar.sol_op_subscription_update,
    data_block_change: ar.sol_op_data_block_change,
    external_service_state_observed: ar.sol_op_external_service_state_observed,
    external_plan_change_observed: ar.sol_op_external_plan_change_observed,
    service_stop_observed: ar.sol_op_service_stop_observed,
    service_billing_suspension_observed: ar.sol_op_service_billing_suspension_observed,
    service_suspension_unconfirmed_observed: ar.sol_op_service_suspension_unconfirmed_observed,
};

const SOURCE_LABELS: Record<StarlinkOperationSource, string> = {
    extension_action: ar.sol_source_extension_action,
    starlink_ui: ar.sol_source_starlink_ui,
    provider_sync: ar.sol_source_provider_sync,
};

const RESULT_LABELS: Record<StarlinkOperationResult, string> = {
    success: ar.sol_result_success,
    failure: ar.sol_result_failure,
    verification_unknown: ar.sol_result_verification_unknown,
    observed: ar.sol_result_observed,
};

const RESULT_BADGES: Record<StarlinkOperationResult, string> = {
    success: 'badge-ok',
    failure: 'badge-error',
    verification_unknown: 'badge-warn',
    observed: 'badge-soft',
};

const PATH_LABELS: Record<string, string> = {
    ended_line: ar.sol_path_ended_line,
    standby: ar.sol_path_standby,
};

const CHANGE_PATH_LABELS: Record<string, string> = {
    recurring_data: ar.sol_change_path_recurring_data,
    bulk_reserved: ar.sol_change_path_bulk_reserved,
};

const TIME_SOURCE_LABELS: Record<string, string> = {
    client: ar.sol_time_client,
    server: ar.sol_time_server,
    received: ar.sol_time_received,
};

const VERIFICATION_LABELS: Record<string, string> = {
    verified: ar.sol_verification_verified,
    failed: ar.sol_verification_failed,
    not_read: ar.sol_verification_not_read,
};

function when(iso: string): string {
    return new Date(iso).toLocaleString('ar', { dateStyle: 'medium', timeStyle: 'short' });
}

function flag(value: boolean | undefined): string {
    if (value === undefined) return ar.sol_nobody;
    return value ? ar.sol_yes : ar.sol_no;
}

/** «من» and «إلى» on their own lines — an arrow reads either way in a right-to-left page. */
function ChangeValues({ view }: { view: OperationRowView }) {
    if (view.change.kind === 'hidden') return <span className="muted">{ar.sol_values_hidden}</span>;
    if (view.change.kind === 'none') return <>{ar.sol_nobody}</>;
    return <span className="sol-change">
        <span><span className="sol-change__label">{ar.sol_change_from}</span> {view.change.from ?? ar.sol_nobody}</span>
        <span><span className="sol-change__label">{ar.sol_change_to}</span> {view.change.to ?? ar.sol_nobody}</span>
    </span>;
}

/** Who did it — or, for a change made outside LEVANT, that nobody LEVANT can name did. */
function Performer({ view }: { view: OperationRowView }) {
    if (view.performer.kind === 'person') return <>{view.performer.person.name}</>;
    if (view.performer.kind === 'unknown_external') return <span className="muted">{ar.sol_performer_unknown_external}</span>;
    if (view.performer.kind === 'provider_reading') return <span className="muted">{ar.sol_performer_provider_reading}</span>;
    return <>{ar.sol_nobody}</>;
}

/**
 * «سجل عمليات Starlink» — who did what to which Starlink line, and what a sync
 * found that nobody recorded.
 *
 * Filtering and paging are the server's: the table shows one page of the rows
 * the reader may see, never a filter over whatever happened to load. The table
 * carries the business columns; the technical ones (product id, error codes,
 * the correlation, the verification) open in a drawer, as labelled fields —
 * never as raw JSON.
 */
/**
 * The drawer's plain-language head: what changed, from what, to what, and
 * who did it — or, outside LEVANT, that nobody LEVANT can name did, and who
 * detected it. The technical fields stay below it, for investigations.
 */
function OperationSummary({ row }: { row: StarlinkOperationEvent }) {
    const view = describeOperationRow(row);
    return <>
        {view.external && <p className="alert sol-drawer__explain">{ar.sol_external_explanation}</p>}
        {view.reading && <p className="alert sol-drawer__explain">{ar.sol_reading_explanation}</p>}
        <dl className="kv sol-summary">
            <dt>{ar.sol_summary_change}</dt><dd>{OPERATION_LABELS[row.operation] ?? row.operation}</dd>
            {view.change.kind === 'hidden' && <><dt>{ar.sol_summary_values}</dt><dd className="muted">{ar.sol_values_hidden}</dd></>}
            {view.change.kind === 'values' && <>
                <dt>{ar.sol_change_from}</dt><dd>{view.change.from ?? ar.sol_nobody}</dd>
                <dt>{ar.sol_change_to}</dt><dd>{view.change.to ?? ar.sol_nobody}</dd>
            </>}
            <dt>{ar.sol_col_performed_by}</dt><dd><Performer view={view} /></dd>
            {(view.external || view.reading) && <><dt>{ar.sol_col_detected_by}</dt><dd>{view.detectedBy?.name ?? ar.sol_nobody}</dd></>}
            <dt>{ar.sol_col_source}</dt><dd>{SOURCE_LABELS[row.source] ?? row.source}</dd>
        </dl>
    </>;
}

export function AdminStarlinkOperationsPage() {
    const [page, setPage] = useState<StarlinkOperationPage | null>(null);
    const [actors, setActors] = useState<OperationPerson[]>([]);
    const [filters, setFilters] = useState<StarlinkOperationFilters>({});
    const [draft, setDraft] = useState<StarlinkOperationFilters>({});
    const [open, setOpen] = useState<StarlinkOperationEvent | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function load(next: StarlinkOperationFilters): Promise<void> {
        setBusy(true);
        setError(null);
        try {
            setPage(await listStarlinkOperations(next));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    useEffect(() => {
        void load({});
        listStarlinkOperationActors().then(setActors).catch(() => setActors([]));
    }, []);

    useEffect(() => {
        if (open === null) return undefined;
        const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(null); };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open]);

    function submit(e: FormEvent): void {
        e.preventDefault();
        const next = { ...draft, page: 1 };
        setFilters(next);
        void load(next);
    }

    function clear(): void {
        setDraft({});
        setFilters({});
        void load({});
    }

    function go(to: number): void {
        const next = { ...filters, page: to };
        setFilters(next);
        void load(next);
    }

    const operationOptions = (page?.operations ?? []).map((op) => ({ value: op, label: OPERATION_LABELS[op] ?? op }));
    const sourceOptions = (page?.sources ?? []).map((src) => ({ value: src, label: SOURCE_LABELS[src] ?? src }));
    const resultOptions = (page?.results ?? []).map((res) => ({ value: res, label: RESULT_LABELS[res] ?? res }));
    const actorOptions = actors.map((person) => ({ value: String(person.id), label: person.name }));

    return <AppShell>
        <div className="page-header">
            <div>
                <h1>{ar.sol_title}</h1>
                <p className="sub">{ar.sol_intro}</p>
            </div>
        </div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}

        <section className="card sol-filters">
            <form onSubmit={submit} className="sol-filters__form">
                <div className="field">
                    <label htmlFor="sol-from">{ar.sol_from}</label>
                    <input id="sol-from" type="datetime-local" value={draft.from ?? ''}
                           onChange={(e) => setDraft({ ...draft, from: e.target.value })} />
                </div>
                <div className="field">
                    <label htmlFor="sol-to">{ar.sol_to}</label>
                    <input id="sol-to" type="datetime-local" value={draft.to ?? ''}
                           onChange={(e) => setDraft({ ...draft, to: e.target.value })} />
                </div>
                <div className="field">
                    <label htmlFor="sol-account">{ar.sol_account_number}</label>
                    <input id="sol-account" dir="ltr" value={draft.account_number ?? ''} maxLength={32}
                           onChange={(e) => setDraft({ ...draft, account_number: e.target.value.trim() })} />
                </div>
                <div className="field">
                    <label htmlFor="sol-serial">{ar.sol_serial}</label>
                    <input id="sol-serial" dir="ltr" value={draft.serial ?? ''} maxLength={64}
                           onChange={(e) => setDraft({ ...draft, serial: e.target.value.trim() })} />
                </div>
                <div className="field">
                    <label>{ar.sol_employee}</label>
                    <Select value={draft.user_id ?? ''} placeholder={ar.all} options={actorOptions}
                            onChange={(next) => setDraft({ ...draft, user_id: next })} />
                </div>
                <div className="field">
                    <label>{ar.sol_operation}</label>
                    <Select value={draft.operation ?? ''} placeholder={ar.all} options={operationOptions}
                            onChange={(next) => setDraft({ ...draft, operation: next })} />
                </div>
                <div className="field">
                    <label>{ar.sol_result}</label>
                    <Select value={draft.result ?? ''} placeholder={ar.all} options={resultOptions}
                            onChange={(next) => setDraft({ ...draft, result: next })} />
                </div>
                <div className="field">
                    <label>{ar.sol_source}</label>
                    <Select value={draft.source ?? ''} placeholder={ar.all} options={sourceOptions}
                            onChange={(next) => setDraft({ ...draft, source: next })} />
                </div>
                <div className="sol-filters__actions">
                    <button className="btn btn-sm" disabled={busy}>{ar.apply}</button>
                    <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={clear}>{ar.sol_clear}</button>
                </div>
            </form>
        </section>

        {!page && !error && <p className="empty">{ar.loading}</p>}
        {page && page.items.length === 0 && <p className="empty">{ar.sol_empty}</p>}

        {page && page.items.length > 0 && <>
            <p className="hint">{ar.sol_total(page.meta.total)}</p>
            <div className="admin-table-wrap admin-table-wrap--scroll">
                <table className="admin-table sol-table">
                    <thead><tr>
                        <th>{ar.sol_col_time}</th>
                        <th>{ar.sol_col_account}</th>
                        <th>{ar.sol_col_name}</th>
                        <th>{ar.sol_col_serial}</th>
                        <th>{ar.sol_col_service_line}</th>
                        <th>{ar.sol_col_acc}</th>
                        <th>{ar.sol_col_operation}</th>
                        <th>{ar.sol_col_source}</th>
                        <th>{ar.sol_col_result}</th>
                        <th>{ar.sol_col_performed_by}</th>
                        <th>{ar.sol_col_detected_by}</th>
                        <th>{ar.sol_col_values}</th>
                        <th>{ar.sol_col_version}</th>
                        <th aria-label={ar.sol_show_details}></th>
                    </tr></thead>
                    <tbody>{page.items.map((row) => { const view = describeOperationRow(row); return <tr key={row.id}>
                        <td className="sol-nowrap">{when(row.occurred_at)}</td>
                        <td>{row.account_number ? <code dir="ltr">{row.account_number}</code> : ar.sol_nobody}</td>
                        <td>{row.account_name ?? ar.sol_nobody}</td>
                        <td>{row.serial_number ? <code dir="ltr">{row.serial_number}</code> : ar.sol_nobody}</td>
                        <td>{row.service_line_id ? <code dir="ltr">{row.service_line_id}</code> : ar.sol_nobody}</td>
                        <td>{row.acc_number ? <code dir="ltr">{row.acc_number}</code> : ar.sol_nobody}</td>
                        <td>{OPERATION_LABELS[row.operation] ?? row.operation}</td>
                        <td>{SOURCE_LABELS[row.source] ?? row.source}</td>
                        <td><span className={`badge ${RESULT_BADGES[row.result] ?? 'badge-soft'}`}>{RESULT_LABELS[row.result] ?? row.result}</span></td>
                        <td><Performer view={view} /></td>
                        <td>{view.detectedBy?.name ?? ar.sol_nobody}</td>
                        <td><ChangeValues view={view} /></td>
                        <td>{row.extension_version ? <code dir="ltr">{row.extension_version}</code> : ar.sol_nobody}</td>
                        <td><button type="button" className="link-btn" onClick={() => setOpen(row)}>{ar.sol_show_details}</button></td>
                    </tr>; })}</tbody>
                </table>
            </div>
        </>}

        {page && page.meta.last_page > 1 && <div className="pagination">
            <button className="link-btn" disabled={page.meta.page <= 1 || busy} onClick={() => go(page.meta.page - 1)}>{ar.previous}</button>
            <span>{page.meta.page} / {page.meta.last_page}</span>
            <button className="link-btn" disabled={page.meta.page >= page.meta.last_page || busy} onClick={() => go(page.meta.page + 1)}>{ar.next}</button>
        </div>}

        {open !== null && <div className="modal-overlay sol-drawer-overlay" onClick={() => setOpen(null)}>
            <aside className="sol-drawer" role="dialog" aria-modal="true" aria-label={ar.sol_details_title}
                   onClick={(e) => e.stopPropagation()}>
                <div className="sol-drawer__head">
                    <h3>{ar.sol_details_title}</h3>
                    <button type="button" className="btn btn-sm btn-secondary" onClick={() => setOpen(null)}>{ar.sol_close}</button>
                </div>
                <p className="hint">{OPERATION_LABELS[open.operation] ?? open.operation} · {when(open.occurred_at)}</p>
                <OperationSummary row={open} />
                <h4 className="sol-drawer__section">{ar.sol_technical_details}</h4>
                <dl className="kv">
                    <dt>{ar.sol_detail_time_source}</dt><dd>{TIME_SOURCE_LABELS[open.occurred_at_source] ?? open.occurred_at_source}</dd>
                    <dt>{ar.sol_detail_received_at}</dt><dd>{open.received_at ? when(open.received_at) : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_client_time}</dt><dd>{open.client_occurred_at ? when(open.client_occurred_at) : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_product}</dt><dd>{open.product_id ? <code dir="ltr">{open.product_id}</code> : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_error}</dt><dd>{open.error_code ? <code dir="ltr">{open.error_code}</code> : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_http}</dt><dd>{open.details.http_status ?? ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_schedule}</dt><dd>{flag(open.details.schedule)}</dd>
                    <dt>{ar.sol_detail_immediate}</dt><dd>{flag(open.details.is_immediate)}</dd>
                    <dt>{ar.sol_detail_effective_at}</dt><dd>{open.details.effective_at ? when(open.details.effective_at) : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_reactivation_path}</dt><dd>{open.details.reactivation_path ? PATH_LABELS[open.details.reactivation_path] ?? open.details.reactivation_path : ar.sol_nobody}</dd>
                    {open.operation === 'data_block_change' && (
                        <>
                            <dt>{ar.sol_detail_change_path}</dt><dd>{open.details.change_path ? CHANGE_PATH_LABELS[open.details.change_path] ?? open.details.change_path : ar.sol_nobody}</dd>
                            <dt>{ar.sol_detail_apply_to_current_month}</dt><dd>{flag(open.details.apply_to_current_month)}</dd>
                            <dt>{ar.sol_detail_data_blocks}</dt>
                            <dd>{open.details.data_blocks?.length
                                ? <code dir="ltr">{open.details.data_blocks.map((b) => `${b.product_id} × ${b.count}`).join(', ')}</code>
                                : ar.sol_nobody}</dd>
                        </>
                    )}
                    {open.operation === 'billing_contact_replace' && <>
                        <dt>{ar.sol_replace_create_accepted}</dt><dd>{flag(open.details.replacement_create_accepted)}</dd>
                        <dt>{ar.sol_replace_delete_accepted}</dt><dd>{flag(open.details.replacement_delete_accepted)}</dd>
                        <dt>{ar.sol_replace_readback_verified}</dt><dd>{flag(open.details.replacement_readback_verified)}</dd>
                        <dt>{ar.sol_replace_recovered}</dt><dd>{flag(open.details.replacement_recovered)}</dd>
                    </>}
                    <dt>{ar.sol_detail_verification}</dt><dd>{open.details.verification ? VERIFICATION_LABELS[open.details.verification] ?? open.details.verification : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_provider_errors}</dt><dd>{open.details.provider_error_codes?.length ? <code dir="ltr">{open.details.provider_error_codes.join(', ')}</code> : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_correlation}</dt><dd>{open.correlation_id ? <code dir="ltr">{open.correlation_id}</code> : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_sync_operation}</dt><dd>{open.details.sync_operation_id ? <code dir="ltr">{open.details.sync_operation_id}</code> : ar.sol_nobody}</dd>
                    <dt>{ar.sol_detail_sync_outcome}</dt><dd>{open.details.sync_outcome ?? ar.sol_nobody}</dd>
                    <dt>{ar.sol_col_version}</dt><dd>{open.extension_version ?? ar.sol_nobody}</dd>
                </dl>
            </aside>
        </div>}
    </AppShell>;
}
