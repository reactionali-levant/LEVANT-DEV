import { useCallback, useEffect, useRef, useState } from 'react';
import {
    createClassification,
    createDistributionPlace,
    createEntity,
    listClassificationOptions,
    listDistributionPlaceOptions,
    listEntityOptions,
    type AccountCapabilities,
    type HierarchyOption,
} from '../api/accounts';
import { ar } from '../i18n/ar';
import { Combobox } from './Combobox';

export type HierarchySelection = {
    classification_id: number | null;
    entity_id: number | null;
    distribution_place_id: number | null;
};

export type HierarchyCurrentNames = {
    classification?: HierarchyOption | null;
    entity?: HierarchyOption | null;
    distribution_place?: HierarchyOption | null;
};

type Props = {
    value: HierarchySelection;
    onChange: (next: HierarchySelection) => void;
    capabilities: AccountCapabilities;
    disabled?: boolean;
    errors?: Partial<Record<keyof HierarchySelection, string>>;
    /** Inactive assignments the account already carries, shown but not selectable. */
    inactiveCurrent?: HierarchyCurrentNames;
    /**
     * The names the record already carries, so a current value outside the
     * loaded (capped) options still shows its name instead of an empty box.
     */
    current?: HierarchyCurrentNames;
    /** Compact rendering for the filter bar, where the levels are optional. */
    variant?: 'form' | 'filter';
};

/**
 * Classification -> Entity -> Distribution Place, cascading.
 *
 * Two things this has to get right:
 *  - Never submit a stale child id. Changing a parent clears the descendants
 *    before their new options arrive.
 *  - Never let a slow response for an old parent overwrite the list for the
 *    current one. Each load carries a sequence number and only the newest wins.
 */
