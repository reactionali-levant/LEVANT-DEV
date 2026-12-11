import { FormEvent, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    ExcelJob,
    failureCodeToArabic,
    fetchExcelLabInspection,
    fetchExcelLabJob,
    InspectionReport,
    RiskFlag,
    sheetVisibilityToArabic,
    translateRiskCode,
    uploadExcelLabInspection,
} from '../../api/excelLab';
import { friendlyMessage, isAuthError } from '../../api/client';
import { ar } from '../../i18n/ar';
import ExcelLabToolHeader from './components/ExcelLabToolHeader';
import ExcelLabStepFlow from './components/ExcelLabStepFlow';
import FileField from './components/FileField';
import JobStatePill from './components/JobStatePill';
import SessionExpiredBanner from './components/SessionExpiredBanner';
import QueueStuckHint from './components/QueueStuckHint';

/**
 * Excel Lab — Workbook Inspector.
 *
 * Read-only XLSX upload + structural analysis. Users see:
 *   - risk flags with friendly Arabic descriptions
 *   - per-sheet shape (rows × cols, merged, formulas, header guess)
 *   - named ranges (count + names + values)
 *   - external-link entry filenames (when present)
 *
 * No writes. No download. The original file is deleted after analysis
 * unless retention is opted in.
 */
export default function WorkbookInspectorPage() {
    const [inputFile, setInputFile] = useState<File | null>(null);
    const [retainInput, setRetainInput] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [job, setJob] = useState<ExcelJob | null>(null);
    const [report, setReport] = useState<InspectionReport | null>(null);
    const [sessionExpired, setSessionExpired] = useState(false);
    const pollRef = useRef<number | null>(null);

    useEffect(() => () => stopPoll(), []);

    useEffect(() => {
        if (sessionExpired) { stopPoll(); return; }
        if (job === null) return;
        if (job.is_terminal) {
            stopPoll();
            if (job.has_inspection_report && report === null) {
                fetchExcelLabInspection(job.uuid)
                    .then(setReport)
                    .catch((e) => {
                        if (isAuthError(e)) { stopPoll(); setSessionExpired(true); return; }
                        setError(friendlyMessage(e, ar.excel_inspect_err_report_load));
                    });
            }
            return;
        }
        if (pollRef.current !== null) return;
        pollRef.current = window.setInterval(async () => {
            try {
                setJob(await fetchExcelLabJob(job.uuid));
            } catch (e) {
                if (isAuthError(e)) { stopPoll(); setSessionExpired(true); return; }
                setError(friendlyMessage(e, ar.excel_lab_err_job_state));
            }
        }, 1500);
    }, [job, report, sessionExpired]);

    function stopPoll() {
        if (pollRef.current !== null) {
            window.clearInterval(pollRef.current);
            pollRef.current = null;
        }
    }

    async function onSubmit(event: FormEvent) {
        event.preventDefault();
        setError(null);
        if (!inputFile) {
            setError(ar.excel_inspect_err_file_required);
            return;
        }
        setSubmitting(true);
        try {
            const created = await uploadExcelLabInspection({ input: inputFile, retainInput });
            setJob(created);
            setReport(null);
        } catch (e) {
            if (isAuthError(e)) { setSessionExpired(true); return; }
            setError(friendlyMessage(e, ar.excel_inspect_err_upload_failed));
        } finally {
            setSubmitting(false);
        }
    }

    function reset() {
        stopPoll();
        setJob(null);
        setReport(null);
        setInputFile(null);
        setRetainInput(false);
        setError(null);
    }

    return (
        <div className="page">
            <ExcelLabToolHeader
                title={ar.excel_inspect_title}
                subtitle={ar.excel_inspect_subtitle}
            />

            <ExcelLabStepFlow
                steps={[
                    { num: 1, label: ar.excel_inspect_step_upload },
                    { num: 2, label: ar.excel_inspect_step_analyze },
                    { num: 3, label: ar.excel_inspect_step_review },
                ]}
            />

            {sessionExpired && <SessionExpiredBanner />}

            {!sessionExpired && !job && (
                <form onSubmit={onSubmit} className="card excel-form">
                    <h2>{ar.excel_inspect_stage_pick}</h2>
                    <p className="desc">{ar.excel_inspect_pick_desc}</p>

                    <FileField
                        label={ar.excel_inspect_file_label}
                        hint={ar.excel_inspect_file_hint}
                        accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        file={inputFile}
                        onChange={setInputFile}
                        required
                    />

                    <label className="excel-form__check">
                        <input
                            type="checkbox"
                            checked={retainInput}
                            onChange={(e) => setRetainInput(e.target.checked)}
                        />
                        <span>
                            {ar.excel_inspect_retain_label}
                            <small>{ar.excel_inspect_retain_note}</small>
                        </span>
                    </label>

                    {error && <p className="msg-error">{error}</p>}

                    <div className="excel-form__actions">
                        <button type="submit" className="btn" disabled={submitting}>
                            {submitting ? ar.excel_inspect_busy_uploading : ar.excel_inspect_btn_analyze}
                        </button>
                        <span className="excel-form__hint">{ar.excel_inspect_form_hint}</span>
                    </div>
                </form>
            )}

            {!sessionExpired && job && !job.is_terminal && (
                <section className="card excel-stage">
                    <header className="excel-stage__head">
                        <h2>{ar.excel_inspect_stage_analyzing}</h2>
                        <JobStatePill state={job.state} />
                    </header>
                    <p className="excel-stage__id">{ar.excel_lab_id_prefix} <code>{job.uuid}</code></p>
                    <p className="excel-stage__loading">{ar.excel_inspect_analyzing_note}</p>
                    <QueueStuckHint state={job.state} />
                </section>
            )}

            {!sessionExpired && job && job.is_terminal && job.state === 'failed' && (
                <section className="card excel-stage">
                    <header className="excel-stage__head">
                        <h2>{ar.excel_inspect_stage_failed}</h2>
                        <JobStatePill state={job.state} />
                    </header>
                    <p className="excel-stage__id">{ar.excel_lab_id_prefix} <code>{job.uuid}</code></p>
                    <p className="msg-error">{failureCodeToArabic(job.failure_code)}</p>
                    <div className="excel-stage__actions">
                        <button type="button" className="btn btn-secondary" onClick={reset}>{ar.excel_inspect_btn_analyze_other}</button>
                    </div>
                </section>
            )}

            {!sessionExpired && job && job.is_terminal && job.state === 'ready' && report && (
                <ReportView report={report} job={job} onReset={reset} />
            )}
        </div>
    );
}

