import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    excelLabDownloadUrl,
    failureCodeToArabic,
    fetchMyExcelLabJobs,
    PaginatedJobs,
    translateJobState,
} from '../../api/excelLab';
import { friendlyMessage } from '../../api/client';
import { ar } from '../../i18n/ar';

/**
 * Excel Lab — recent jobs (caller's own).
 *
 * Mounted at `/tools/excel-lab/history`. Shows the last N jobs the
 * authenticated user submitted, most recent first. Read-only.
 *
 * Cross-user lists live behind the admin gate at `/admin/excel-lab/jobs`.
 */
export default function MyExcelLabJobsPage() {
    const [page, setPage] = useState<PaginatedJobs | null>(null);
    const [pageNum, setPageNum] = useState(1);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        fetchMyExcelLabJobs({ page: pageNum, perPage: 25 })
            .then(setPage)
            .catch((e) => setError(friendlyMessage(e, ar.excel_history_err_load)));
    }, [pageNum]);

    return (
        <div className="page">
            <header className="page-header">
                <h1>{ar.excel_history_title}</h1>
                <p>{ar.excel_history_subtitle}</p>
            </header>
            <div className="gold-rule" />

            <section className="card">
                <p style={{ marginBlockEnd: 12 }}>
                    <Link to="/tools/excel-lab" className="btn btn-secondary btn-sm">{ar.excel_history_to_hub}</Link>
                </p>

                {error && <p className="msg-error">{error}</p>}
                {page === null && !error && <p>{ar.excel_lab_loading}</p>}

                {page && page.data.length === 0 && (
                    <p>{ar.excel_history_empty_lead} <Link to="/tools/excel-lab">{ar.excel_history_empty_link}</Link>.</p>
                )}

                {page && page.data.length > 0 && (
                    <>
                        <table style={{ width: '100%', fontSize: 13 }}>
                            <thead>
                                <tr>
                                    <th>{ar.excel_jobs_col_id}</th>
                                    <th>{ar.excel_jobs_col_format}</th>
                                    <th>{ar.excel_jobs_col_state}</th>
                                    <th>{ar.excel_jobs_col_matched}</th>
                                    <th>{ar.excel_jobs_col_date}</th>
                                    <th>{ar.excel_jobs_col_download}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.data.map((job) => (
                                    <tr key={job.uuid}>
                                        <td><code>{job.uuid.slice(0, 8)}…</code></td>
                                        <td>{ar.excel_format_label(job.format_key)}</td>
                                        <td>
                                            <strong>{translateJobState(job.state)}</strong>
                                            {job.state === 'failed' && job.failure_code && (
                                                <span className="msg-error" style={{ fontSize: 11, marginInlineStart: 6 }}>
                                                    {failureCodeToArabic(job.failure_code)}
                                                </span>
                                            )}
                                        </td>
                                        <td>{job.matched_count}/{job.parsed_count}</td>
                                        <td>{job.completed_at ? new Date(job.completed_at).toLocaleString('ar-EG', { hour12: false }) : ar.excel_lab_none}</td>
                                        <td>
                                            {job.has_output
                                                ? <a href={excelLabDownloadUrl(job.uuid)}>{ar.excel_jobs_download_output}</a>
                                                : ar.excel_lab_none}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        <div style={{ display: 'flex', justifyContent: 'space-between', marginBlockStart: 12 }}>
                            <button type="button" disabled={page.meta.current_page <= 1}
                                onClick={() => setPageNum((p) => Math.max(1, p - 1))}>{ar.pager_prev}</button>
                            <span>{ar.excel_jobs_pager_summary(page.meta.current_page, page.meta.last_page, page.meta.total)}</span>
                            <button type="button" disabled={page.meta.current_page >= page.meta.last_page}
                                onClick={() => setPageNum((p) => p + 1)}>{ar.pager_next}</button>
                        </div>
                    </>
                )}
            </section>
        </div>
    );
}
