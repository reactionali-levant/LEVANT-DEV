import { api } from './client';
import { normalizeWorkspace, SAFE_MINIMUM, type Workspace } from './workspaceContract';

/**
 * Fetches the workspace and hands back something usable no matter what came
 * back. A failed request is not authority to render an admin menu, so it
 * resolves to the safe minimum rather than throwing into a blank shell.
 */
export async function fetchWorkspace(): Promise<Workspace> {
    try {
        const { data } = await api.get<{ workspace?: unknown }>('/api/platform/workspace');
        return normalizeWorkspace(data?.workspace);
    } catch {
        return SAFE_MINIMUM;
    }
}

export type { Workspace, NavigationItem, WorkspaceKey } from './workspaceContract';
export { can, hasNavigationKey, groupedNavigation, SAFE_MINIMUM } from './workspaceContract';
