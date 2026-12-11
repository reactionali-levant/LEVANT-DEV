import { ar } from '../i18n/ar';

export type HierarchySnapshot = {
    resolved: boolean;
    classification: string | null;
    entity: string | null;
    distribution_place: string | null;
};

/**
 * Classification › entity › distribution place, as the server resolved it.
 *
 * Rows filed before the hierarchy existed carry only the free text captured at
 * the time. Those are still shown — losing them would be worse — but badged so
 * nobody reads them as a link to a managed record.
 */
export function HierarchyTrail({ hierarchy, compact = false }: { hierarchy: HierarchySnapshot | null; compact?: boolean }) {
    if (!hierarchy) return <span className="muted">—</span>;

    const parts = [hierarchy.classification, hierarchy.entity, hierarchy.distribution_place]
        .map((part) => (part && part.trim() !== '' ? part : null));

    if (parts.every((part) => part === null)) return <span className="muted">—</span>;

    return <span className="hierarchy-trail">
        {parts.map((part, index) => <span key={index}>
            {index > 0 && <span className="hierarchy-trail__sep"> › </span>}
            <span className={part === null ? 'muted' : undefined}>{part ?? ar.hierarchy_unknown}</span>
        </span>)}
        {!hierarchy.resolved && <span
            className="badge badge-warn hierarchy-trail__badge"
            title={compact ? ar.hierarchy_historical_hint : undefined}
        >{ar.hierarchy_historical}</span>}
    </span>;
}