export function HierarchyPicker({
    value,
    onChange,
    capabilities,
    disabled = false,
    errors = {},
    inactiveCurrent = {},
    current = {},
    variant = 'form',
}: Props) {
    const [classifications, setClassifications] = useState<HierarchyOption[]>([]);
    const [entities, setEntities] = useState<HierarchyOption[]>([]);
    const [places, setPlaces] = useState<HierarchyOption[]>([]);
    const [loadingClassifications, setLoadingClassifications] = useState(false);
    const [loadingEntities, setLoadingEntities] = useState(false);
    const [loadingPlaces, setLoadingPlaces] = useState(false);
    const [classificationError, setClassificationError] = useState<string | null>(null);
    const [entityError, setEntityError] = useState<string | null>(null);
    const [placeError, setPlaceError] = useState<string | null>(null);

    const classificationSeq = useRef(0);
    const entitySeq = useRef(0);
    const placeSeq = useRef(0);

    /*
     * One loader for every level.
     *
     * A failure empties the list and says so, with a retry. It used to be an
     * unhandled rejection that left the PREVIOUS parent's options in place —
     * shown again once loading stopped, so a click or Enter filed a Place of
     * the wrong Entity. (While loading, the Combobox shows the spinner and
     * Enter commits nothing.)
     *
     * `search` asks the server, because the options are capped at 200 by
     * name and filtering only what was loaded made the rest unfindable.
     */
    const load = useCallback(async (
        seqRef: { current: number },
        fetch: () => Promise<HierarchyOption[]>,
        set: (options: HierarchyOption[]) => void,
        setLoading: (loading: boolean) => void,
        setError: (error: string | null) => void,
    ) => {
        const seq = ++seqRef.current;
        setError(null);
        setLoading(true);
        try {
            const options = await fetch();
            if (seq === seqRef.current) set(options);
        } catch {
            if (seq === seqRef.current) {
                set([]);
                setError(ar.combobox_load_failed);
            }
        } finally {
            if (seq === seqRef.current) setLoading(false);
        }
    }, []);

    const refreshClassifications = useCallback((search = '') => load(
        classificationSeq, () => listClassificationOptions(search),
        setClassifications, setLoadingClassifications, setClassificationError,
    ), [load]);

    useEffect(() => {
        void refreshClassifications();
    }, [refreshClassifications]);

    const loadEntities = useCallback(async (classificationId: number | null, search = '') => {
        if (classificationId === null) {
            ++entitySeq.current;
            setEntities([]);
            setEntityError(null);
            return;
        }
        await load(entitySeq, () => listEntityOptions(classificationId, search),
            setEntities, setLoadingEntities, setEntityError);
    }, [load]);

    const loadPlaces = useCallback(async (entityId: number | null, search = '') => {
        if (entityId === null) {
            ++placeSeq.current;
            setPlaces([]);
            setPlaceError(null);
            return;
        }
        await load(placeSeq, () => listDistributionPlaceOptions(entityId, search),
            setPlaces, setLoadingPlaces, setPlaceError);
    }, [load]);

    useEffect(() => {
        void loadEntities(value.classification_id);
    }, [value.classification_id, loadEntities]);

    useEffect(() => {
        void loadPlaces(value.entity_id);
    }, [value.entity_id, loadPlaces]);

    const pickClassification = (id: number | null) => {
        // Clearing descendants here, before their options load, is what stops a
        // stale entity/place id reaching the API.
        onChange({ classification_id: id, entity_id: null, distribution_place_id: null });
    };

    const pickEntity = (id: number | null) => {
        onChange({ ...value, entity_id: id, distribution_place_id: null });
    };

    const pickPlace = (id: number | null) => {
        onChange({ ...value, distribution_place_id: id });
    };

    // The Place is optional when filing an account, unless this reader reaches
    // the chosen Entity only through one of its Places (`requires_place`).
    const placeRequired = entities.find((e) => e.id === value.entity_id)?.requires_place === true;
    const placeOptional = variant === 'form' && value.entity_id !== null && !placeRequired;

    return (
        <div className={variant === 'filter' ? 'hierarchy-picker hierarchy-picker--filter' : 'hierarchy-picker'}>
            <Combobox
                label={ar.accounts_classification}
                value={value.classification_id}
                options={classifications}
                onChange={pickClassification}
                disabled={disabled}
                placeholder={ar.accounts_pick_classification}
                error={errors.classification_id ?? null}
                inactiveCurrent={inactiveCurrent.classification ?? null}
                currentOption={current.classification ?? null}
                loading={loadingClassifications}
                loadError={classificationError}
                onRetry={() => void refreshClassifications()}
                onSearch={(q) => void refreshClassifications(q)}
                onCreate={capabilities.can_manage_classifications
                    ? async (name) => {
                        const created = await createClassification(name);
                        await refreshClassifications();
                        pickClassification(created.id);
                    }
                    : undefined}
                createLabel={ar.accounts_create_classification}
            />

            <Combobox
                label={ar.accounts_entity}
                value={value.entity_id}
                options={entities}
                onChange={pickEntity}
                disabled={disabled || value.classification_id === null}
                disabledHint={ar.accounts_pick_classification_first}
                loading={loadingEntities}
                placeholder={ar.accounts_pick_entity}
                emptyText={ar.accounts_no_entities}
                error={errors.entity_id ?? null}
                inactiveCurrent={inactiveCurrent.entity ?? null}
                currentOption={current.entity ?? null}
                loadError={entityError}
                onRetry={() => void loadEntities(value.classification_id)}
                onSearch={(q) => void loadEntities(value.classification_id, q)}
                onCreate={capabilities.can_manage_entities && value.classification_id !== null
                    ? async (name) => {
                        const created = await createEntity(value.classification_id as number, name);
                        await loadEntities(value.classification_id);
                        pickEntity(created.id);
                    }
                    : undefined}
                createLabel={ar.accounts_create_entity}
            />

            <Combobox
                label={placeOptional ? ar.accounts_distribution_place_optional : ar.accounts_distribution_place}
                value={value.distribution_place_id}
                options={places}
                onChange={pickPlace}
                disabled={disabled || value.entity_id === null}
                disabledHint={ar.accounts_pick_entity_first}
                loading={loadingPlaces}
                placeholder={ar.accounts_pick_place}
                emptyText={ar.accounts_no_places}
                error={errors.distribution_place_id ?? null}
                inactiveCurrent={inactiveCurrent.distribution_place ?? null}
                currentOption={current.distribution_place ?? null}
                loadError={placeError}
                onRetry={() => void loadPlaces(value.entity_id)}
                onSearch={(q) => void loadPlaces(value.entity_id, q)}
                onCreate={capabilities.can_manage_distribution_places && value.entity_id !== null
                    ? async (name) => {
                        const created = await createDistributionPlace(value.entity_id as number, name);
                        await loadPlaces(value.entity_id);
                        pickPlace(created.id);
                    }
                    : undefined}
                createLabel={ar.accounts_create_place}
            />
            {variant === 'form' && value.entity_id !== null && value.distribution_place_id === null && (
                <p className="hint">{placeRequired ? ar.accounts_place_required_hint : ar.accounts_place_optional_hint}</p>
            )}
        </div>
    );
}
