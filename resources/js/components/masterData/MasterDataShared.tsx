import { FormEvent, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    assignUserToRecord,
    isDisplayablePublicCode,
    listAssignableUsers,
    revokeUserFromRecord,
    type AssignableUser,
    type AssignedUser,
    type AssignedUsers,
    type MasterDataLevel,
    type MasterDataRecord,
} from '../../api/masterData';
import { friendlyMessage } from '../../api/client';
import { Select } from '../Select';
import { ar } from '../../i18n/ar';

/** Route prefix for each level's pages. */
export const LEVEL_PATH: Record<MasterDataLevel, string> = {
    classifications: '/admin/intake/classifications',
    entities: '/admin/intake/entities',
    'distribution-places': '/admin/intake/distribution-places',
};

export function levelLabel(level: MasterDataLevel): string {
    if (level === 'classifications') return ar.md_classifications;
    if (level === 'entities') return ar.md_entities;
    return ar.md_places;
}

/**
 * A Distribution Place's public code, presented for reading and copying.
 *
 * Three deliberate properties.
 *
 * It is not a control. There is no edit affordance anywhere in this component,
 * because the code is stable for the life of the place: renaming it, moving it,
 * deactivating and reactivating it all leave the code exactly as issued. The
 * only thing offered is copying.
 *
 * It renders left to right inside a right-to-left page. `accounts-mono` sets
 * `direction: ltr` with `unicode-bidi: isolate`, so `7KM4QX` reads in the order
 * it was issued even when the text around it runs the other way — the same
 * treatment serials and account numbers already get.
 *
 * A code that is missing or malformed shows a pending note, not an empty cell
 * and not the malformed value. Old rows legitimately have no code until the
 * backfill runs, and telling the operator that is more useful than a dash.
 */
export function PublicCodeCell({ code, pending }: { code: string | null | undefined; pending?: string }) {
    if (!isDisplayablePublicCode(code)) {
        return <span className="muted">{pending ?? ar.md_public_code_pending}</span>;
    }

    return (
        <button
            type="button"
            className="accounts-copy"
            title={ar.md_public_code_copy}
            onClick={() => { void navigator.clipboard?.writeText(code); }}
        >
            <bdi className="accounts-mono">{code}</bdi>
        </button>
    );
}

export function ActiveBadge({ isActive }: { isActive: boolean }) {
    return (
        <span className={isActive ? 'badge badge-ok' : 'badge badge-warn'}>
            {isActive ? ar.md_active : ar.md_inactive}
        </span>
    );
}

/**
 * Ancestor trail. A Place may serve many Entities, so its trail deliberately
 * stops at the shared Classification instead of presenting its legacy origin
 * Entity as the one parent.
 */
export function HierarchyBreadcrumb({ record, level }: { record: MasterDataRecord; level: MasterDataLevel }) {
    const crumbs: Array<{ label: string; to?: string }> = [];

    if (level !== 'distribution-places' && record.classification_id && record.classification_name) {
        crumbs.push({ label: record.classification_name, to: `${LEVEL_PATH.classifications}/${record.classification_id}` });
    }
    crumbs.push({ label: record.name });

    return (
        <nav className="md-breadcrumb" aria-label={ar.md_breadcrumb}>
            {crumbs.map((crumb, index) => (
                <span key={`${crumb.label}-${index}`}>
                    {index > 0 && <span className="md-breadcrumb__sep" aria-hidden="true">←</span>}
                    {crumb.to ? <Link to={crumb.to}>{crumb.label}</Link> : <strong>{crumb.label}</strong>}
                </span>
            ))}
        </nav>
    );
}

export function CountCard({ label, value }: { label: string; value: number }) {
    return (
        <div className="md-count-card">
            <span className="md-count-card__label">{label}</span>
            <span className="md-count-card__value">{value.toLocaleString('ar')}</span>
        </div>
    );
}

/**
 * Loading placeholder for a detail page.
 *
 * Blocks in the shape of the real page — header, counts, two cards — so the
 * layout does not jump when the data lands. No animation beyond the shared
 * `is-skeleton` shimmer the design system already uses.
 */
export function MasterDataDetailSkeleton() {
    return (
        <div role="status" aria-busy="true" aria-live="polite">
            <span className="sr-only">{ar.md_loading_record}</span>
            <div className="page-header">
                <div>
                    <div className="skel md-skel__line md-skel__line--sm" />
                    <div className="skel md-skel__line md-skel__line--lg" />
                </div>
            </div>
            <div className="gold-rule" />
            <section className="card">
                <div className="md-counts">
                    {[0, 1, 2, 3].map((key) => (
                        <div key={key} className="skel md-skel__card" />
                    ))}
                </div>
            </section>
            <section className="card">
                <div className="skel md-skel__line md-skel__line--md" />
                <div className="skel md-skel__block" />
            </section>
        </div>
    );
}

