import { useEffect, useState } from 'react';
import {
    excelLabDownloadUrl,
    excelLabUnverifiedDownloadUrl,
    fetchAdminExcelLabJobs,
    PaginatedJobs,
    translateJobState,
} from '../../api/excelLab';
import { friendlyMessage } from '../../api/client';
import { Select } from '../../components/Select';
import { ar } from '../../i18n/ar';

/**
 * Admin → /admin/excel-lab/jobs
 *
 * Cross-user list of all Excel Lab jobs. Read-only. Each row links to
 * downloads (regular output for ready jobs, UNVERIFIED output for
 * verify_failed jobs — both fire cross_user audit rows on the server).
 */
export default function AdminExcelLabJobsPage() {
    const [page, setPage] = useState<PaginatedJobs | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [stateFilter, setStateFilter] = useState<string>('');
    const [pageNum, setPageNum] = useState(1);

    useEffect(() => {
        fetchAdminExcelLabJobs({ page: pageNum, perPage: 25, state: stateFilter || undefined })
            .then(setPage)
            .catch((e) => setError(friendlyMessage(e, ar.excel_admin_err_load)));
    }, [pageNum, stateFilter]);

    return (
        <div className="page">
            <header className="page-header">
                <h1>{ar.excel_admin_title}</h1>
                <p>{ar.excel_admin_subtitle}</p>
            </header>
            <div className="gold-rule" />

            <section className="card">
                <div style={{ display: 'flex', gap: 8, alignItems: 'center', marginBlockEnd: 12 }}>
                    <label>
                        <span>{ar.excel_admin_filter_label}</span>
                        <Select
                            value={stateFilter}
                            placeholder={ar.excel_state_filter_all}
                            options={['ready', 'failed', 'awaiting_confirm', 'queued'].map((state) => ({
                                value: state,
                                label: translateJobState(state),
                            }))}
                            onChange={(next) => { setStateFilter(next); setPageNum(1); }}
                        />
                    </label>
                </div>

                {error && <p className="msg-error">{error}</p>}
                {page === null && !error && <p>{ar.excel_lab_loading}</p>}

                {page && (
                    <>
                        <table style={{ width: '100%', fontSize: 13 }}>
                            <thead>
                                <tr>
                                    <th>{ar.excel_jobs_col_id}</th>
                                    <th>{ar.excel_jobs_col_format}</th>
                                    <th>{ar.excel_jobs_col_state}</th>
                                    <th>{ar.excel_jobs_col_matched}</th>
                                    <th>{ar.excel_jobs_col_duration}</th>
                                    <th>{ar.excel_jobs_col_download}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.data.map((job) => (
                                    <tr key={job.uuid}>
                                        <td><code>{job.uuid.slice(0, 8)}…</code></td>
                                        <td>{ar.excel_format_label(job.format_key)}</td>
                                        <td>{translateJobState(job.state)}</td>
                                        <td>{job.matched_count}/{job.parsed_count}</td>
                                        <td>{job.duration_ms !== null ? ar.excel_jobs_duration((job.duration_ms / 1000).toFixed(1)) : ar.excel_lab_none}</td>
                                        <td>
                                            {job.has_output && (
                                                <a href={excelLabDownloadUrl(job.uuid)}>{ar.excel_jobs_download_output}</a>
                                            )}
                                            {job.has_unverified_output && (
                                                <a href={excelLabUnverifiedDownloadUrl(job.uuid)} className="msg-warn">
                                                    {ar.excel_admin_download_unverified}
                                                </a>
                                            )}
                                            {!job.has_output && !job.has_unverified_output && ar.excel_lab_none}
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
