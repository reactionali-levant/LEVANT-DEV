import { useState } from 'react';
import {
    createClassification,
    createDistributionPlace,
    createEntity,
    listClassificationOptions,
    listDistributionPlaceOptions,
    listEntityOptions,
    type AccountCapabilities,
    type HierarchyLevel,
    type HierarchyOption,
    type PendingHierarchyValue,
} from '../api/accounts';
import { friendlyMessage } from '../api/client';
import { Select } from './Select';
import { ar } from '../i18n/ar';

type Props = {
    pending: Record<HierarchyLevel, PendingHierarchyValue[]>;
    capabilities: AccountCapabilities;
    onResolve: (level: HierarchyLevel, hash: string, targetId: number) => Promise<void>;
    onShowAccounts: () => void;
};

const LEVELS: HierarchyLevel[] = ['classification', 'entity', 'distribution_place'];

/**
 * Unresolved hierarchy values carried by imported accounts.
 *
 * Mapping is a bulk write — one confirmed action updates every account sharing
 * the same normalised value — so the confirm step is deliberate and there is no
 * fuzzy matching anywhere in this flow.
 */
export function PendingHierarchyPanel({ pending, capabilities, onResolve, onShowAccounts }: Props) {
    const [level, setLevel] = useState<HierarchyLevel>('classification');
    const [options, setOptions] = useState<HierarchyOption[]>([]);
    const [parentId, setParentId] = useState<number | null>(null);
    const [parents, setParents] = useState<HierarchyOption[]>([]);
    const [selection, setSelection] = useState<Record<string, number | undefined>>({});
    const [busyHash, setBusyHash] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const rows = pending[level];
    const total = LEVELS.reduce((sum, key) => sum + pending[key].length, 0);

    if (total === 0) return null;

    const loadTargets = async (nextLevel: HierarchyLevel, nextParent: number | null) => {
        setError(null);
        try {
            if (nextLevel === 'classification') {
                setOptions(await listClassificationOptions());
                setParents([]);
            } else if (nextLevel === 'entity') {
                setParents(await listClassificationOptions());
                setOptions(nextParent === null ? [] : await listEntityOptions(nextParent));
            } else {
                setParents(await listClassificationOptions());
                setOptions(nextParent === null ? [] : await listDistributionPlaceOptions(nextParent));
            }
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    };

    const switchLevel = (next: HierarchyLevel) => {
        setLevel(next);
        setParentId(null);
        setSelection({});
        void loadTargets(next, null);
    };

    const createTarget = async (name: string) => {
        if (level === 'classification') return createClassification(name);
        if (parentId === null) throw new Error('parent_required');
        return level === 'entity' ? createEntity(parentId, name) : createDistributionPlace(parentId, name);
    };

    const apply = async (row: PendingHierarchyValue) => {
        const targetId = selection[row.hash];
        if (targetId === undefined) return;
        if (!window.confirm(ar.accounts_pending_confirm
            .replace(':name', row.name)
            .replace(':count', String(row.account_count)))) return;
        setBusyHash(row.hash);
        setError(null);
        try {
            await onResolve(level, row.hash, targetId);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusyHash(null);
        }
    };

    const createAndApply = async (row: PendingHierarchyValue) => {
        setBusyHash(row.hash);
        setError(null);
        try {
            const created = await createTarget(row.name);
            await onResolve(level, row.hash, created.id);
            await loadTargets(level, parentId);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusyHash(null);
        }
    };

    const canCreate = level === 'classification'
        ? capabilities.can_manage_classifications
        : level === 'entity'
            ? capabilities.can_manage_entities && parentId !== null
            : capabilities.can_manage_distribution_places && parentId !== null;

    return (
        <section className="card accounts-pending">
            <div className="accounts-pending__head">
                <div>
                    <h2>{ar.accounts_pending_title}</h2>
                    <p className="sub">{ar.accounts_pending_intro}</p>
                </div>
                <button type="button" className="link-btn" onClick={onShowAccounts}>{ar.accounts_pending_show}</button>
            </div>

            {error && <div className="alert alert-error">{error}</div>}

            <div className="chips">
                {LEVELS.map((key) => (
                    <button
                        key={key}
                        type="button"
                        className={`chip${level === key ? ' chip--active' : ''}`}
                        onClick={() => switchLevel(key)}
                    >
                        {levelLabel(key)} ({pending[key].length.toLocaleString('ar')})
                    </button>
                ))}
            </div>

            {level !== 'classification' && (
                <div className="field accounts-pending__parent">
                    <label htmlFor="pending-parent">
                        {level === 'entity' ? ar.accounts_classification : ar.accounts_classification}
                    </label>
                    <Select
                        id="pending-parent"
                        value={parentId === null ? '' : String(parentId)}
                        placeholder={ar.accounts_pick_classification}
                        options={parents.map((parent) => ({ value: String(parent.id), label: parent.name }))}
                        onChange={(value) => {
                            const next = value === '' ? null : Number(value);
                            setParentId(next);
                            void loadTargets(level, next);
                        }}
                    />
                    {level === 'distribution_place' && (
                        <p className="hint">{ar.accounts_pending_place_hint}</p>
                    )}
                </div>
            )}

            {rows.length === 0 ? (
                <p className="desc">{ar.accounts_pending_none}</p>
            ) : (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.accounts_pending_value}</th>
                                <th>{ar.accounts_pending_count}</th>
                                <th>{ar.accounts_pending_map_to}</th>
                                <th>{ar.accounts_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.hash}>
                                    <td><strong>{row.name}</strong></td>
                                    <td>{row.account_count.toLocaleString('ar')}</td>
                                    <td>
                                        <Select
                                            aria-label={`${ar.accounts_pending_map_to} ${row.name}`}
                                            value={selection[row.hash] === undefined ? '' : String(selection[row.hash])}
                                            placeholder={ar.accounts_pending_pick}
                                            options={options.map((option) => ({ value: String(option.id), label: option.name }))}
                                            onChange={(value) => setSelection({
                                                ...selection,
                                                [row.hash]: value === '' ? undefined : Number(value),
                                            })}
                                        />
                                    </td>
                                    <td>
                                        <div className="row-actions">
                                            <button
                                                type="button"
                                                className="btn btn-sm"
                                                disabled={selection[row.hash] === undefined || busyHash !== null}
                                                onClick={() => void apply(row)}
                                            >
                                                {busyHash === row.hash ? ar.saving : ar.accounts_pending_apply}
                                            </button>
                                            {canCreate && (
                                                <button
                                                    type="button"
                                                    className="btn btn-sm btn-ghost"
                                                    disabled={busyHash !== null}
                                                    onClick={() => void createAndApply(row)}
                                                >
                                                    {ar.accounts_pending_create}
                                                </button>
                                            )}
                                        </div>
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

function levelLabel(level: HierarchyLevel): string {
    if (level === 'classification') return ar.accounts_classification;
    if (level === 'entity') return ar.accounts_entity;
    return ar.accounts_distribution_place;
}
