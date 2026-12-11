import { FormEvent, useState } from 'react';
import type { AccountCapabilities, ImportMode } from '../api/accounts';
import { friendlyMessage } from '../api/client';
import {
    applySmartImport,
    isFinished,
    previewSmartImport,
    showSmartImport,
    smartImportRows,
    type SmartImportBatch,
    type SmartImportResult,
    type SmartImportRow,
    type SmartImportRowPage,
    type SmartImportView,
} from '../api/smartImport';
import {
    canOfferApply,
    planNeedsMissingAuthority,
    planTotal,
    allocationReasonKey,
    reasonKey,
    rowStatusKey,
    warningKey,
    withheldKey,
} from '../api/smartImportContract';
import { FileField } from './FileField';
import { Icon } from './Icon';
import { Select } from './Select';
import { ar } from '../i18n/ar';

type Props = {
    capabilities: AccountCapabilities;
    onImported: () => void;
};

const MODES: ImportMode[] = ['insert_only', 'upsert'];

/** The row-list tabs, as the server names them. `''` is everything. */
const TABS: { value: string; label: string }[] = [
    { value: '', label: ar.smart_import_tab_all },
    { value: 'create', label: ar.smart_import_tab_create },
    { value: 'update', label: ar.smart_import_tab_update },
    { value: 'unchanged', label: ar.smart_import_tab_unchanged },
    { value: 'blocked', label: ar.smart_import_tab_blocked },
];

/**
 * The one bulk account import: upload → preview → review the plan → apply.
 *
 * ## One panel, four containers
 *
 * `.csv`, `.txt`, `.xlsx` and `.xlsm` all arrive here. There is no second import
 * page and no "which importer am I using" for the operator to work out — the
 * server picks a reader from the extension and everything after that is the same
 * preview and the same apply.
 *
 * ## What the server decides, and what this component decides
 *
 * Which controls exist comes from the `capabilities` block on the preview
 * response, resolved server-side from the actor's permissions. This component
 * never computes authority from a role name, and never sends a capability back —
 * the apply endpoint re-resolves the same scope, so anything invented here would
 * be ignored anyway. Rendering off the server's answer just means the UI agrees
 * with the outcome instead of promising a button that would 403.
 *
 * `can_create_*` being false is shown as a warning rather than hiding anything:
 * the rows needing creation will be blocked, and an operator is better served by
 * "these 40 rows need authority you do not have" than by a silently shorter list.
 *
 * ## Hierarchy work is not a problem
 *
 * Records to create and links to add are rendered as a *plan*, above and apart
 * from the blockers. They are what this importer is for. Only the grouped
 * blocker list is an error, and it is grouped precisely because a real file
 * produced a thousand near-identical sentences that buried the four that mattered.
 *
 * ## Rows are paged, never held whole
 *
 * The batch summary carries counts and the deduplicated plan. Row-level results
 * are fetched one page at a time, filtered and searched server-side, and state
 * holds exactly one page. A 10,000-row file therefore costs the same memory here
 * as a 10-row one.
 */
