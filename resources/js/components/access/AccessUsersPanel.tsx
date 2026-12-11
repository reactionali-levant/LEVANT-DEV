import { useCallback, useEffect, useState } from 'react';
import { fetchUserAccess, setPermissionOverride } from '../../api/access';
import {
    assignableRoleOptions, extensionWiderThanScope, isException, overrideStatesFor,
    type AccessRole, type CatalogGroup, type OverrideState, type PermissionSource, type UserAccess,
} from '../../api/accessContract';
import { AdminUser, adminListUsers, adminUpdateUser } from '../../api/auth';
import { friendlyMessage } from '../../api/client';
import { ar } from '../../i18n/ar';
import { SearchField } from '../SearchField';
import { Select } from '../Select';
import { AccessScopePanel } from './AccessScopePanel';
import { AccessSummaryCard } from './AccessSummaryCard';

type Props = {
    catalog: CatalogGroup[];
    roles: AccessRole[];
    meId: number | undefined;
    initialUserId: number | null;
};

const SOURCE_LABELS: Record<PermissionSource, string> = {
    role: ar.acc_src_role,
    allowed: ar.acc_src_allowed,
    denied: ar.acc_src_denied,
    named_grant: ar.acc_src_named_grant,
    named_only: ar.acc_src_named_only,
    billing_restricted: ar.acc_src_billing_restricted,
    disabled: ar.acc_src_disabled,
    none: ar.acc_src_none,
    unknown: ar.acc_src_unknown,
};

function stateLabel(state: OverrideState, explicitOnly: boolean): string {
    if (explicitOnly) return state === 'allow' ? ar.acc_state_grant : ar.acc_state_revoke;
    return state === 'allow' ? ar.acc_state_allow : state === 'deny' ? ar.acc_state_deny : ar.acc_state_inherit;
}

/**
 * «المستخدمون» — one person's EFFECTIVE access, in one place.
 *
 * The summary comes first: role, exceptions, a dedicated Intake assignment,
 * and every channel with the accounts it reaches — the Extension on its own
 * line. Then every permission with its final answer and where it came from,
 * from the server's own decision; the controls beside it set this person's
 * exception (حسب الدور / سماح / منع), and «حسب الدور» removes it. Scope sits
 * under it, because what they may do and on which accounts are separate
 * questions with separate managers.
 */
