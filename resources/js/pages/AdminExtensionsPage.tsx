import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    AdminExtension, AdminExtensionInput,
    adminCreateExtension, adminDeleteExtension, adminListExtensions, adminUpdateExtension,
    AdminPlatformHelpLink, PlatformHelpLinkInput,
    adminCreatePlatformHelpLink, adminDeletePlatformHelpLink,
    adminListPlatformHelpLinks, adminUpdatePlatformHelpLink,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const empty: AdminExtensionInput = {
    key: '',
    name: '',
    description: '',
    status: 'active',
    install_instructions: '',
    help_links: [],
    pairing_url: '',
    tokens_url: '',
    download_path: '',
    sort_order: 0,
};

const statusLabel: Record<string, string> = {
    active:     ar.admin_ext_status_active,
    coming_soon: ar.admin_ext_status_coming,
    disabled:   ar.admin_ext_status_disabled,
};

export function AdminExtensionsPage() {
    const navigate = useNavigate();

    const [rows, setRows] = useState<AdminExtension[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [editing, setEditing] = useState<AdminExtension | null>(null);
    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState<AdminExtensionInput>(empty);
    const [busy, setBusy] = useState(false);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

    async function load() {
        try {
            const r = await adminListExtensions();
            setRows(r.extensions);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
            setRows([]);
        }
    }
    useEffect(() => { void load(); }, []);

    function startCreate() {
        setEditing(null);
        setCreating(true);
        setForm(empty);
        setError(null);
        setFieldErrors({});
    }

    function startEdit(row: AdminExtension) {
        setEditing(row);
        setCreating(false);
        setForm({
            key: row.key,
            name: row.name,
            description: row.description ?? '',
            status: row.status,
            install_instructions: row.install_instructions ?? '',
            help_links: row.help_links ?? [],
            pairing_url: row.pairing_url ?? '',
            tokens_url: row.tokens_url ?? '',
            download_path: row.download_path ?? '',
            sort_order: row.sort_order ?? 0,
        });
        setError(null);
        setFieldErrors({});
    }

    function cancel() {
        setEditing(null);
        setCreating(false);
        setError(null);
        setFieldErrors({});
    }

    async function onSave(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setFieldErrors({});
        setBusy(true);

        const payload: AdminExtensionInput = {
            ...form,
            description: form.description?.trim() || null,
            install_instructions: form.install_instructions?.trim() || null,
            pairing_url: form.pairing_url?.trim() || null,
            tokens_url:  form.tokens_url?.trim() || null,
            download_path: form.download_path?.trim() || null,
            sort_order: Number(form.sort_order ?? 0),
        };

        try {
            if (editing) await adminUpdateExtension(editing.id, payload);
            else         await adminCreateExtension(payload);
            cancel();
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string; errors?: Record<string, string[]>; message?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            const errors = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors;

            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/extensions' } } });
                return;
            }
            if (errors) {
                const flat: Record<string, string> = {};
                for (const [k, msgs] of Object.entries(errors)) flat[k] = msgs[0];
                setFieldErrors(flat);
                setError(null);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setBusy(false);
        }
    }

    async function onDelete(row: AdminExtension) {
        if (!window.confirm(ar.admin_ext_confirm_delete)) return;
        try {
            await adminDeleteExtension(row.id);
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/extensions' } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.admin_ext_title}</h1>
                    <p className="sub">{ar.hub_intro}</p>
                </div>
                {!editing && !creating && (
                    <div className="page-actions">
                        <button type="button" className="btn btn-sm" onClick={startCreate}>
                            {ar.admin_ext_new}
                        </button>
                    </div>
                )}
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {(creating || editing) && (
                <form className="card" style={{ marginBottom: '1.25rem' }} onSubmit={onSave} noValidate>
                    <div style={{ display: 'grid', gap: '.75rem', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))' }}>
                        <Field label={ar.admin_ext_field_name} error={fieldErrors.name}>
                            <input type="text" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={120} />
                        </Field>
                        <Field label={ar.admin_ext_field_key} error={fieldErrors.key}>
                            <input type="text" value={form.key} onChange={(e) => setForm({ ...form, key: e.target.value.toLowerCase() })} required maxLength={64} />
                        </Field>
                        <Field label={ar.admin_ext_field_status} error={fieldErrors.status}>
                            <Select
                                value={form.status}
                                options={[
                                    { value: 'active', label: ar.admin_ext_status_active },
                                    { value: 'coming_soon', label: ar.admin_ext_status_coming },
                                    { value: 'disabled', label: ar.admin_ext_status_disabled },
                                ]}
                                onChange={(next) => setForm({ ...form, status: next as AdminExtensionInput['status'] })}
                            />
                        </Field>
                        <Field label={ar.admin_ext_field_sort} error={fieldErrors.sort_order}>
                            <input type="number" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: Number(e.target.value) })} />
                        </Field>
                        <Field label={ar.admin_ext_field_pairing} error={fieldErrors.pairing_url}>
                            <input type="text" value={form.pairing_url ?? ''} onChange={(e) => setForm({ ...form, pairing_url: e.target.value })} placeholder="/pair" />
                        </Field>
                        <Field label={ar.admin_ext_field_tokens} error={fieldErrors.tokens_url}>
                            <input type="text" value={form.tokens_url ?? ''} onChange={(e) => setForm({ ...form, tokens_url: e.target.value })} placeholder="/tokens" />
                        </Field>
                        <Field label={ar.admin_ext_field_download} error={fieldErrors.download_path}>
                            <input type="text" value={form.download_path ?? ''} onChange={(e) => setForm({ ...form, download_path: e.target.value })} placeholder="extensions/foo.zip" />
                        </Field>
                    </div>
                    <Field label={ar.admin_ext_field_description} error={fieldErrors.description}>
                        <textarea value={form.description ?? ''} onChange={(e) => setForm({ ...form, description: e.target.value })} rows={2} maxLength={2000} />
                    </Field>
                    <Field label={ar.admin_ext_field_install} error={fieldErrors.install_instructions}>
                        <textarea value={form.install_instructions ?? ''} onChange={(e) => setForm({ ...form, install_instructions: e.target.value })} rows={6} maxLength={5000} />
                    </Field>

                    <div className="page-actions" style={{ marginTop: '1rem' }}>
                        <button type="submit" className="btn btn-sm" disabled={busy}>
                            {busy ? ar.admin_ext_saving : ar.admin_ext_save}
                        </button>
                        <button type="button" className="btn btn-sm btn-secondary" onClick={cancel}>
                            {ar.admin_ext_cancel}
                        </button>
                    </div>
                </form>
            )}

            {!editing && !creating && <PlatformHelpLinksAdminSection navigate={navigate} setError={setError} />}

            {rows === null && <p className="empty">{ar.loading}</p>}
            {rows && rows.length === 0 && <p className="empty">{ar.admin_ext_no_rows}</p>}

            {rows && rows.length > 0 && (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.admin_ext_field_name}</th>
                                <th>{ar.admin_ext_field_key}</th>
                                <th>{ar.admin_ext_field_status}</th>
                                <th>{ar.admin_ext_field_download}</th>
                                <th>{ar.admin_user_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id}>
                                    <td>{row.name}</td>
                                    <td><code>{row.key}</code></td>
                                    <td>
                                        {row.status === 'active'      && <span className="badge badge-ok">{statusLabel[row.status]}</span>}
                                        {row.status === 'coming_soon' && <span className="badge badge-warn">{statusLabel[row.status]}</span>}
                                        {row.status === 'disabled'    && <span className="badge badge-error">{statusLabel[row.status]}</span>}
                                    </td>
                                    <td>
                                        {row.download_path
                                            ? (row.has_download
                                                ? <span className="badge badge-ok">{ar.admin_ext_zip_present}</span>
                                                : <span className="badge badge-warn">{ar.admin_ext_zip_missing}</span>)
                                            : '—'}
                                    </td>
                                    <td>
                                        <button type="button" className="link-btn" onClick={() => startEdit(row)}>{ar.admin_ext_edit}</button>
                                        <button type="button" className="link-btn" onClick={() => onDelete(row)} style={{ color: 'var(--danger)' }}>{ar.admin_ext_delete}</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppShell>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: React.ReactNode }) {
    return (
        <div className="field">
            <label>{label}</label>
            {children}
            {error && <div className="err" style={{ color: 'var(--danger)', fontSize: '.85rem', marginTop: '.25rem' }}>{error}</div>}
        </div>
    );
}

