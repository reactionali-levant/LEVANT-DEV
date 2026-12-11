/*
 * The access page's types and its pure rules.
 *
 * Import-free on purpose, like the other *Contract modules: the Node contract
 * runner loads this file directly, and `access.ts` imports axios. Every rule
 * here mirrors a server refusal — the page uses it to avoid offering an action
 * the server would refuse, never as the decision itself.
 */

export type CatalogPermission = {
    key: string;
    label: string;
    description: string;
    explicit_only: boolean;
    billing_allowed: boolean;
};

export type CatalogGroup = {
    key: string;
    title: string;
    permissions: CatalogPermission[];
};

export type AccessRole = {
    key: string;
    name: string;
    description: string | null;
    is_system: boolean;
    is_active: boolean;
    is_assignment_role: boolean;
    version: number;
    account_scope_default: 'all' | 'restricted';
    permissions: string[];
    permissions_count: number;
    users_count: number;
    active_users_count: number;
    pending_invites_count: number;
};

export type OverrideState = 'inherit' | 'allow' | 'deny';

export type PermissionSource =
    | 'disabled' | 'unknown' | 'billing_restricted' | 'named_grant' | 'named_only'
    | 'denied' | 'allowed' | 'role' | 'none';

export type EffectivePermission = {
    key: string;
    allowed: boolean;
    source: PermissionSource;
    override: OverrideState;
    role_grants: boolean;
};

export type UserAccess = {
    user: {
        id: number;
        name: string;
        email: string;
        role: string;
        role_name: string;
        role_is_active: boolean;
        is_disabled: boolean;
        is_assignment_role: boolean;
    };
    permissions: EffectivePermission[];
    summary: AccessSummary | null;
    can_manage_permissions: boolean;
    can_change_role: boolean;
};

export type NamedRef = { id: number; name: string };

export type AccessSurfaceKey = 'website_accounts' | 'telegram_lookup' | 'extension_operations' | 'intake_bot';

export type AccessSurface = {
    key: AccessSurfaceKey;
    permission: string | null;
    allowed: boolean;
    accounts: 'generic_scope' | 'all' | 'intake_identity' | 'none';
    telegram_linked?: boolean;
};

export type DedicatedAssignment = {
    role: string;
    classifications: NamedRef[];
    entities: NamedRef[];
    problems: string[];
    manage_path: string;
};

export type IntakeIdentity = {
    kind: 'sender' | 'classification_supervisor' | 'operator';
    active: boolean;
    manage_path: string;
    classifications?: NamedRef[];
    // Only ever set on an operator: the org-wide (Hermes) operator serves every
    // classification and holds no pivot rows, so `classifications` is empty.
    operates_all_classifications?: boolean;
};

export type AccessScopeSummary = {
    mode: 'all' | 'restricted' | 'assignment';
    source: 'role' | 'user' | 'assignment';
    role_default: 'all' | 'restricted';
    setting: 'all' | 'restricted' | null;
    locked_by_assignment: boolean;
    grants: Record<ScopeLevel, number>;
};

/** The server's summary of one person; the page renders it and decides nothing. */
export type AccessSummary = {
    dedicated_assignment: DedicatedAssignment | null;
    intake_identities: IntakeIdentity[];
    scope: AccessScopeSummary | null;
    surfaces: AccessSurface[];
    exceptions_count: number;
    can_view_scope: boolean;
    can_manage_scope: boolean;
};

export type ScopeMode = 'inherit' | 'all' | 'restricted';

export type ScopeLevel = 'classification' | 'entity' | 'distribution_place' | 'account';

export type ScopeGrant = {
    level: ScopeLevel;
    id: number;
    label: string | null;
    sublabel: string | null;
};

export type AccessScope = {
    user_id: number;
    setting: ScopeMode;
    effective_mode: 'all' | 'restricted' | 'assignment';
    source: 'assignment' | 'user' | 'role';
    role_default: 'all' | 'restricted';
    is_assignment_role: boolean;
    grants: ScopeGrant[];
};

export type ScopeOption = {
    id: number;
    label: string;
    sublabel: string | null;
};

/**
 * May this permission be ticked for this role?
 *
 * Never an EXPLICIT_ONLY key («فردي فقط») — no role may confer one. Never, for
 * `billing`, a key outside its allow-list. Both are refused by the server; the
 * editor shows them disabled so nobody ticks a box that cannot be saved.
 */
