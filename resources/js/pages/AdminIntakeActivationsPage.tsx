import { FormEvent, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { adminGetActivationInventoryReadiness, adminListActivationOperations, ActivationOperationsPage } from '../api/intake';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { HierarchyTrail } from '../components/HierarchyTrail';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

export function AdminIntakeActivationsPage() {
    const [page, setPage] = useState<ActivationOperationsPage | null>(null);
    const [draft, setDraft] = useState({ search: '', status: '', delivery_status: '' });
    const [active, setActive] = useState<Record<string, string | number | undefined>>({ per_page: 25 });
    const [busy, setBusy] = useState(false);
    const [inventory, setInventory] = useState<{ buckets: Array<Record<string, string | number | null>>; anomalies: Record<string, number> } | null>(null);
    const [error, setError] = useState<string | null>(null);

    async function load(params = active) {
        setBusy(true); setError(null);
        try { setPage(await adminListActivationOperations(params)); }
        catch (err) { setError(friendlyMessage(err, ar.generic_error)); }
        finally { setBusy(false); }
    }
    useEffect(() => { void load({ per_page: 25 }); void adminGetActivationInventoryReadiness().then(setInventory).catch(() => undefined); }, []);

    function submit(e: FormEvent) {
        e.preventDefault();
        const next = { ...Object.fromEntries(Object.entries(draft).filter(([, value]) => value)), per_page: 25, page: 1 };
        setActive(next); void load(next);
    }

    return <AppShell>
        <div className="page-header"><div><h1>{ar.activation_ops_title}</h1><p className="sub">{ar.activation_ops_intro}</p></div></div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}
        {/* ARCH-05: the V2 inventory — ready, in flight, activated per bucket,
            and the anomaly counts. The card read V1 keys (`available`,
            `waiting_jobs`, `shortage`, `intake_party_id`) the API no longer
            sends: blank numbers, colliding keys, no anomalies shown. */}
        {inventory && <section className="card" style={{ marginBottom: '1rem' }}><h2>{ar.inventory_readiness}</h2><div className="metric-grid">{inventory.buckets.map((row) => <div className="metric-card" key={`${row.classification_id ?? 'none'}-${row.device_type}`}><div className="metric-label">{row.classification ?? ar.inventory_unclassified} · {row.device_type}</div><div className="metric-value">{row.ready ?? 0}</div><small>{ar.inventory_ready} · {ar.inventory_in_flight}: {row.in_flight ?? 0} · {ar.inventory_activated}: {row.activated ?? 0}</small></div>)}</div>
            {Object.entries(inventory.anomalies).filter(([, count]) => count > 0).length > 0 && <ul className="sub">{Object.entries(inventory.anomalies).filter(([, count]) => count > 0).map(([anomaly, count]) => <li key={anomaly}>{(ar as unknown as Record<string, string>)[`inventory_anomaly_${anomaly}`] ?? ar.inventory_anomaly_other}: {count}</li>)}</ul>}
        </section>}
        <section className="card" style={{ marginBottom: '1rem' }}>
            <form onSubmit={submit} style={{ display: 'flex', gap: '.65rem', flexWrap: 'wrap', alignItems: 'end' }}>
                <div className="field" style={{ flex: '2 1 260px', marginBottom: 0 }}><label>{ar.search}</label><input value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} /></div>
                <div className="field" style={{ flex: '1 1 190px', marginBottom: 0 }}><label>{ar.activation_job_status}</label><Select
            value={draft.status}
            placeholder={ar.all}
            options={['waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed', 'activated', 'failed', 'cancelled']}
            onChange={(next) => setDraft({ ...draft, status: next })}
        /></div>
                <div className="field" style={{ flex: '1 1 190px', marginBottom: 0 }}><label>{ar.activation_delivery_status}</label><Select
            value={draft.delivery_status}
            placeholder={ar.all}
            options={['pending', 'sending', 'sent', 'failed', 'uncertain']}
            onChange={(next) => setDraft({ ...draft, delivery_status: next })}
        /></div>
                <button className="btn btn-sm" disabled={busy}>{ar.apply}</button>
            </form>
        </section>
        {!page && !error && <p className="empty">{ar.loading}</p>}
        {page && page.items.length === 0 && <p className="empty">{ar.analytics_no_data}</p>}
        {page && page.items.length > 0 && <div className="admin-table-wrap admin-table-wrap--scroll"><table className="admin-table"><thead><tr>
            <th>{ar.intake_col_reference}</th><th>{ar.intake_ops_party}</th><th>{ar.hierarchy_trail}</th><th>{ar.activation_account}</th><th>{ar.activation_job_status}</th><th>{ar.activation_delivery}</th><th>{ar.activation_billing_delivery}</th><th></th>
        </tr></thead><tbody>{page.items.map((row) => <tr key={row.id}>
            <td><code>{row.reference ?? '—'}</code></td><td>{row.classification}</td><td><HierarchyTrail hierarchy={row.hierarchy} compact /></td><td>{row.account_number ?? '—'}</td><td><span className="badge badge-soft">{row.status}</span></td><td>{row.activation_delivery_status ?? '—'}</td><td>{row.billing_delivery_status ?? '—'}</td><td><Link className="link-btn" to={`/admin/intake/activations/${row.id}`}>{ar.details}</Link></td>
        </tr>)}</tbody></table></div>}
        {page && page.meta.last_page > 1 && <div className="pagination"><button className="link-btn" disabled={page.meta.page <= 1 || busy} onClick={() => void load({ ...active, page: page.meta.page - 1 })}>{ar.previous}</button><span>{page.meta.page} / {page.meta.last_page}</span><button className="link-btn" disabled={page.meta.page >= page.meta.last_page || busy} onClick={() => void load({ ...active, page: page.meta.page + 1 })}>{ar.next}</button></div>}
    </AppShell>;
}