type StateProps = {
    title: string;
    description?: string;
    /** Rendered as the primary action; omitted when there is nothing to retry. */
    onRetry?: () => void;
    /** Always offered, so a dead end still has a way out. */
    backTo: string;
};

/**
 * One card for every terminal page state: failed to load, forbidden, not found.
 *
 * The message is always one of ours. Backend exception text never reaches it —
 * the caller maps a status or an error code to a string from the catalogue.
 */
export function MasterDataPageState({ title, description, onRetry, backTo }: StateProps) {
    return (
        <section className="card accounts-state" role="alert">
            <h2>{title}</h2>
            {description !== undefined && <p className="desc">{description}</p>}
            <div className="md-intake-actions">
                {onRetry !== undefined && (
                    <button type="button" className="btn btn-sm" onClick={onRetry}>{ar.md_retry}</button>
                )}
                <Link className="btn btn-sm btn-secondary" to={backTo}>{ar.md_back_to_list}</Link>
            </div>
        </section>
    );
}

export type MasterDataFormValues = {
    name: string;
    short_name: string | null;
    code: string | null;
    telegram_show_entity_names?: boolean;
    new_activation_book_number_enabled?: boolean;
};

type FormProps = {
    title: string;
    initial?: {
        name: string;
        short_name: string | null;
        code: string | null;
        telegram_show_entity_names?: boolean;
        new_activation_book_number_enabled?: boolean;
    };
    /** Rendered above the name field — the parent pickers, when creating. */
    parentFields?: React.ReactNode;
    /**
     * Offer the Telegram naming toggle. Classifications only: it is the only
     * level that owns the setting, and a checkbox on the others would be a
     * control that silently does nothing.
     */
    withTelegramEntityNames?: boolean;
    /**
     * Offer «طلب رقم الكتاب في التفعيل الجديد». An existing Classification's
     * edit only: a new one starts with it off, and the create route does not
     * take it, so a checkbox there would be a control that does nothing.
     */
    withBookNumberSetting?: boolean;
    busy: boolean;
    error: string | null;
    onSubmit: (values: MasterDataFormValues) => void;
    onClose: () => void;
};

