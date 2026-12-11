import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { addScopeGrant, fetchUserScope, removeScopeGrant, searchScopeOptions, setScopeMode } from '../../api/access';
import {
    scopeSourceKind, summariseScope, type AccessScope, type ScopeLevel, type ScopeMode, type ScopeOption, type ScopeSourceKind,
} from '../../api/accessContract';
import { errorStatus, friendlyMessage } from '../../api/client';
import { ar } from '../../i18n/ar';
import { SearchField } from '../SearchField';
import { Select } from '../Select';

type Props = {
    userId: number;
    isSelf: boolean;
    role: string;
    /** From the server's summary: whether this viewer may read scope at all. */
    canView: boolean;
    /** The dedicated Intake page that owns this scope, when one does. */
    managePath: string | null;
    /** The Extension reaches more than this scope; say so beside it. */
    extensionWider: boolean;
};

const SOURCE_LABELS: Record<ScopeSourceKind, string> = {
    role: ar.acc_scope_source_role,
    user: ar.acc_scope_source_user,
    supervisor_assignment: ar.acc_scope_source_supervisor_assignment,
    sender_assignment: ar.acc_scope_source_sender_assignment,
};

const LEVEL_LABELS: Record<ScopeLevel, string> = {
    classification: ar.acc_level_classification,
    entity: ar.acc_level_entity,
    distribution_place: ar.acc_level_distribution_place,
    account: ar.acc_level_account,
};

/**
 * «نطاق الحسابات» for one person: which accounts they see, and why.
 *
 * The first line always states the RESULT — everything, nothing, their
 * assignment, or the union of N grants — so nobody has to combine a mode and a
 * list in their head. Restricted with no grants reads "لا يرى أي حساب", never
 * anything that could be taken for "everything".
 */
export function AccessScopePanel({ userId, isSelf, role, canView, managePath, extensionWider }: Props) {
    const [scope, setScope] = useState<AccessScope | null>(null);
    const [forbidden, setForbidden] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [level, setLevel] = useState<ScopeLevel>('account');
    const [query, setQuery] = useState('');
    const [options, setOptions] = useState<ScopeOption[]>([]);

    useEffect(() => {
        let alive = true;
        setScope(null);
        setForbidden(!canView);
        setError(null);
        // The summary already said this viewer may not read scope; the
        // endpoint would refuse the same, so there is nothing to ask.
        if (!canView) return () => { alive = false; };
        fetchUserScope(userId)
            .then((next) => { if (alive) setScope(next); })
            .catch((err) => {
                if (!alive) return;
                if (errorStatus(err) === 403) setForbidden(true);
                else setError(friendlyMessage(err, ar.acc_load_error));
            });
        return () => { alive = false; };
    }, [userId, canView]);

    useEffect(() => {
        if (forbidden || scope === null || scope.is_assignment_role) return;
        let alive = true;
        const timer = window.setTimeout(() => {
            searchScopeOptions(level, query)
                .then((next) => { if (alive) setOptions(next); })
                .catch(() => { if (alive) setOptions([]); });
        }, 250);
        return () => { alive = false; window.clearTimeout(timer); };
    }, [level, query, forbidden, scope]);

    async function change(work: () => Promise<AccessScope>): Promise<void> {
        setBusy(true);
        setError(null);
        try {
            setScope(await work());
        } catch (err) {
            setError(friendlyMessage(err, ar.acc_save_error));
        } finally {
            setBusy(false);
        }
    }

    if (forbidden) {
        return <section className="card"><h2>{ar.acc_scope_title}</h2><p className="hint">{ar.acc_scope_no_manage}</p></section>;
    }
    if (scope === null) {
        return <section className="card"><h2>{ar.acc_scope_title}</h2>{error ? <div className="alert alert-error">{error}</div> : <p className="empty">{ar.loading}</p>}</section>;
    }

    const summary = summariseScope(scope);
    const summaryText = summary.kind === 'all' ? ar.acc_scope_effective_all
        : summary.kind === 'nothing' ? ar.acc_scope_effective_nothing
        : summary.kind === 'assignment' ? ar.acc_scope_effective_assignment
        : ar.acc_scope_effective_grants(summary.count);
    const roleDefault = scope.role_default === 'all' ? ar.acc_scope_all : ar.acc_scope_restricted;
    const editable = !isSelf && !scope.is_assignment_role;

    return (
        <section className="card acc-scope">
            <h2>{ar.acc_scope_title}</h2>
            {error && <div className="alert alert-error">{error}</div>}
            <div className={`acc-scope__summary acc-scope__summary--${summary.kind}`}>{summaryText}</div>
            <p className="hint acc-scope__source">{SOURCE_LABELS[scopeSourceKind(scope.source, role)]}</p>
            {extensionWider && <p className="hint">{ar.acc_scope_extension_hint}</p>}

            {scope.is_assignment_role ? (
                <p className="hint">
                    {ar.acc_dedicated_hint}
                    {managePath !== null && <> <Link to={managePath}>{ar.acc_identity_manage}</Link></>}
                </p>
            ) : (
                <Select
                    label={ar.acc_scope_mode}
                    value={scope.setting}
                    disabled={!editable || busy}
                    options={[
                        { value: 'inherit', label: ar.acc_scope_mode_inherit(roleDefault) },
                        { value: 'all', label: ar.acc_scope_mode_all },
                        { value: 'restricted', label: ar.acc_scope_mode_restricted },
                    ]}
                    onChange={(next) => void change(() => setScopeMode(userId, next as ScopeMode))}
                />
            )}

            <h3 className="acc-subtitle">{ar.acc_scope_grants}</h3>
            {scope.grants.length === 0 ? (
                <p className="empty">{ar.acc_scope_empty}</p>
            ) : (
                <ul className="acc-grants">
                    {scope.grants.map((grant) => (
                        <li key={`${grant.level}:${grant.id}`} className="acc-grant">
                            <span className="badge badge-soft">{LEVEL_LABELS[grant.level]}</span>
                            <span className="acc-grant__label">{grant.label ?? `#${grant.id}`}</span>
                            {grant.sublabel && <span className="acc-grant__sub">{grant.sublabel}</span>}
                            {editable && (
                                <button type="button" className="btn btn-sm btn-ghost" disabled={busy}
                                        onClick={() => void change(() => removeScopeGrant(userId, grant.level, grant.id))}>
                                    {ar.acc_scope_remove}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {editable && (
                <div className="acc-grant-add">
                    <Select
                        value={level}
                        options={(Object.keys(LEVEL_LABELS) as ScopeLevel[]).map((key) => ({ value: key, label: LEVEL_LABELS[key] }))}
                        onChange={(next) => { setLevel(next as ScopeLevel); setOptions([]); }}
                    />
                    <SearchField value={query} onChange={setQuery} placeholder={ar.acc_scope_search} />
                    {options.length > 0 && (
                        <ul className="acc-options">
                            {options.map((option) => (
                                <li key={option.id}>
                                    <button type="button" className="acc-option" disabled={busy}
                                            onClick={() => void change(() => addScopeGrant(userId, level, option.id))}>
                                        <span>{option.label}</span>
                                        {option.sublabel && <span className="acc-grant__sub">{option.sublabel}</span>}
                                        <span className="acc-option__add">{ar.acc_scope_add}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </section>
    );
}
