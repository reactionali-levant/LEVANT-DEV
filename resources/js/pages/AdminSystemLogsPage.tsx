import { useEffect, useState } from 'react';
import {
    adminListSystemLogEntries,
    adminListSystemLogFiles,
    SystemLogCatalog,
    SystemLogEntry,
    SystemLogPage,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

/**
 * Read-only application log, for administrators.
 *
 * The page exists so that investigating an intake or transport failure does not
 * mean an SSH session and `grep`. Everything on screen is server-filtered: the
 * level, module and search narrow the query rather than the rendered rows, so a
 * search across a large file never becomes a large response.
 *
 * The row is deliberately terse — time, level, module, event, one line of
 * summary. Context and stack traces live in the detail panel, because a table
 * cell holding a JSON blob is how a log viewer stops being readable at exactly
 * the moment somebody needs it.
 */

const LEVEL_CLASS: Record<string, string> = {
    ERROR: 'badge badge-error',
    WARNING: 'badge badge-warn',
    INFO: 'badge',
    DEBUG: 'badge',
};

function moduleLabel(module: string): string {
    const labels: Record<string, string> = {
        intake: ar.syslog_module_intake,
        lookup: ar.syslog_module_lookup,
        starlink: ar.syslog_module_starlink,
        accounts: ar.syslog_module_accounts,
        excel_lab: ar.syslog_module_excel_lab,
        system: ar.syslog_module_system,
    };
    return labels[module] ?? module;
}

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function AdminSystemLogsPage() {
    const [catalog, setCatalog] = useState<SystemLogCatalog | null>(null);
    const [page, setPage] = useState<SystemLogPage | null>(null);
    const [entries, setEntries] = useState<SystemLogEntry[]>([]);
    const [selected, setSelected] = useState<SystemLogEntry | null>(null);
    const [showTrace, setShowTrace] = useState(false);

    const [file, setFile] = useState('');
    const [level, setLevel] = useState('');
    const [module, setModule] = useState('');
    const [q, setQ] = useState('');

    const [loading, setLoading] = useState(true);
    const [loadingMore, setLoadingMore] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function loadCatalog() {
        try {
            const next = await adminListSystemLogFiles();
            setCatalog(next);
            if (!file && next.files.length > 0) setFile(next.files[0].id);
            return next;
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
            return null;
        }
    }

    async function load(fileId = file, cursor?: number) {
        cursor === undefined ? setLoading(true) : setLoadingMore(true);
        setError(null);
        try {
            const next = await adminListSystemLogEntries({
                file: fileId || undefined,
                level: level || undefined,
                module: module || undefined,
                q: q.trim() || undefined,
                cursor,
            });
            setPage(next);
            setEntries((prev) => (cursor === undefined ? next.entries : [...prev, ...next.entries]));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setLoading(false);
            setLoadingMore(false);
        }
    }

    useEffect(() => {
        void (async () => {
            const next = await loadCatalog();
            await load(next?.files[0]?.id ?? '');
        })();
        /* eslint-disable-next-line react-hooks/exhaustive-deps */
    }, []);

    function applyFilters(e?: React.FormEvent) {
        e?.preventDefault();
        setSelected(null);
        void load();
    }

    const counts = page?.counts ?? {};

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.syslog_title}</h1>
                    <p className="sub">{ar.syslog_subtitle}</p>
                </div>
                <button className="btn btn-ghost" type="button" onClick={() => applyFilters()} disabled={loading}>
                    {ar.syslog_refresh}
                </button>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {/* Summary — counts are for what this request read, not the whole
                file, and the label says so rather than implying a total. */}
            <section className="card" style={{ marginBottom: '1rem' }}>
                <div style={{ display: 'flex', gap: '1.5rem', flexWrap: 'wrap', alignItems: 'center' }}>
                    <div>
                        <div className="muted" style={{ fontSize: '12px' }}>{ar.syslog_file}</div>
                        <strong style={{ direction: 'ltr', display: 'inline-block' }}>{page?.file?.name ?? '—'}</strong>
                    </div>
                    <div>
                        <div className="muted" style={{ fontSize: '12px' }}>{ar.syslog_loaded}</div>
                        <strong>{counts.total ?? 0}</strong>
                    </div>
                    <div>
                        <div className="muted" style={{ fontSize: '12px' }}>{ar.syslog_errors}</div>
                        <strong style={{ color: 'var(--danger)' }}>{counts.ERROR ?? 0}</strong>
                    </div>
                    <div>
                        <div className="muted" style={{ fontSize: '12px' }}>{ar.syslog_warnings}</div>
                        <strong style={{ color: 'var(--warn)' }}>{counts.WARNING ?? 0}</strong>
                    </div>
                    {page && (
                        <div>
                            <div className="muted" style={{ fontSize: '12px' }}>{ar.syslog_scanned}</div>
                            <strong style={{ direction: 'ltr', display: 'inline-block' }}>{formatBytes(page.scanned_bytes)}</strong>
                        </div>
                    )}
                </div>
            </section>

            <section className="card" style={{ marginBottom: '1rem' }}>
                <form onSubmit={applyFilters}
                      style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                    <div className="field" style={{ flex: '1 1 200px', marginBottom: 0 }}>
                        <label htmlFor="syslog-file">{ar.syslog_file}</label>
                        <select id="syslog-file" value={file} onChange={(e) => setFile(e.target.value)}>
                            {(catalog?.files ?? []).map((f) => (
                                <option key={f.id} value={f.id}>
                                    {f.name} · {formatBytes(f.size)}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="field" style={{ flex: '0 1 140px', marginBottom: 0 }}>
                        <label htmlFor="syslog-level">{ar.syslog_level}</label>
                        <select id="syslog-level" value={level} onChange={(e) => setLevel(e.target.value)}>
                            <option value="">{ar.syslog_all}</option>
                            {(catalog?.levels ?? []).map((l) => <option key={l} value={l}>{l}</option>)}
                        </select>
                    </div>

                    <div className="field" style={{ flex: '0 1 180px', marginBottom: 0 }}>
                        <label htmlFor="syslog-module">{ar.syslog_module}</label>
                        <select id="syslog-module" value={module} onChange={(e) => setModule(e.target.value)}>
                            <option value="">{ar.syslog_all}</option>
                            {(catalog?.modules ?? []).map((m) => (
                                <option key={m} value={m}>{moduleLabel(m)}</option>
                            ))}
                        </select>
                    </div>

                    <div className="field" style={{ flex: '1 1 220px', marginBottom: 0 }}>
                        <label htmlFor="syslog-q">{ar.syslog_search}</label>
                        <input id="syslog-q" type="text" value={q} onChange={(e) => setQ(e.target.value)}
                               placeholder={ar.syslog_search_placeholder} />
                    </div>

                    <button className="btn" type="submit" disabled={loading}>{ar.syslog_apply}</button>
                </form>
            </section>

            <section className="card">
                {loading && <p className="muted">{ar.loading}</p>}

                {!loading && entries.length === 0 && (
                    <p className="muted">{ar.syslog_empty}</p>
                )}

                {!loading && entries.length > 0 && (
                    <div style={{ overflowX: 'auto' }}>
                        <table className="table">
                            <thead>
                                <tr>
                                    <th>{ar.syslog_time}</th>
                                    <th>{ar.syslog_level}</th>
                                    <th>{ar.syslog_module}</th>
                                    <th>{ar.syslog_event}</th>
                                    <th>{ar.syslog_summary}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {entries.map((entry, i) => (
                                    <tr key={`${entry.timestamp}-${i}`}
                                        onClick={() => { setSelected(entry); setShowTrace(false); }}
                                        style={{ cursor: 'pointer' }}>
                                        <td style={{ whiteSpace: 'nowrap', direction: 'ltr' }}>
                                            <code>{entry.timestamp}</code>
                                        </td>
                                        <td>
                                            <span className={LEVEL_CLASS[entry.level] ?? 'badge'}>{entry.level}</span>
                                        </td>
                                        <td>{moduleLabel(entry.module)}</td>
                                        <td style={{ direction: 'ltr' }}>
                                            <code>{entry.event ?? '—'}</code>
                                        </td>
                                        {/* One line. The full message, context and
                                            trace are in the detail panel. */}
                                        <td style={{
                                            maxWidth: '32rem',
                                            overflow: 'hidden',
                                            textOverflow: 'ellipsis',
                                            whiteSpace: 'nowrap',
                                            direction: 'ltr',
                                        }}>
                                            {entry.exception_class ? `${entry.exception_class}: ` : ''}
                                            {entry.message}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {!loading && page?.next_cursor != null && (
                    <div style={{ marginTop: '1rem', display: 'flex', gap: '.75rem', alignItems: 'center' }}>
                        <button className="btn btn-ghost" type="button" disabled={loadingMore}
                                onClick={() => void load(file, page.next_cursor ?? undefined)}>
                            {loadingMore ? ar.loading : ar.syslog_load_more}
                        </button>
                        <span className="muted" style={{ fontSize: '12px' }}>{ar.syslog_bounded_note}</span>
                    </div>
                )}
            </section>

            {selected && (
                <div className="card" style={{ marginTop: '1rem' }}>
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start' }}>
                        <h2 style={{ margin: 0 }}>{ar.syslog_details}</h2>
                        <button className="btn btn-sm btn-ghost" type="button" onClick={() => setSelected(null)}>
                            {ar.syslog_close}
                        </button>
                    </div>

                    <dl style={{ display: 'grid', gridTemplateColumns: 'auto 1fr', gap: '.4rem 1rem', marginTop: '1rem' }}>
                        <dt className="muted">{ar.syslog_time}</dt>
                        <dd style={{ direction: 'ltr' }}><code>{selected.timestamp}</code></dd>

                        <dt className="muted">{ar.syslog_channel}</dt>
                        <dd style={{ direction: 'ltr' }}><code>{selected.channel}.{selected.level}</code></dd>

                        <dt className="muted">{ar.syslog_module}</dt>
                        <dd>{moduleLabel(selected.module)}</dd>

                        {selected.event && (
                            <>
                                <dt className="muted">{ar.syslog_event}</dt>
                                <dd style={{ direction: 'ltr' }}><code>{selected.event}</code></dd>
                            </>
                        )}

                        {selected.exception_class && (
                            <>
                                <dt className="muted">{ar.syslog_exception}</dt>
                                <dd style={{ direction: 'ltr' }}><code>{selected.exception_class}</code></dd>
                            </>
                        )}
                    </dl>

                    <h3 style={{ fontSize: '14px', marginTop: '1rem' }}>{ar.syslog_message}</h3>
                    {/* React escapes this; log content is untrusted text and is
                        never rendered as markup. */}
                    <pre style={{ direction: 'ltr', whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}>
                        {selected.message}
                    </pre>

                    {selected.context && (
                        <>
                            <h3 style={{ fontSize: '14px', marginTop: '1rem' }}>{ar.syslog_context}</h3>
                            <pre style={{ direction: 'ltr', whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}>
                                {JSON.stringify(selected.context, null, 2)}
                            </pre>
                        </>
                    )}

                    {selected.stack_trace && (
                        <>
                            <h3 style={{ fontSize: '14px', marginTop: '1rem' }}>
                                {ar.syslog_stack_trace}{' '}
                                <button className="btn btn-sm btn-ghost" type="button"
                                        onClick={() => setShowTrace((v) => !v)}>
                                    {showTrace ? ar.syslog_hide : ar.syslog_show}
                                </button>
                            </h3>
                            {showTrace && (
                                <pre style={{
                                    direction: 'ltr',
                                    whiteSpace: 'pre-wrap',
                                    wordBreak: 'break-word',
                                    maxHeight: '24rem',
                                    overflowY: 'auto',
                                    fontSize: '12px',
                                }}>
                                    {selected.stack_trace}
                                </pre>
                            )}
                        </>
                    )}
                </div>
            )}
        </AppShell>
    );
}
