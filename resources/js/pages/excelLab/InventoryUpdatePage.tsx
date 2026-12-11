import { FormEvent, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    detailCodeToArabic,
    DiffPreview,
    ExcelJob,
    excelLabDownloadUrl,
    failureCodeToArabic,
    OutcomeBreakdown,
    OutcomeStatus,
    translateOutcomeStatus,
    uploadExcelLabJob,
} from '../../api/excelLab';
import { friendlyMessage, isAuthError } from '../../api/client';
import { ar } from '../../i18n/ar';
import ExcelLabToolHeader from './components/ExcelLabToolHeader';
import ExcelLabStepFlow from './components/ExcelLabStepFlow';
import FileField from './components/FileField';
import JobStatePill from './components/JobStatePill';
import Metric from './components/Metric';
import SessionExpiredBanner from './components/SessionExpiredBanner';
import QueueStuckHint from './components/QueueStuckHint';
import { useExcelLabCancel } from './hooks/useExcelLabCancel';
import { useExcelLabConfirm } from './hooks/useExcelLabConfirm';
import { useExcelLabJobPolling } from './hooks/useExcelLabJobPolling';

export default function InventoryUpdatePage() {
    const [inputFile, setInputFile] = useState<File | null>(null);
    const [referenceFile, setReferenceFile] = useState<File | null>(null);
    const [retainInput, setRetainInput] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [job, setJob] = useState<ExcelJob | null>(null);
    const [preview, setPreview] = useState<DiffPreview | null>(null);
    const [outcomes, setOutcomes] = useState<OutcomeBreakdown | null>(null);
    const [showChangedOnly, setShowChangedOnly] = useState(true);
    const [sessionExpired, setSessionExpired] = useState(false);
    // `finalizing` flips the moment a confirm POST returns successfully.
    // Production runs QUEUE_CONNECTION=database, so confirm responds 202
    // BEFORE the worker has touched the job — DB state is still
    // `awaiting_confirm`. Without this flag the render falls back into
    // the preview branch and the user re-sees the confirm button.
    // While `finalizing` is true, the SPA polls the status endpoint and
    // hides the preview/cancel/confirm controls. Cleared when the job
    // reaches a terminal state, on reset, or if confirm fails.
    const [finalizing, setFinalizing] = useState(false);

    const { stopPoll } = useExcelLabJobPolling({
        job, setJob, preview, setPreview, outcomes, setOutcomes,
        finalizing, setFinalizing, sessionExpired, setSessionExpired,
        setError,
        errorKeys: { jobState: ar.excel_lab_err_job_state, previewLoad: ar.excel_lab_err_preview_load },
    });

    const { confirm: onConfirm, confirming } = useExcelLabConfirm({
        job, setJob, setPreview, setFinalizing, setSessionExpired, setError,
        errorKey: ar.excel_lab_err_confirm,
        clearErrorOnStart: true,
    });

    const { cancel: onCancel, cancelling } = useExcelLabCancel({
        job, setJob, setPreview, setSessionExpired, setError,
        errorKey: ar.excel_lab_err_cancel,
        clearErrorOnStart: true,
    });

    async function onSubmit(event: FormEvent) {
        event.preventDefault();
        setError(null);
        if (!inputFile || !referenceFile) {
            setError(ar.inv_update_err_files_required);
            return;
        }
        setSubmitting(true);
        try {
            const created = await uploadExcelLabJob({
                formatKey: 'inventory-update-v1',
                input: inputFile,
                reference: referenceFile,
                retainInput,
            });
            setJob(created);
            setPreview(null);
            setOutcomes(null);
        } catch (e) {
            if (isAuthError(e)) { setSessionExpired(true); return; }
            setError(friendlyMessage(e, ar.inv_update_err_upload_failed));
        } finally {
            setSubmitting(false);
        }
    }

    function reset() {
        stopPoll();
        setJob(null);
        setPreview(null);
        setOutcomes(null);
        setInputFile(null);
        setReferenceFile(null);
        setRetainInput(false);
        setError(null);
        setFinalizing(false);
    }

    const groupedPreview = useMemo(() => groupPreviewByRow(preview, showChangedOnly), [preview, showChangedOnly]);

    return (
        <div className="page">
            <ExcelLabToolHeader
                title={ar.inv_update_title}
                subtitle={ar.inv_update_subtitle}
            />

            <ExcelLabStepFlow
                steps={[
                    { num: 1, label: ar.excel_lab_step_upload },
                    { num: 2, label: ar.excel_lab_step_preview },
                    { num: 3, label: ar.excel_lab_step_confirm },
                    { num: 4, label: ar.excel_lab_step_download },
                ]}
            />

            {sessionExpired && <SessionExpiredBanner />}

            {!sessionExpired && !job && (
                <form onSubmit={onSubmit} className="card excel-form">
                    <h2>{ar.excel_lab_stage_pick_files}</h2>
                    <p className="desc">{ar.inv_update_intro_lead}</p>

                    <FileField
                        label={ar.inv_update_input_label}
                        hint={ar.inv_update_input_hint}
                        accept=".txt,text/plain"
                        file={inputFile}
                        onChange={setInputFile}
                        required
                    />

                    <FileField
                        label={ar.inv_update_ref_label}
                        hint={ar.inv_update_ref_hint}
                        accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        file={referenceFile}
                        onChange={setReferenceFile}
                        required
                    />

                    <label className="excel-form__check">
                        <input
                            type="checkbox"
                            checked={retainInput}
                            onChange={(e) => setRetainInput(e.target.checked)}
                        />
                        <span>
                            {ar.inv_update_retain_label}
                            <small>{ar.inv_update_retain_note}</small>
                        </span>
                    </label>

                    {error && <p className="msg-error">{error}</p>}

                    <div className="excel-form__actions">
                        <button type="submit" className="btn" disabled={submitting}>
                            {submitting ? ar.excel_lab_busy_uploading : ar.inv_update_btn_start}
                        </button>
                        <span className="excel-form__hint">{ar.excel_lab_preview_hint}</span>
                    </div>
                </form>
            )}

            {!sessionExpired && job && job.state === 'awaiting_confirm' && !finalizing && (
                <section className="card excel-stage">
                    <header className="excel-stage__head">
                        <h2>{ar.excel_lab_stage_preview_title}</h2>
                        <JobStatePill state={job.state} />
                    </header>
                    <p className="excel-stage__id">{ar.excel_lab_id_prefix} <code>{job.uuid}</code></p>

                    <div className="metric-grid excel-counts">
                        <Metric label={ar.excel_lab_metric_parsed} value={job.parsed_count} />
                        <Metric label={ar.excel_lab_metric_matched} value={job.matched_count} tone="ok" />
                        <Metric label={ar.excel_lab_metric_ambiguous} value={job.ambiguous_count} tone={job.ambiguous_count > 0 ? 'warn' : undefined} />
                        <Metric label={ar.excel_lab_metric_conflict} value={job.conflict_count} tone={job.conflict_count > 0 ? 'warn' : undefined} />
                        <Metric label={ar.excel_lab_metric_errors} value={job.error_count} tone={job.error_count > 0 ? 'error' : undefined} />
                    </div>

                    {preview ? (
                        <>
                            <p className="excel-stage__summary">
                                {ar.excel_lab_preview_summary(preview.changed_count, preview.unchanged_count)}
                            </p>
                            {job.superseded_count > 0 && (
                                <p className="msg-warn">
                                    {ar.inv_update_superseded_preview(job.superseded_count)}
                                </p>
                            )}
                            {preview.entries_truncated && (
                                <p className="msg-warn">
                                    {ar.excel_lab_preview_truncated(preview.entries.length)}
                                </p>
                            )}
                            <label className="excel-form__check">
                                <input
                                    type="checkbox"
                                    checked={showChangedOnly}
                                    onChange={(e) => setShowChangedOnly(e.target.checked)}
                                />
                                <span>{ar.excel_lab_show_changed_only}</span>
                            </label>
                            <details className="excel-diff">
                                <summary>{ar.excel_lab_diff_details(groupedPreview.totalRows, groupedPreview.totalEntries)}</summary>
                                <div className="excel-diff__body">
                                    {groupedPreview.rows.map((rowGroup) => (
                                        <div key={`${rowGroup.sheet}-${rowGroup.row}`} className="excel-diff__row">
                                            <strong>{ar.excel_lab_diff_row_label(rowGroup.sheet, rowGroup.row)}</strong>
                                            <ul>
                                                {rowGroup.entries.map((e, i) => (
                                                    <li key={i}>
                                                        <span className="excel-diff__col">{e.column}:</span>{' '}
                                                        <em>{e.existing || '∅'}</em> → <strong>{e.planned}</strong>
                                                        {e.will_change ? '' : ar.excel_lab_no_change_tag}
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ))}
                                </div>
                            </details>
                        </>
                    ) : (
                        <p className="excel-stage__loading">{ar.excel_lab_loading_preview}</p>
                    )}

                    {error && <p className="msg-error">{error}</p>}
                    <div className="excel-stage__actions">
                        <button type="button" className="btn" onClick={onConfirm} disabled={confirming || preview === null}>
                            {confirming ? ar.excel_lab_busy_confirming : ar.excel_lab_btn_confirm_write}
                        </button>
                        <button type="button" className="btn btn-secondary" onClick={onCancel} disabled={cancelling}>
                            {cancelling ? ar.excel_lab_busy_cancelling : ar.excel_lab_btn_cancel}
                        </button>
                    </div>
                </section>
            )}

            {!sessionExpired && job && (job.state !== 'awaiting_confirm' || finalizing) && (
                <section className="card excel-stage">
                    <header className="excel-stage__head">
                        <h2>{
                            job.is_terminal && job.state === 'ready' ? ar.excel_lab_stage_output_ready
                            : finalizing ? ar.excel_lab_stage_finalizing
                            : ar.excel_lab_stage_job_status
                        }</h2>
                        <JobStatePill state={job.state} />
                    </header>
                    <p className="excel-stage__id">{ar.excel_lab_id_prefix} <code>{job.uuid}</code></p>

                    <RetentionIndicator job={job} />

                    {!job.is_terminal && finalizing && (
                        <p className="excel-stage__loading">{ar.excel_lab_finalizing_note}</p>
                    )}
                    {!job.is_terminal && !finalizing && (
                        <p className="excel-stage__loading">{ar.excel_lab_processing_note}</p>
                    )}
                    <QueueStuckHint state={job.state} />

                    {job.is_terminal && job.state === 'ready' && (
                        <>
                            <div className="metric-grid excel-counts">
                                <Metric label={ar.excel_lab_metric_parsed} value={job.parsed_count} />
                                <Metric label={ar.excel_lab_metric_matched} value={job.matched_count} tone="ok" />
                                <Metric label={ar.excel_lab_metric_unmatched} value={job.parsed_count - job.matched_count - job.ambiguous_count - job.conflict_count - job.error_count} />
                                <Metric label={ar.excel_lab_metric_ambiguous} value={job.ambiguous_count} tone={job.ambiguous_count > 0 ? 'warn' : undefined} />
                                <Metric label={ar.excel_lab_metric_conflict} value={job.conflict_count} tone={job.conflict_count > 0 ? 'warn' : undefined} />
                                <Metric label={ar.excel_lab_metric_errors} value={job.error_count} tone={job.error_count > 0 ? 'error' : undefined} />
                            </div>
                            {job.superseded_count > 0 && (
                                <p className="msg-warn">
                                    {ar.inv_update_superseded_ready(job.superseded_count)}
                                </p>
                            )}
                            {job.has_output ? (
                                <a href={excelLabDownloadUrl(job.uuid)} className="btn">{ar.excel_lab_btn_download_output}</a>
                            ) : (
                                <p className="msg-warn">{ar.inv_update_no_output}</p>
                            )}
                            {outcomes && <OutcomePanel outcomes={outcomes} />}
                        </>
                    )}
                    {job.is_terminal && job.state === 'failed' && (
                        <p className="msg-error">{failureCodeToArabic(job.failure_code)}</p>
                    )}
                    {error && <p className="msg-error">{error}</p>}
                    {job.is_terminal && (
                        <div className="excel-stage__actions">
                            <button type="button" className="btn btn-secondary" onClick={reset}>{ar.excel_lab_btn_new_job}</button>
                            <Link to="/tools/excel-lab/history" className="btn btn-ghost btn-sm">{ar.excel_lab_view_history}</Link>
                        </div>
                    )}
                </section>
            )}
        </div>
    );
}


function RetentionIndicator({ job }: { job: ExcelJob }) {
    const r = job.input_retention;
    if (r.deleted_at) {
        return <p className="msg-info">{ar.excel_lab_input_deleted_after_processing}</p>;
    }
    if (r.opted_in && r.retained_until) {
        const ts = new Date(r.retained_until).toLocaleString('ar-EG', { hour12: false });
        return <p className="msg-info">{ar.excel_lab_retained_until(ts)}</p>;
    }
    return null;
}

function OutcomePanel({ outcomes }: { outcomes: OutcomeBreakdown }) {
    const order: OutcomeStatus[] = ['matched', 'unmatched', 'ambiguous', 'conflict', 'error'];
    return (
        <details className="excel-outcomes">
            <summary>{ar.excel_lab_outcomes_title}</summary>
            <div className="excel-outcomes__body">
                {order.map((status) => {
                    const bucket = outcomes.buckets[status];
                    if (!bucket || bucket.count === 0) return null;
                    return (
                        <div key={status} className="excel-outcomes__bucket">
                            <p>
                                <strong>{translateOutcomeStatus(status)}</strong>: {bucket.count}
                                {bucket.sample_truncated ? ar.excel_lab_outcome_sample(bucket.sample.length) : ''}
                            </p>
                            {bucket.sample.length > 0 && (
                                <ul>
                                    {bucket.sample.map((s) => (
                                        <li key={s.record_index}>
                                            {ar.excel_lab_outcome_record(s.record_index)}{s.detail_code ? ` — ${detailCodeToArabic(s.detail_code)}` : ''}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    );
                })}
            </div>
        </details>
    );
}

interface RowGroup {
    sheet: string;
    row: number;
    entries: DiffPreview['entries'];
}

function groupPreviewByRow(preview: DiffPreview | null, showChangedOnly: boolean):
    { rows: RowGroup[]; totalRows: number; totalEntries: number }
{
    if (preview === null) return { rows: [], totalRows: 0, totalEntries: 0 };
    const filtered = showChangedOnly
        ? preview.entries.filter((e) => e.will_change)
        : preview.entries;
    const map = new Map<string, RowGroup>();
    for (const e of filtered) {
        const key = `${e.sheet}|${e.row}`;
        const existing = map.get(key);
        if (existing) {
            existing.entries.push(e);
        } else {
            map.set(key, { sheet: e.sheet, row: e.row, entries: [e] });
        }
    }
    const rows = Array.from(map.values()).sort((a, b) => a.row - b.row);
    return { rows, totalRows: rows.length, totalEntries: filtered.length };
}