export function SmartImportPanel({ capabilities, onImported }: Props) {
    /*
     * Stays open once opened, including across a preview and an apply — those
     * re-render the panel repeatedly and a `<details>` that closed itself
     * mid-import would be the worst possible moment to collapse.
     */
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState<ImportMode>('upsert');
    const [file, setFile] = useState<File | null>(null);
    const [view, setView] = useState<SmartImportView | null>(null);
    const [rows, setRows] = useState<SmartImportRowPage | null>(null);
    const [tab, setTab] = useState('');
    const [search, setSearch] = useState('');
    const [result, setResult] = useState<SmartImportResult | null>(null);
    const [busy, setBusy] = useState(false);
    const [applying, setApplying] = useState(false);
    const [progress, setProgress] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    function reset() {
        setView(null);
        setRows(null);
        setTab('');
        setSearch('');
        setResult(null);
        setProgress(0);
        setError(null);
        setNotice(null);
    }

    async function submitPreview(event: FormEvent) {
        event.preventDefault();
        if (file === null) return;
        setBusy(true);
        reset();
        try {
            setView(await previewSmartImport(file, mode));
        } catch (err) {
            setError(friendlyMessage(err, ar.smart_import_preview_failed));
        } finally {
            setBusy(false);
        }
    }

    async function loadRows(page: number, nextTab = tab, nextSearch = search) {
        if (view === null) return;
        setBusy(true);
        try {
            setRows(await smartImportRows(view.batch.reference, page, nextTab, nextSearch));
        } catch (err) {
            setError(friendlyMessage(err, ar.smart_import_preview_failed));
        } finally {
            setBusy(false);
        }
    }

    /**
     * Queue the apply, then follow it.
     *
     * The request returns as soon as the work is accepted, so the outcome
     * arrives by polling the batch. Bounded rather than open-ended: a poll
     * loop with no ceiling is one that runs until the tab is closed, and a
     * worker that never reports is a thing to say out loud rather than to
     * keep waiting on.
     */
    async function apply() {
        if (view === null) return;
        const reference = view.batch.reference;
        setApplying(true);
        setError(null);
        try {
            let batch = await applySmartImport(reference);

            for (let attempt = 0; attempt < 600 && !isFinished(batch.status); attempt++) {
                await new Promise((resolve) => setTimeout(resolve, 2000));
                batch = (await showSmartImport(reference)).batch;
                setProgress(batch.completed_chunks);
            }

            finish(batch);
        } catch (err) {
            setError(friendlyMessage(err, ar.smart_import_failed));
        } finally {
            setApplying(false);
        }
    }

    /** Turn a finished batch into the sentence the operator reads. */
    function finish(batch: SmartImportBatch) {
        const applied = batch.result ?? null;

        if (applied === null || batch.status === 'failed') {
            setError(ar.smart_import_failed);

            return;
        }

        setResult(applied);
        setNotice(
            applied.status === 'partial'
                ? ar.smart_import_partial.replace(':blocked', String(applied.accounts.blocked))
                : ar.smart_import_done
                    .replace(':inserted', String(applied.accounts.inserted))
                    .replace(':updated', String(applied.accounts.updated))
                    .replace(':hierarchy', String(
                        applied.hierarchy.classifications
                        + applied.hierarchy.entities
                        + applied.hierarchy.distribution_places
                        + applied.hierarchy.assignments,
                    )),
        );
        setView(null);
        setRows(null);
        setFile(null);
        onImported();
    }

    const summary = view?.batch.summary ?? null;
    const plan = summary?.hierarchy_plan ?? null;
    const planCount = planTotal(plan) + (plan?.assignments ?? 0);

    // A creation the actor cannot make is worth naming before they press apply,
    // because those rows come back blocked rather than silently omitted.
    const missingAuthority = view !== null && planNeedsMissingAuthority(plan, view.capabilities);

    return (
        /*
         * Collapsed until asked for.
         *
         * This panel sat open above the table, and it is roughly 320px tall —
         * so the account list, which is what the page is for and what somebody
         * opens forty times a day, started below the fold on a laptop and was
         * two screens down on a phone. Importing is something the same person
         * does a handful of times a year.
         *
         * A `<details>` rather than component state: it keeps the panel in the
         * DOM, so an import in progress is not unmounted by a stray click on
         * the summary, and the disclosure works before React has hydrated.
         */
        <details className="card accounts-import" open={open} onToggle={(e) => setOpen(e.currentTarget.open)}>
            <summary className="accounts-import__summary">
                <span className="accounts-import__summary-icon"><Icon name="upload" size={18} /></span>
                <span className="accounts-import__summary-text">
                    <span className="accounts-import__summary-title">{ar.smart_import_title}</span>
                    <span className="accounts-import__summary-sub">{ar.smart_import_intro}</span>
                </span>
                <Icon name="chevron" size={16} className="accounts-import__summary-chevron" />
            </summary>

            {/* Formats and modes stated up front rather than discovered on rejection. */}
            <p className="hint">{ar.smart_import_formats}</p>

            <details className="smart-import__modes">
                <summary>{ar.smart_import_modes_title}</summary>
                <ul>
                    <li>{ar.smart_import_modes_insert}</li>
                    <li>{ar.smart_import_modes_upsert}</li>
                    {/*
                      * Replace All is absent here by design, so it is named and
                      * located rather than silently missing. A mode that vanishes
                      * without explanation reads as a regression.
                      */}
                    <li>{ar.smart_import_modes_replace}</li>
                </ul>
            </details>

            {error && <div className="alert alert-error">{error}</div>}
            {notice && (
                <div className={result?.status === 'partial' ? 'alert alert-warn' : 'alert alert-success'}>
                    {notice}
                </div>
            )}

            <form onSubmit={submitPreview} className="accounts-import__form">
                <FileField
                    label={ar.import_file}
                    accept=".csv,.txt,.xlsx,.xlsm"
                    file={file}
                    onChange={(picked) => { setFile(picked); reset(); }}
                />
                <div className="field">
                    <label htmlFor="smart-import-mode">{ar.import_mode}</label>
                    <Select
                        id="smart-import-mode"
                        value={mode}
                        options={MODES.map((m) => ({
                            value: m,
                            label: m === 'insert_only' ? ar.import_mode_insert : ar.import_mode_upsert,
                        }))}
                        onChange={(next) => { setMode(next as ImportMode); reset(); }}
                    />
                    <p className="hint">
                        {mode === 'insert_only' ? ar.import_mode_insert_hint : ar.import_mode_upsert_hint}
                    </p>
                </div>
                <button type="submit" className="btn btn-sm" disabled={busy || file === null}>
                    {busy ? ar.loading : ar.import_preview}
                </button>
            </form>

            {view !== null && summary !== null && (
                <div className="accounts-import__preview">
                    <h3>{ar.smart_import_stage_preview} — {view.batch.filename}</h3>

                    <div className="chips">
                        <Stat label={ar.smart_import_stat_rows} value={summary.rows} />
                        <Stat label={ar.smart_import_stat_accounts} value={summary.unique_accounts} />
                        <Stat label={ar.smart_import_stat_create} value={summary.create} />
                        <Stat label={ar.smart_import_stat_update} value={summary.update} />
                        <Stat label={ar.smart_import_stat_unchanged} value={summary.unchanged} />
                        <Stat label={ar.smart_import_stat_deduplicated} value={summary.deduplicated} />
                        <Stat label={ar.smart_import_stat_warnings} value={summary.warnings} tone="warn" />
                        <Stat label={ar.smart_import_stat_blocked} value={summary.blocked} tone="error" />
                    </div>

                    <h4>{ar.smart_import_stage_plan}</h4>
                    {planCount === 0 ? (
                        <p className="desc">{ar.smart_import_plan_none}</p>
                    ) : (
                        <>
                            {missingAuthority && (
                                <div className="alert alert-warn">{ar.smart_import_cannot_create}</div>
                            )}
                            <ul className="smart-import__plan">
                                {plan!.classifications.map((entry) => (
                                    <li key={`c-${entry.name}`}>
                                        <span className="badge badge-soft">{ar.smart_import_plan_classification}</span>{' '}
                                        <strong>{entry.name}</strong>
                                    </li>
                                ))}
                                {plan!.entities.map((entry) => (
                                    <li key={`e-${entry.classification_id ?? entry.classification_name}-${entry.name}`}>
                                        <span className="badge badge-soft">{ar.smart_import_plan_entity}</span>{' '}
                                        <strong>{entry.name}</strong>
                                        {entry.classification_name !== null && (
                                            <> — {ar.smart_import_plan_new_parent}: {entry.classification_name}</>
                                        )}
                                    </li>
                                ))}
                                {/*
                                  * One line per Place, with the number of branches it
                                  * will serve. A shared depot used to appear once per
                                  * branch, which read as thirty-seven duplicate records
                                  * about to be created rather than one that is shared.
                                  */}
                                {plan!.distribution_places.map((entry) => (
                                    <li key={`p-${entry.classification_id ?? entry.classification_name}-${entry.name}`}>
                                        <span className="badge badge-soft">{ar.smart_import_plan_place}</span>{' '}
                                        <strong>{entry.name}</strong>
                                        {' — '}
                                        {ar.smart_import_plan_linked_to.replace(
                                            ':count', entry.entity_count.toLocaleString('ar'),
                                        )}
                                    </li>
                                ))}
                                {plan!.assignments > 0 && (
                                    <li key="assignments">
                                        <span className="badge badge-soft">{ar.smart_import_plan_assignment}</span>{' '}
                                        {ar.smart_import_plan_assignment_count.replace(
                                            ':count', plan!.assignments.toLocaleString('ar'),
                                        )}
                                    </li>
                                )}
                            </ul>
                        </>
                    )}

                    {/*
                      * What the importer decided on the operator's behalf. Never a
                      * refusal — every one of these rows applies — so it sits apart
                      * from the blockers and is grouped the same way.
                      */}
                    {Object.keys(summary.warned_by).length > 0 && (
                        <div className="alert alert-warn">
                            <p>{ar.smart_import_warnings_title}</p>
                            <ul>
                                {Object.entries(summary.warned_by).map(([warning, count]) => (
                                    <li key={warning}>
                                        {ar[warningKey(warning)]} — {count.toLocaleString('ar')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {summary.blocked > 0 && (
                        <div className="alert alert-error">
                            <p>{ar.smart_import_blocked_title.replace(':count', String(summary.blocked))}</p>
                            {/*
                              * Grouped by reason with a count. Nothing is truncated,
                              * because nothing repeats — and each group is reachable
                              * row by row through the «محظور» tab below.
                              */}
                            <ul>
                                {Object.entries(summary.blocked_by).map(([reason, count]) => (
                                    <li key={reason}>
                                        {ar[reasonKey(reason)]} — {count.toLocaleString('ar')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {/*
                      * Columns the apply will not write. The row still applies —
                      * a notes column that quietly had no effect reads as the
                      * import losing data, so it is said before the click.
                      */}
                    {summary.withheld !== undefined && (
                        <div className="alert alert-warn">
                            <p>{ar.smart_import_withheld_title}</p>
                            <ul>
                                {Object.entries(summary.withheld).map(([reason, count]) => (
                                    <li key={reason}>
                                        {ar[withheldKey(reason)]} — {count.toLocaleString('ar')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {/*
                      * Reported before the apply, which is when the fix is still
                      * a spreadsheet edit. A successful import that allocates
                      * nothing used to look identical to one that allocated
                      * everything.
                      */}
                    {summary.allocation_blocked !== undefined && (
                        <div className="alert alert-warning">
                            <p>{ar.smart_import_alloc_title}</p>
                            <ul>
                                {Object.entries(summary.allocation_blocked).map(([reason, count]) => (
                                    <li key={reason}>
                                        {ar[allocationReasonKey(reason)]} — {count.toLocaleString('ar')}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <h4>{ar.smart_import_rows_title}</h4>
                    {rows === null ? (
                        <button type="button" className="btn btn-sm" disabled={busy} onClick={() => void loadRows(1)}>
                            {ar.smart_import_rows_load}
                        </button>
                    ) : (
                        <>
                            <div className="smart-import__tabs">
                                {TABS.map((entry) => (
                                    <button
                                        key={entry.value || 'all'}
                                        type="button"
                                        className={entry.value === tab ? 'btn btn-sm' : 'btn btn-sm btn-ghost'}
                                        disabled={busy}
                                        onClick={() => { setTab(entry.value); void loadRows(1, entry.value); }}
                                    >
                                        {entry.label}
                                    </button>
                                ))}
                                <input
                                    type="search"
                                    value={search}
                                    placeholder={ar.smart_import_rows_search}
                                    onChange={(e) => setSearch(e.currentTarget.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            void loadRows(1, tab, e.currentTarget.value);
                                        }
                                    }}
                                />
                            </div>
                            <table className="table table-compact">
                                <tbody>
                                    {rows.rows.map((row) => (
                                        <tr key={row.row}>
                                            <td>#{row.row.toLocaleString('ar')}</td>
                                            <td>{row.account_number ?? ''}</td>
                                            <td>{rowLabel(row)}</td>
                                            <td>{(row.proposes ?? []).join('، ')}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {rows.rows.length === 0 && <p className="desc">{ar.smart_import_rows_none}</p>}
                            <div className="pager">
                                <button
                                    type="button"
                                    className="btn btn-sm"
                                    disabled={busy || rows.page <= 1}
                                    onClick={() => void loadRows(rows.page - 1)}
                                >
                                    {ar.smart_import_rows_prev}
                                </button>
                                <span>
                                    {ar.smart_import_rows_page
                                        .replace(':page', String(rows.page))
                                        .replace(':last', String(rows.last_page))}
                                </span>
                                <button
                                    type="button"
                                    className="btn btn-sm"
                                    disabled={busy || rows.page >= rows.last_page}
                                    onClick={() => void loadRows(rows.page + 1)}
                                >
                                    {ar.smart_import_rows_next}
                                </button>
                            </div>
                        </>
                    )}

                    {canOfferApply(view.capabilities, summary.valid) ? (
                        <button
                            type="button"
                            className="btn"
                            disabled={applying}
                            onClick={() => void apply()}
                        >
                            {applying
                                ? ar.smart_import_applying + ' ' + ar.smart_import_progress.replace(':chunks', String(progress))
                                : ar.smart_import_apply}
                        </button>
                    ) : (
                        <p className="desc">{ar.smart_import_no_authority}</p>
                    )}
                </div>
            )}

            {!capabilities.can_import && <p className="desc">{ar.import_denied}</p>}
        </details>
    );
}

/**
 * The full label for a row, resolving both keys through `ar`.
 *
 * A blocked row carries its reason inline, and a row the importer decided
 * something about carries its warnings. Indexing `ar` by the returned unions
 * means a key missing from the translation file is a compile error rather than an
 * "undefined" on screen.
 */
function rowLabel(row: SmartImportRow): string {
    const base = ar[rowStatusKey(row)];

    if (row.status === 'blocked') {
        return base + ' — ' + ar[reasonKey(row.reason ?? '')];
    }

    const warnings = row.warnings ?? [];

    return warnings.length === 0
        ? base
        : base + ' — ' + warnings.map((warning) => ar[warningKey(warning)]).join('، ');
}

function Stat({ label, value, tone }: { label: string; value: number; tone?: 'warn' | 'error' }) {
    const cls = value === 0
        ? 'badge badge-soft'
        : tone === 'error' ? 'badge badge-error' : tone === 'warn' ? 'badge badge-warn' : 'badge badge-ok';
    return <span className={cls}>{label}: {value.toLocaleString('ar')}</span>;
}
