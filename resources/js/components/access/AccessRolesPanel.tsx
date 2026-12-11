import { useEffect, useMemo, useState } from 'react';
import { createRole, deleteRole, syncRolePermissions, updateRole } from '../../api/access';
import { canTickInRole, togglePermission, type AccessRole, type CatalogGroup } from '../../api/accessContract';
import { friendlyMessage } from '../../api/client';
import { ar } from '../../i18n/ar';
import { Select } from '../Select';

type Props = {
    catalog: CatalogGroup[];
    roles: AccessRole[];
    canManage: boolean;
    onChanged: () => Promise<void>;
};

type Details = { name: string; description: string; scope: 'all' | 'restricted' };

const EMPTY_NEW = { key: '', name: '', description: '', scope: 'restricted' as 'all' | 'restricted' };

/**
 * «الأدوار» — the list, a new-role form, and one role's editor.
 *
 * The permission editor submits the WHOLE set with the version it was read at,
 * so two administrators cannot silently overwrite each other; a conflict
 * reloads the roles and says why. «فردي فقط» permissions are shown, and shown
 * disabled: hiding them would leave an administrator wondering where export or
 * recovery went, and ticking them would be refused anyway.
 */
export function AccessRolesPanel({ catalog, roles, canManage, onChanged }: Props) {
    const [selectedKey, setSelectedKey] = useState<string | null>(null);
    const [draft, setDraft] = useState<string[]>([]);
    const [details, setDetails] = useState<Details>({ name: '', description: '', scope: 'restricted' });
    const [creating, setCreating] = useState(false);
    const [newRole, setNewRole] = useState(EMPTY_NEW);
    const [busy, setBusy] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const selected = useMemo(() => roles.find((role) => role.key === selectedKey) ?? null, [roles, selectedKey]);

    useEffect(() => {
        if (selected === null) return;
        setDraft([...selected.permissions].sort());
        setDetails({ name: selected.name, description: selected.description ?? '', scope: selected.account_scope_default });
    }, [selected]);

    const dirty = selected !== null && draft.join('|') !== [...selected.permissions].sort().join('|');
    const detailsDirty = selected !== null && (
        details.name !== selected.name
        || details.description !== (selected.description ?? '')
        || details.scope !== selected.account_scope_default
    );

    async function run(label: string, work: () => Promise<void>): Promise<void> {
        setBusy(label);
        setError(null);
        setNotice(null);
        try {
            await work();
            setNotice(ar.acc_saved);
        } catch (err) {
            setError(friendlyMessage(err, ar.acc_save_error));
            await onChanged();
        } finally {
            setBusy(null);
        }
    }

    const scopeOptions = [
        { value: 'all', label: ar.acc_scope_all },
        { value: 'restricted', label: ar.acc_scope_restricted },
    ];

    return (
        <div className="acc-roles">
            {error && <div className="alert alert-error">{error}</div>}
            {notice && <div className="alert alert-success">{notice}</div>}

            <section className="card">
                <div className="acc-toolbar">
                    <h2>{ar.acc_tab_roles}</h2>
                    {canManage && (
                        <button type="button" className="btn btn-sm" onClick={() => setCreating((v) => !v)}>
                            {ar.acc_new_role}
                        </button>
                    )}
                </div>
                <p className="hint">{ar.acc_roles_defaults_hint}</p>

                {creating && canManage && (
                    <form
                        className="acc-new-role"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void run('create', async () => {
                                const role = await createRole({
                                    key: newRole.key.trim(),
                                    name: newRole.name.trim(),
                                    description: newRole.description.trim() || null,
                                    account_scope_default: newRole.scope,
                                });
                                setCreating(false);
                                setNewRole(EMPTY_NEW);
                                await onChanged();
                                setSelectedKey(role.key);
                            });
                        }}
                    >
                        <div className="field">
                            <label htmlFor="acc-new-key">{ar.acc_role_key}</label>
                            <input id="acc-new-key" dir="ltr" value={newRole.key} maxLength={32} required
                                   onChange={(e) => setNewRole({ ...newRole, key: e.target.value.toLowerCase() })} />
                            <div className="hint">{ar.acc_role_key_hint}</div>
                        </div>
                        <div className="field">
                            <label htmlFor="acc-new-name">{ar.acc_role_name}</label>
                            <input id="acc-new-name" value={newRole.name} maxLength={120} required
                                   onChange={(e) => setNewRole({ ...newRole, name: e.target.value })} />
                        </div>
                        <div className="field">
                            <label htmlFor="acc-new-desc">{ar.acc_role_description}</label>
                            <input id="acc-new-desc" value={newRole.description} maxLength={500}
                                   onChange={(e) => setNewRole({ ...newRole, description: e.target.value })} />
                        </div>
                        <Select label={ar.acc_role_scope_default} value={newRole.scope} options={scopeOptions}
                                onChange={(next) => setNewRole({ ...newRole, scope: next as 'all' | 'restricted' })} />
                        <div className="page-actions">
                            <button type="submit" className="btn btn-sm" disabled={busy === 'create'}>{ar.acc_create}</button>
                        </div>
                    </form>
                )}

                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.acc_col_role}</th>
                                <th>{ar.acc_col_type}</th>
                                <th>{ar.acc_col_status}</th>
                                <th>{ar.acc_col_users}</th>
                                <th>{ar.acc_col_permissions}</th>
                                <th>{ar.acc_col_scope}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {roles.map((role) => (
                                <tr key={role.key}
                                    className={`acc-role-row${role.key === selectedKey ? ' acc-role-row--active' : ''}`}
                                    onClick={() => setSelectedKey(role.key)}>
                                    <td>
                                        <button type="button" className="link-btn">{role.name}</button>
                                    </td>
                                    <td>
                                        <span className={`badge ${role.is_system ? 'badge-soft' : 'badge-ok'}`}>
                                            {role.is_system ? ar.acc_role_system : ar.acc_role_custom}
                                        </span>
                                    </td>
                                    <td>{role.is_active ? ar.acc_role_active : ar.acc_role_inactive}</td>
                                    <td>{ar.acc_users_count(role.active_users_count)}</td>
                                    <td>{ar.acc_permissions_count(role.permissions_count)}</td>
                                    <td>{role.account_scope_default === 'all' ? ar.acc_scope_all : ar.acc_scope_restricted}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {selected === null ? (
                <p className="empty">{ar.acc_pick_role}</p>
            ) : (
                <section className="card acc-editor">
                    <div className="acc-toolbar">
                        <h2>{selected.name}</h2>
                        <code dir="ltr" className="acc-key">{selected.key}</code>
                    </div>
                    <p className="hint">
                        {selected.is_system ? ar.acc_system_note : ar.acc_deactivate_note}
                    </p>
                    {selected.is_assignment_role && <div className="alert alert-warn">{ar.acc_assignment_note}</div>}
                    {selected.key === 'billing' && <div className="alert alert-warn">{ar.acc_billing_note}</div>}

                    <div className="acc-details">
                        <div className="field">
                            <label htmlFor="acc-name">{ar.acc_role_name}</label>
                            <input id="acc-name" value={details.name} maxLength={120} disabled={!canManage}
                                   onChange={(e) => setDetails({ ...details, name: e.target.value })} />
                        </div>
                        <div className="field">
                            <label htmlFor="acc-desc">{ar.acc_role_description}</label>
                            <input id="acc-desc" value={details.description} maxLength={500} disabled={!canManage}
                                   onChange={(e) => setDetails({ ...details, description: e.target.value })} />
                        </div>
                        <Select label={ar.acc_role_scope_default} value={details.scope} options={scopeOptions}
                                disabled={!canManage || selected.is_assignment_role}
                                onChange={(next) => setDetails({ ...details, scope: next as 'all' | 'restricted' })} />
                    </div>

                    {canManage && (
                        <div className="page-actions acc-actions">
                            <button type="button" className="btn btn-sm" disabled={!detailsDirty || busy !== null}
                                    onClick={() => void run('details', async () => {
                                        await updateRole(selected.key, {
                                            version: selected.version,
                                            name: details.name,
                                            description: details.description.trim() || null,
                                            ...(selected.is_assignment_role ? {} : { account_scope_default: details.scope }),
                                        });
                                        await onChanged();
                                    })}>
                                {ar.acc_save_details}
                            </button>
                            {!selected.is_system && (
                                <button type="button" className="btn btn-sm btn-secondary" disabled={busy !== null}
                                        onClick={() => void run('active', async () => {
                                            await updateRole(selected.key, { version: selected.version, is_active: !selected.is_active });
                                            await onChanged();
                                        })}>
                                    {selected.is_active ? ar.acc_deactivate : ar.acc_activate}
                                </button>
                            )}
                            {!selected.is_system && (
                                <button type="button" className="btn btn-sm btn-danger-outline"
                                        disabled={busy !== null || selected.users_count > 0 || selected.pending_invites_count > 0}
                                        onClick={() => {
                                            if (!window.confirm(ar.acc_confirm_delete_role(selected.name))) return;
                                            void run('delete', async () => {
                                                await deleteRole(selected.key, selected.version);
                                                setSelectedKey(null);
                                                await onChanged();
                                            });
                                        }}>
                                    {ar.acc_delete_role}
                                </button>
                            )}
                        </div>
                    )}
                    {!selected.is_system && (selected.users_count > 0 || selected.pending_invites_count > 0) && (
                        <p className="hint">{ar.acc_in_use_note(selected.users_count, selected.pending_invites_count)}</p>
                    )}

                    {catalog.map((group) => (
                        <fieldset key={group.key} className="acc-group">
                            <legend className="acc-group__title">{group.title}</legend>
                            <ul className="acc-perm-list">
                                {group.permissions.map((permission) => {
                                    const tickable = canTickInRole(permission, selected.key);
                                    const checked = tickable && draft.includes(permission.key);
                                    return (
                                        <li key={permission.key} className={`acc-perm-row${tickable ? '' : ' acc-perm-row--locked'}`}>
                                            <label className="acc-check">
                                                <input type="checkbox" checked={checked}
                                                       disabled={!canManage || !tickable}
                                                       onChange={() => setDraft(togglePermission(draft, permission.key))} />
                                                <span className="acc-perm-row__main">
                                                    <span className="acc-perm-row__label">
                                                        {permission.label}
                                                        {permission.explicit_only && (
                                                            <span className="badge badge-warn acc-badge" title={ar.acc_explicit_only_hint}>
                                                                {ar.acc_explicit_only}
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span className="acc-perm-row__desc">{permission.description}</span>
                                                </span>
                                            </label>
                                        </li>
                                    );
                                })}
                            </ul>
                        </fieldset>
                    ))}

                    {canManage && (
                        <div className="page-actions acc-sticky-actions">
                            {dirty && <span className="badge badge-warn">{ar.acc_unsaved}</span>}
                            <button type="button" className="btn btn-sm" disabled={!dirty || busy !== null}
                                    onClick={() => void run('permissions', async () => {
                                        await syncRolePermissions(selected.key, selected.version, draft);
                                        await onChanged();
                                    })}>
                                {ar.acc_save_permissions}
                            </button>
                        </div>
                    )}
                </section>
            )}
        </div>
    );
}
