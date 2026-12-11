import { useEffect, useState } from 'react';
import { fetchRoles } from '../../api/access';
import { assignableRoleOptions, type AccessRole } from '../../api/accessContract';

/**
 * The roles the user screens may offer, from the server rather than a
 * hard-coded list: every active role that is not an intake identity, plus the
 * person's current role (shown, disabled, when it could not be chosen now).
 *
 * `null` until loaded. A failed load offers the current role only — the
 * server validates the choice regardless, so guessing a fallback list would
 * only put options on screen that might be refused.
 */
export function useRoleOptions(current?: string): Array<{ value: string; label: string; disabled?: boolean }> | null {
    const [roles, setRoles] = useState<AccessRole[] | null>(null);

    useEffect(() => {
        let alive = true;
        fetchRoles()
            .then((next) => { if (alive) setRoles(next.roles); })
            .catch(() => { if (alive) setRoles([]); });
        return () => { alive = false; };
    }, []);

    return roles === null ? null : assignableRoleOptions(roles, current);
}