/**
 * Page-level help links section — admin-only management of the URLs
 * surfaced at the top of /extensions. Mounted inside the admin
 * extensions page so admins manage everything from one place.
 */
function PlatformHelpLinksAdminSection({
    navigate, setError,
}: {
    navigate: ReturnType<typeof useNavigate>;
    setError: (msg: string | null) => void;
}) {
    const [links, setLinks] = useState<AdminPlatformHelpLink[] | null>(null);
    const [adding, setAdding] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [form, setForm] = useState<PlatformHelpLinkInput>({ title: '', url: '', sort_order: 0 });
    const [busy, setBusy] = useState(false);
    const [localError, setLocalError] = useState<string | null>(null);

    async function load() {
        try {
            setLinks(await adminListPlatformHelpLinks());
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
            setLinks([]);
        }
    }
    useEffect(() => { void load(); }, []);

    function startAdd() {
        setEditingId(null);
        setAdding(true);
        setForm({ title: '', url: '', sort_order: (links?.length ?? 0) * 10 });
        setLocalError(null);
    }

    function startEdit(link: AdminPlatformHelpLink) {
        setEditingId(link.id);
        setAdding(false);
        setForm({ title: link.title, url: link.url, sort_order: link.sort_order });
        setLocalError(null);
    }

    function cancel() {
        setAdding(false);
        setEditingId(null);
        setLocalError(null);
    }

    async function onSave(e: FormEvent) {
        e.preventDefault();
        setLocalError(null);
        setBusy(true);
        const payload: PlatformHelpLinkInput = {
            title: form.title.trim(),
            url:   form.url.trim(),
            sort_order: Number(form.sort_order ?? 0),
        };
        try {
            if (editingId !== null) await adminUpdatePlatformHelpLink(editingId, payload);
            else                    await adminCreatePlatformHelpLink(payload);
            cancel();
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/extensions' } } });
                return;
            }
            setLocalError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    async function onDelete(link: AdminPlatformHelpLink) {
        if (!window.confirm(ar.admin_help_links_confirm_delete)) return;
        try {
            await adminDeletePlatformHelpLink(link.id);
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/extensions' } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        }
    }

    return (
        <section className="card admin-help-links" style={{ marginBottom: '1.25rem' }}>
            <div className="page-header" style={{ alignItems: 'baseline' }}>
                <div>
                    <h2 style={{ margin: 0 }}>{ar.admin_help_links_title}</h2>
                    <p className="sub" style={{ marginTop: '.25rem' }}>{ar.admin_help_links_subtitle}</p>
                </div>
                {!adding && editingId === null && (
                    <div className="page-actions">
                        <button type="button" className="btn btn-sm" onClick={startAdd}>
                            {ar.admin_help_links_add}
                        </button>
                    </div>
                )}
            </div>

            {localError && <div className="alert alert-error" style={{ marginBlock: '.75rem' }}>{localError}</div>}

            {(adding || editingId !== null) && (
                <form onSubmit={onSave} noValidate style={{ marginBlockStart: '.75rem' }}>
                    <div style={{ display: 'grid', gap: '.75rem', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))' }}>
                        <Field label={ar.admin_help_links_field_title}>
                            <input type="text" required maxLength={120}
                                   value={form.title}
                                   onChange={(e) => setForm({ ...form, title: e.target.value })}
                                   placeholder={ar.admin_help_links_field_title_ph} />
                        </Field>
                        <Field label={ar.admin_help_links_field_url}>
                            <input type="url" required maxLength={2048}
                                   value={form.url}
                                   onChange={(e) => setForm({ ...form, url: e.target.value })}
                                   placeholder="https://youtu.be/…" />
                        </Field>
                        <Field label={ar.admin_help_links_field_sort}>
                            <input type="number" min={0} max={9999}
                                   value={form.sort_order ?? 0}
                                   onChange={(e) => setForm({ ...form, sort_order: Number(e.target.value) })} />
                        </Field>
                    </div>
                    <div className="page-actions" style={{ marginTop: '.75rem' }}>
                        <button type="submit" className="btn btn-sm" disabled={busy}>
                            {busy ? ar.admin_ext_saving : ar.admin_ext_save}
                        </button>
                        <button type="button" className="btn btn-sm btn-secondary" onClick={cancel}>
                            {ar.admin_ext_cancel}
                        </button>
                    </div>
                </form>
            )}

            {links === null && <p className="empty" style={{ marginBlockStart: '.75rem' }}>{ar.loading}</p>}
            {links && links.length === 0 && !adding && editingId === null && (
                <p className="empty" style={{ marginBlockStart: '.75rem' }}>{ar.admin_help_links_empty}</p>
            )}

            {links && links.length > 0 && (
                <div className="admin-table-wrap" style={{ marginBlockStart: '.75rem' }}>
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.admin_help_links_field_title}</th>
                                <th>{ar.admin_help_links_field_url}</th>
                                <th>{ar.admin_help_links_field_sort}</th>
                                <th>{ar.admin_user_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {links.map((link) => (
                                <tr key={link.id}>
                                    <td>{link.title}</td>
                                    <td>
                                        <a href={link.url} target="_blank" rel="noopener noreferrer"
                                           style={{ wordBreak: 'break-all' }}>{link.url}</a>
                                    </td>
                                    <td>{link.sort_order}</td>
                                    <td>
                                        <button type="button" className="link-btn" onClick={() => startEdit(link)}>{ar.admin_ext_edit}</button>
                                        <button type="button" className="link-btn" onClick={() => onDelete(link)} style={{ color: 'var(--danger)' }}>{ar.admin_ext_delete}</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
