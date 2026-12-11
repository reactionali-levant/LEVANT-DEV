import { useEffect, useState } from 'react';
import { Navigate, useParams } from 'react-router-dom';
import { resolveLegacyIntakePartyTarget } from '../../api/masterData';
import { AppShell } from '../../components/AppShell';
import { ar } from '../../i18n/ar';

/**
 * Sends a retired /admin/intake/parties/:id URL to the right classification.
 *
 * The Intake Parties page is gone, but its links are not: they sit in bookmarks
 * and in months of Telegram messages. Redirecting every one of them to the list
 * would technically work while losing the record the visitor asked for, so the
 * mapping is resolved first and only an unmappable id falls back to the list.
 */
export function LegacyIntakePartyRedirect() {
    const params = useParams();
    const id = Number(params.id);
    const [target, setTarget] = useState<string | null>(null);

    useEffect(() => {
        let cancelled = false;

        const resolve = async () => {
            if (!Number.isFinite(id) || id <= 0) {
                if (!cancelled) setTarget('/admin/intake/classifications');

                return;
            }
            try {
                const classificationId = await resolveLegacyIntakePartyTarget(id);
                if (cancelled) return;
                setTarget(classificationId === null
                    ? '/admin/intake/classifications'
                    : `/admin/intake/classifications/${classificationId}`);
            } catch {
                // Unknown id, or no permission to resolve it: the list is the
                // honest destination, and it applies its own access rules.
                if (!cancelled) setTarget('/admin/intake/classifications');
            }
        };

        void resolve();

        return () => { cancelled = true; };
    }, [id]);

    if (target === null) {
        return <AppShell><section className="card accounts-state">{ar.loading}</section></AppShell>;
    }

    // `replace` so Back returns to wherever the stale link was followed from,
    // rather than to this resolver.
    return <Navigate to={target} replace />;
}