function ReportView({ report, job, onReset }: { report: InspectionReport; job: ExcelJob; onReset: () => void }) {
    return (
        <section className="card excel-stage">
            <header className="excel-stage__head">
                <h2>{ar.excel_inspect_stage_report}</h2>
                <JobStatePill state={job.state} />
            </header>
            <p className="excel-stage__id">{ar.excel_lab_id_prefix} <code>{report.job_uuid}</code></p>

            {report.risk_flags.length > 0 && (
                <div className="excel-risk-list">
                    {report.risk_flags.map((f, i) => (
                        <RiskFlagLine key={i} flag={f} />
                    ))}
                </div>
            )}

            <div className="metric-grid excel-counts">
                <Metric label={ar.excel_inspect_metric_sheets} value={report.total_sheets} />
                <Metric label={ar.excel_inspect_metric_hidden} value={report.hidden_sheets} tone={report.hidden_sheets > 0 ? 'warn' : undefined} />
                <Metric label={ar.excel_inspect_metric_cells} value={report.total_cells} />
                <Metric label={ar.excel_inspect_metric_formulas} value={report.total_formulas} />
                <Metric label={ar.excel_inspect_metric_merged} value={report.total_merged_ranges} />
            </div>

            <div className="excel-pill-row">
                {report.has_macros && <span className="badge badge-error">{ar.excel_inspect_badge_macros}</span>}
                {report.has_external_links && <span className="badge badge-warn">{ar.excel_inspect_badge_ext_links}</span>}
                {!report.has_macros && !report.has_external_links && (
                    <span className="badge badge-ok">{ar.excel_inspect_badge_clean}</span>
                )}
            </div>

            <h3>{ar.excel_inspect_sheets_title}</h3>
            <div className="admin-table-wrap admin-table-wrap--scroll">
                <table className="admin-table">
                    <thead>
                        <tr>
                            <th>{ar.excel_inspect_col_name}</th>
                            <th>{ar.excel_inspect_col_state}</th>
                            <th>{ar.excel_inspect_col_dimensions}</th>
                            <th>{ar.excel_inspect_col_merged}</th>
                            <th>{ar.excel_inspect_col_formulas}</th>
                            <th>{ar.excel_inspect_col_header_row}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {report.sheets.map((s) => (
                            <tr key={s.name}>
                                <td><code>{s.name}</code></td>
                                <td>{s.hidden ? <span className="badge badge-warn">{sheetVisibilityToArabic(s.state)}</span> : ar.excel_inspect_sheet_visible}</td>
                                <td>{s.max_row} × {s.max_column}</td>
                                <td>{s.merged_count}</td>
                                <td>{s.formula_count}</td>
                                <td>
                                    {s.header_row_guess !== null ? (
                                        <details>
                                            <summary>{ar.excel_inspect_header_summary(s.header_row_guess, s.header_values.length)}</summary>
                                            <ul className="excel-inline-list">
                                                {s.header_values.map((h, i) => (
                                                    <li key={i}>{h.column}: {h.value}</li>
                                                ))}
                                            </ul>
                                        </details>
                                    ) : ar.excel_lab_none}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {report.named_ranges.length > 0 && (
                <>
                    <h3>{ar.excel_inspect_named_ranges(report.named_ranges.length)}</h3>
                    <ul className="excel-inline-list">
                        {report.named_ranges.map((r, i) => (
                            <li key={i}><strong>{r.name}</strong> = {r.value}</li>
                        ))}
                    </ul>
                </>
            )}

            {report.external_link_urls.length > 0 && (
                <>
                    <h3>{ar.excel_inspect_ext_links_title}</h3>
                    <ul className="excel-inline-list">
                        {report.external_link_urls.map((u, i) => <li key={i}>{u}</li>)}
                    </ul>
                </>
            )}

            <RetentionLine job={job} />

            <div className="excel-stage__actions">
                <button type="button" className="btn btn-secondary" onClick={onReset}>{ar.excel_inspect_btn_analyze_other}</button>
                <Link to="/tools/excel-lab/history" className="btn btn-ghost btn-sm">{ar.excel_lab_view_history}</Link>
            </div>
        </section>
    );
}

function Metric({ label, value, tone }: { label: string; value: number; tone?: 'ok' | 'warn' | 'error' }) {
    const cls = tone === 'ok' ? 'stat__value stat__value--ok'
              : tone === 'error' ? 'stat__value stat__value--error'
              : 'stat__value';
    const valueStyle = tone === 'warn' ? { color: 'var(--warn)' } : undefined;
    return (
        <div className="stat">
            <div className="stat__label">{label}</div>
            <div className={cls} style={valueStyle}>{value.toLocaleString('ar-EG')}</div>
        </div>
    );
}

function RetentionLine({ job }: { job: ExcelJob }) {
    if (job.input_retention.deleted_at) {
        return <p className="msg-info">{ar.excel_inspect_retain_deleted}</p>;
    }
    if (job.input_retention.opted_in && job.input_retention.retained_until) {
        const ts = new Date(job.input_retention.retained_until).toLocaleString('ar-EG', { hour12: false });
        return <p className="msg-info">{ar.excel_inspect_retained_until(ts)}</p>;
    }
    return null;
}

function RiskFlagLine({ flag }: { flag: RiskFlag }) {
    const cls = flag.severity === 'high' ? 'msg-error'
              : flag.severity === 'medium' ? 'msg-warn'
              : 'msg-info';
    return <p className={cls}>{translateRiskCode(flag.code)} {flag.detail ? `(${flag.detail})` : ''}</p>;
}
