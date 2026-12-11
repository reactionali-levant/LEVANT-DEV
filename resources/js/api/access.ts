import { api } from './client';
import type {
    AccessRole, AccessScope, CatalogGroup, OverrideState, ScopeLevel, ScopeMode, ScopeOption, UserAccess,
} from './accessContract';

/*
 * «إدارة الأدوار والصلاحيات» — the server calls.
 *
 * Every write here is decided again on the server: role edits and overrides
 * need `platform.permissions.manage` held by name, scope edits need
 * `starlink-accounts.scope-grants.manage`. The page hides what the caller
 * cannot do; it never decides it.
 */

export async function fetchPermissionCatalog(): Promise<CatalogGroup[]> {
    const { data } = await api.get('/api/platform/admin/access/catalog');
    return data.groups ?? [];
}

export async function fetchRoles(): Promise<{ roles: AccessRole[]; canManage: boolean }> {
    const { data } = await api.get('/api/platform/admin/access/roles');
    return { roles: data.roles ?? [], canManage: Boolean(data.can_manage) };
}

export type NewRole = {
    key: string;
    name: string;
    description: string | null;
    account_scope_default: 'all' | 'restricted';
};

export async function createRole(role: NewRole): Promise<AccessRole> {
    const { data } = await api.post('/api/platform/admin/access/roles', role);
    return data.role;
}

export type RolePatch = {
    version: number;
    name?: string;
    description?: string | null;
    is_active?: boolean;
    account_scope_default?: 'all' | 'restricted';
};

export async function updateRole(key: string, patch: RolePatch): Promise<AccessRole> {
    const { data } = await api.patch(`/api/platform/admin/access/roles/${encodeURIComponent(key)}`, patch);
    return data.role;
}

export async function syncRolePermissions(key: string, version: number, permissions: string[]): Promise<AccessRole> {
    const { data } = await api.put(`/api/platform/admin/access/roles/${encodeURIComponent(key)}/permissions`, {
        version,
        permissions,
    });
    return data.role;
}

export async function deleteRole(key: string, version: number): Promise<void> {
    await api.delete(`/api/platform/admin/access/roles/${encodeURIComponent(key)}`, { data: { version } });
}

export async function fetchUserAccess(userId: number): Promise<UserAccess> {
    const { data } = await api.get(`/api/platform/admin/access/users/${userId}`);
    return data;
}

export async function setPermissionOverride(userId: number, permission: string, state: OverrideState): Promise<void> {
    await api.put(`/api/platform/admin/access/users/${userId}/permission-overrides`, { permission, state });
}

export async function fetchUserScope(userId: number): Promise<AccessScope> {
    const { data } = await api.get(`/api/accounts/access/users/${userId}/scope`);
    return data.scope;
}

export async function setScopeMode(userId: number, mode: ScopeMode): Promise<AccessScope> {
    const { data } = await api.put(`/api/accounts/access/users/${userId}/scope/mode`, { mode });
    return data.scope;
}

export async function addScopeGrant(userId: number, level: ScopeLevel, id: number): Promise<AccessScope> {
    const { data } = await api.post(`/api/accounts/access/users/${userId}/scope/grants`, { level, id });
    return data.scope;
}

export async function removeScopeGrant(userId: number, level: ScopeLevel, id: number): Promise<AccessScope> {
    const { data } = await api.delete(`/api/accounts/access/users/${userId}/scope/grants`, { data: { level, id } });
    return data.scope;
}

export async function searchScopeOptions(level: ScopeLevel, q: string): Promise<ScopeOption[]> {
    const { data } = await api.get('/api/accounts/access/scope-options', { params: { level, q } });
    return data.options ?? [];
}