export function AccessUsersPanel({ catalog, roles, meId, initialUserId }: Props) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<AdminUser[]>([]);
    const [userId, setUserId] = useState<number | null>(initialUserId);
    const [access, setAccess] = useState<UserAccess | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busyKey, setBusyKey] = useState<string | null>(null);
    const [exceptionsOnly, setExceptionsOnly] = useState(false);

    useEffect(() => {
        let alive = true;
        const timer = window.setTimeout(() => {
            adminListUsers(query, 1)
                .then((page) => { if (alive) setResults(page.items.slice(0, 12)); })
                .catch(() => { if (alive) setResults([]); });
        }, 250);
        return () => { alive = false; window.clearTimeout(timer); };
    }, [query]);

    const load = useCallback(async (id: number) => {
        setError(null);
        try {
            setAccess(await fetchUserAccess(id));
        } catch (err) {
            setAccess(null);
            setError(friendlyMessage(err, ar.acc_load_error));
        }
    }, []);

    useEffect(() => {
        if (userId !== null) void load(userId);
    }, [userId, load]);

    async function change(label: string, work: () => Promise<unknown>): Promise<void> {
        if (userId === null) return;
        setBusyKey(label);
        setError(null);
        try {
            await work();
        } catch (err) {
            setError(friendlyMessage(err, ar.acc_save_error));
        } finally {
            await load(userId);
            setBusyKey(null);
        }
    }

    const isSelf = access !== null && access.user.id === meId;
    const byKey = new Map((access?.permissions ?? []).map((p) => [p.key, p]));

    return (
        <div className="acc-users">
            <section className="card acc-user-picker">
                <SearchField value={query} onChange={setQuery} placeholder={ar.acc_user_search} />
                {results.length === 0 ? (
                    <p className="empty">{ar.acc_no_users}</p>
                ) : (
                    <ul className="acc-options">
                        {results.map((u) => (
                            <li key={u.id}>
                                <button type="button"
                                        className={`acc-option${u.id === userId ? ' acc-option--active' : ''}`}
                                        onClick={() => setUserId(u.id)}>
                                    <span>{u.name}</span>
                                    <span className="acc-grant__sub" dir="ltr">{u.email}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {error && <div className="alert alert-error">{error}</div>}
            {userId === null && <p className="empty">{ar.acc_pick_user}</p>}

            {access !== null && (
                <>
                    <section className="card">
                        <div className="acc-toolbar">
                            <h2>{access.user.name}</h2>
                            <code dir="ltr" className="acc-key">{access.user.email}</code>
                        </div>
                        {isSelf && <p className="hint">{ar.acc_self_note}</p>}
                        {access.user.is_disabled && <div className="alert alert-warn">{ar.acc_disabled_user_note}</div>}
                        <div className="acc-details">
                            <Select
                                label={ar.acc_user_role}
                                value={access.user.role}
                                disabled={!access.can_change_role || access.user.is_assignment_role || busyKey !== null}
                                options={assignableRoleOptions(roles, access.user.role)}
                                onChange={(next) => void change('role', () => adminUpdateUser(access.user.id, { role: next }))}
                            />
                            {!access.user.role_is_active && <span className="badge badge-warn">{ar.acc_role_inactive_badge}</span>}
                        </div>
                        {access.user.is_assignment_role && <p className="hint">{ar.acc_assignment_note}</p>}
                    </section>

                    <AccessSummaryCard access={access} />

                    <section className="card">
                        <div className="acc-toolbar">
                            <h2>{ar.acc_effective_title}</h2>
                            <label className="acc-filter">
                                <input type="checkbox" checked={exceptionsOnly}
                                       onChange={(event) => setExceptionsOnly(event.target.checked)} />
                                {ar.acc_exceptions_only}
                            </label>
                        </div>
                        <p className="hint">{ar.acc_effective_hint}</p>
                        <p className="hint">{ar.acc_effective_exceptions_hint}</p>
                        {exceptionsOnly && !(access.permissions.some(isException)) && (
                            <p className="empty">{ar.acc_no_exceptions}</p>
                        )}
                        {catalog.map((group) => {
                            const shown = group.permissions.filter((permission) => {
                                const effective = byKey.get(permission.key);
                                return effective !== undefined && (!exceptionsOnly || isException(effective));
                            });
                            if (shown.length === 0) return null;
                            return (
                            <fieldset key={group.key} className="acc-group">
                                <legend className="acc-group__title">{group.title}</legend>
                                <ul className="acc-perm-list">
                                    {shown.map((permission) => {
                                        const effective = byKey.get(permission.key);
                                        if (effective === undefined) return null;
                                        return (
                                            <li key={permission.key} className="acc-perm-row acc-perm-row--effective">
                                                <div className="acc-perm-row__main">
                                                    <div className="acc-perm-row__label">
                                                        {permission.label}
                                                        {permission.explicit_only && (
                                                            <span className="badge badge-warn acc-badge">{ar.acc_explicit_only}</span>
                                                        )}
                                                    </div>
                                                    <div className="acc-perm-row__meta">
                                                        <span className={`badge ${effective.allowed ? 'badge-ok' : 'badge-soft'}`}>
                                                            {effective.allowed ? ar.acc_allowed : ar.acc_not_allowed}
                                                        </span>
                                                        <span className="acc-perm-row__source">{SOURCE_LABELS[effective.source]}</span>
                                                    </div>
                                                </div>
                                                {access.can_manage_permissions && !access.user.is_disabled && (
                                                    <div className="chips acc-states" role="radiogroup" aria-label={permission.label}>
                                                        {overrideStatesFor(permission).map((state) => (
                                                            <button key={state} type="button" role="radio"
                                                                    aria-checked={effective.override === state}
                                                                    className={`chip${effective.override === state ? ' chip--active' : ''}`}
                                                                    disabled={busyKey !== null}
                                                                    onClick={() => void change(permission.key, () =>
                                                                        setPermissionOverride(access.user.id, permission.key, state))}>
                                                                {stateLabel(state, permission.explicit_only)}
                                                            </button>
                                                        ))}
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </fieldset>
                            );
                        })}
                    </section>

                    <AccessScopePanel
                        userId={access.user.id}
                        isSelf={isSelf}
                        role={access.user.role}
                        canView={access.summary?.can_view_scope ?? true}
                        managePath={access.summary?.dedicated_assignment?.manage_path ?? null}
                        extensionWider={access.summary !== null && extensionWiderThanScope(access.summary)}
                    />
                </>
            )}
        </div>
    );
}