export function canTickInRole(permission: CatalogPermission, roleKey: string): boolean {
    if (permission.explicit_only) {
        return false;
    }
    if (roleKey === 'billing' && !permission.billing_allowed) {
        return false;
    }
    return true;
}

/** Add or remove one key, returning a new sorted set. */
export function togglePermission(set: readonly string[], key: string): string[] {
    const next = set.includes(key) ? set.filter((k) => k !== key) : [...set, key];
    return [...next].sort();
}

/**
 * The states a person-level control offers. An EXPLICIT_ONLY key has no role
 * grant to withhold, so it is held by name or not held at all.
 */
export function overrideStatesFor(permission: Pick<CatalogPermission, 'explicit_only'>): OverrideState[] {
    return permission.explicit_only ? ['inherit', 'allow'] : ['inherit', 'allow', 'deny'];
}

/**
 * The roles a person may be GIVEN from the user screens: active, and not an
 * intake identity (a sender or supervisor arrives through its own workflow,
 * with the assignment that defines it). The person's current role is always
 * listed so the control can show it, disabled when it could not be chosen.
 */
export function assignableRoleOptions(
    roles: readonly AccessRole[],
    current?: string,
): Array<{ value: string; label: string; disabled?: boolean }> {
    const options: Array<{ value: string; label: string; disabled?: boolean }> = roles
        .filter((role) => role.is_active && !role.is_assignment_role)
        .map((role) => ({ value: role.key, label: role.name }));
    if (current !== undefined && !options.some((option) => option.value === current)) {
        const role = roles.find((r) => r.key === current);
        options.push({ value: current, label: role?.name ?? current, disabled: true });
    }
    return options;
}

export type ScopeSummary =
    | { kind: 'all' }
    | { kind: 'assignment' }
    | { kind: 'nothing' }
    | { kind: 'grants'; count: number };

/**
 * What this person actually sees, in one line.
 *
 * Restricted with no grants is NOTHING. There is no reading of an empty grant
 * list that means "everything" — the server's rule, restated so the page can
 * never suggest otherwise.
 */
export function summariseScope(scope: Pick<AccessScope, 'effective_mode' | 'grants'>): ScopeSummary {
    if (scope.effective_mode === 'assignment') {
        return { kind: 'assignment' };
    }
    if (scope.effective_mode === 'all') {
        return { kind: 'all' };
    }
    return scope.grants.length === 0 ? { kind: 'nothing' } : { kind: 'grants', count: scope.grants.length };
}

/** A per-person answer rather than the role's: «سماح» or «منع» set for this person. */
export function isException(permission: Pick<EffectivePermission, 'override'>): boolean {
    return permission.override !== 'inherit';
}

export type ReachKind = 'all' | 'scope' | 'intake' | 'none';

/**
 * Which accounts a channel reaches, as the server stated it.
 *
 * `all` is only ever the Extension's answer — `starlink-operations.use` means
 * every account there — and it is never inferred from the generic scope.
 */
export function surfaceReach(surface: Pick<AccessSurface, 'allowed' | 'accounts'>): ReachKind {
    if (!surface.allowed) return 'none';
    switch (surface.accounts) {
        case 'all': return 'all';
        case 'generic_scope': return 'scope';
        case 'intake_identity': return 'intake';
        default: return 'none';
    }
}

export type ScopeSourceKind = 'role' | 'user' | 'supervisor_assignment' | 'sender_assignment';

/** Where this person's generic scope comes from, in the terms the page states it. */
export function scopeSourceKind(source: 'role' | 'user' | 'assignment', role: string): ScopeSourceKind {
    if (source === 'assignment') return role === 'sender' ? 'sender_assignment' : 'supervisor_assignment';
    return source;
}

/**
 * Should the page warn that the Extension reaches more than the website?
 *
 * Exactly when the Extension is allowed and the generic scope is anything but
 * everything — the case where "restricted to Classification A" would otherwise
 * be read as covering the Extension too.
 */
export function extensionWiderThanScope(summary: Pick<AccessSummary, 'surfaces' | 'scope'>): boolean {
    const extension = summary.surfaces.find((surface) => surface.key === 'extension_operations');
    if (extension === undefined || surfaceReach(extension) !== 'all') return false;
    return summary.scope === null || summary.scope.mode !== 'all';
}