/** One create/edit form for all three levels; only the parent fields differ. */
export function MasterDataFormDrawer({ title, initial, parentFields, withTelegramEntityNames = false, withBookNumberSetting = false, busy, error, onSubmit, onClose }: FormProps) {
    const [name, setName] = useState(initial?.name ?? '');
    const [shortName, setShortName] = useState(initial?.short_name ?? '');
    const [code, setCode] = useState(initial?.code ?? '');
    const [showEntityNames, setShowEntityNames] = useState(initial?.telegram_show_entity_names ?? false);
    const [asksBookNumber, setAsksBookNumber] = useState(initial?.new_activation_book_number_enabled ?? false);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        onSubmit({
            name,
            short_name: shortName.trim() === '' ? null : shortName,
            code: code.trim() === '' ? null : code,
            // Sent only where it means something. The key is absent for the
            // other two levels rather than false, so a payload never claims to
            // configure a setting that level does not have.
            ...(withTelegramEntityNames ? { telegram_show_entity_names: showEntityNames } : {}),
            ...(withBookNumberSetting ? { new_activation_book_number_enabled: asksBookNumber } : {}),
        });
    };

    return (
        <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={title}>
            <div className="modal">
                <h3>{title}</h3>
                {error && <div className="alert alert-error">{error}</div>}
                <form onSubmit={submit}>
                    {parentFields}
                    <div className="field">
                        <label htmlFor="md-name">{ar.md_name}</label>
                        <input id="md-name" value={name} onChange={(e) => setName(e.target.value)} required autoFocus />
                    </div>
                    <div className="field">
                        <label htmlFor="md-short">{ar.md_short_name}</label>
                        <input id="md-short" value={shortName} onChange={(e) => setShortName(e.target.value)} />
                    </div>
                    <div className="field">
                        <label htmlFor="md-code">{ar.md_code}</label>
                        <input id="md-code" value={code} onChange={(e) => setCode(e.target.value)} />
                    </div>
                    {withTelegramEntityNames && (
                        <div className="field">
                            <label className="check" htmlFor="md-telegram-entity-names">
                                <input
                                    id="md-telegram-entity-names"
                                    type="checkbox"
                                    checked={showEntityNames}
                                    onChange={(e) => setShowEntityNames(e.target.checked)}
                                />
                                <span>{ar.md_telegram_show_entity_names}</span>
                            </label>
                            <p className="field-help">{ar.md_telegram_show_entity_names_help}</p>
                        </div>
                    )}
                    {withBookNumberSetting && (
                        <div className="field">
                            <label className="check" htmlFor="md-book-number">
                                <input
                                    id="md-book-number"
                                    type="checkbox"
                                    checked={asksBookNumber}
                                    onChange={(e) => setAsksBookNumber(e.target.checked)}
                                />
                                <span>{ar.md_new_activation_book_number}</span>
                            </label>
                            <p className="field-help">{ar.md_new_activation_book_number_help}</p>
                        </div>
                    )}
                    <div className="row">
                        <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>{ar.cancel}</button>
                        <button type="submit" className="btn" disabled={busy || name.trim() === ''}>
                            {busy ? ar.saving : ar.save}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

type UsersProps = {
    level: MasterDataLevel;
    recordId: number;
    users: AssignedUsers;
    canManage: boolean;
    /** The server filtered this section out; it is not merely empty. */
    withheld: boolean;
    onChanged: (users: AssignedUsers) => void;
};

/**
 * Direct grants are editable here; inherited ones are shown read-only with the
 * level they came from, so it is obvious why a user has access they were never
 * explicitly given.
 *
 * Three distinct states, and conflating any two of them misleads somebody:
 * withheld (not allowed to look), empty (allowed, nothing to see), and
 * populated.
 */
export function AssignedUsersManager({ level, recordId, users, canManage, withheld, onChanged }: UsersProps) {
    const [options, setOptions] = useState<AssignableUser[]>([]);
    const [selected, setSelected] = useState<number | ''>('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!canManage || withheld) return;
        void listAssignableUsers().then(setOptions).catch(() => setOptions([]));
    }, [canManage, withheld]);

    const assign = async () => {
        if (selected === '') return;
        setBusy(true);
        setError(null);
        try {
            onChanged(await assignUserToRecord(level, recordId, Number(selected)));
            setSelected('');
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    };

    const revoke = async (user: AssignedUser) => {
        if (!window.confirm(ar.md_revoke_confirm.replace(':name', user.name ?? ''))) return;
        setBusy(true);
        setError(null);
        try {
            onChanged(await revokeUserFromRecord(level, recordId, user.user_id));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    };

    const inheritedLabel = (source: AssignedUser['source']): string =>
        source === 'classification' ? ar.md_inherited_from_classification : ar.md_inherited_from_entity;

    if (withheld) {
        // No table, no empty-state wording, and no assign control — the caller
        // was not allowed to see who holds a grant, and saying "no users" here
        // would be a false statement about access control.
        return (
            <section className="card">
                <h2>{ar.md_assigned_users}</h2>
                <p className="desc">{ar.md_users_withheld}</p>
                <p className="muted">{ar.md_users_withheld_note}</p>
            </section>
        );
    }

    return (
        <section className="card">
            <h2>{ar.md_assigned_users}</h2>
            <p className="sub">{ar.md_assigned_users_intro}</p>

            {error && <div className="alert alert-error">{error}</div>}

            {canManage && (
                <div className="md-assign">
                    <div className="field">
                        <label htmlFor="md-assign-user">{ar.md_assign_user}</label>
                        <Select
                            id="md-assign-user"
                            value={selected === '' ? '' : String(selected)}
                            placeholder={ar.md_pick_user}
                            options={options.map((user) => ({
                                value: String(user.id),
                                label: `${user.name} — ${user.email}`,
                            }))}
                            onChange={(value) => setSelected(value === '' ? '' : Number(value))}
                        />
                    </div>
                    <button type="button" className="btn btn-sm" disabled={busy || selected === ''} onClick={() => void assign()}>
                        {busy ? ar.saving : ar.md_assign}
                    </button>
                </div>
            )}

            {users.direct.length === 0 && users.inherited.length === 0 ? (
                <p className="desc">{ar.md_no_users}</p>
            ) : (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.md_user}</th>
                                <th>{ar.md_access_source}</th>
                                <th>{ar.md_granted_by}</th>
                                <th>{ar.accounts_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {users.direct.map((user) => (
                                <tr key={`direct-${user.grant_id}`}>
                                    <td>
                                        {user.name}
                                        {user.is_disabled && <span className="badge badge-warn md-badge">{ar.md_user_disabled}</span>}
                                        <div className="muted">{user.email}</div>
                                    </td>
                                    <td><span className="badge badge-ok">{ar.md_direct_access}</span></td>
                                    <td>{user.granted_by ?? '—'}</td>
                                    <td>
                                        {canManage && (
                                            <button type="button" className="btn btn-sm btn-danger-outline" disabled={busy} onClick={() => void revoke(user)}>
                                                {ar.md_revoke}
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {users.inherited.map((user) => (
                                <tr key={`inherited-${user.grant_id}`} className="md-row-inherited">
                                    <td>
                                        {user.name}
                                        <div className="muted">{user.email}</div>
                                    </td>
                                    <td><span className="badge badge-soft">{inheritedLabel(user.source)}</span></td>
                                    <td>{user.granted_by ?? '—'}</td>
                                    <td><span className="muted">{ar.md_manage_at_parent}</span></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
