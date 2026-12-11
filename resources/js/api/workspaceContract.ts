/**
 * The workspace payload, normalized once and defensively.
 *
 * Pure: no React, no axios, no side effects, so `npm run test:contract` runs it
 * directly. That matters more here than usual, because this is the module that
 * decides what a person is shown, and the interesting cases are the malformed
 * ones.
 *
 * **Everything fails closed.** A missing payload, a truncated one, a
 * `navigation` that arrived as an object instead of a list, an entry with no
 * href — each yields the safe minimum rather than a guess. The alternative is a
 * half-rendered menu during a rolling deployment, which looks like a permission
 * bug and is reported as one.
 *
 * None of this is an authorisation boundary. The server decides; a client that
 * ignored every line here would still get 403s. What this decides is what is
 * *offered*, and offering something that will be refused is its own kind of
 * broken.
 */

export type WorkspaceKey =
    | 'admin'
    | 'staff'
    | 'classification_supervisor'
    | 'billing'
    | 'finance'
    | 'sender'
    | 'minimal';

export interface NavigationItem {
    key: string;
    /** An i18n key, resolved against the Arabic strings — never display text. */
    label: string;
    href: string;
    section?: string;
}

export interface Workspace {
    key: WorkspaceKey;
    home: string;
    navigation: NavigationItem[];
    capabilities: Record<string, boolean>;
    notice: string | null;
}

/**
 * Every workspace the server can answer with — `WorkspaceService::WORKSPACE_*`.
 *
 * `finance` was missing from 2026-09-07, when the server started sending it,
 * until 2026-10-09: every Finance account got the safe minimum — no Provider
 * Billing in the menu and none of its capabilities — because an unknown key is
 * refused, exactly as it is meant to be. `workspaceContract.test.ts` now reads
 * the PHP constants and fails when the two lists differ.
 */
export const WORKSPACE_KEYS: readonly WorkspaceKey[] = [
    'admin',
    'staff',
    'classification_supervisor',
    'billing',
    'finance',
    'sender',
    'minimal',
];

const KNOWN_KEYS: readonly string[] = WORKSPACE_KEYS;

/**
 * What a client falls back to when it cannot understand the server.
 *
 * Your own account and the way out. Never accounts, never hierarchy, never
 * anything scoped — a payload we cannot read is not evidence of authority.
 */
export const SAFE_MINIMUM: Workspace = {
    key: 'minimal',
    home: '/profile/security',
    navigation: [{ key: 'security', label: 'nav_security', href: '/profile/security' }],
    capabilities: {},
    notice: 'workspace_unavailable',
};

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/** A navigation entry, or null if it is not one. */
function normalizeItem(raw: unknown): NavigationItem | null {
    if (!isRecord(raw)) return null;

    const key = raw.key;
    const label = raw.label;
    const href = raw.href;
    if (typeof key !== 'string' || key === '') return null;
    if (typeof label !== 'string' || label === '') return null;
    // Absolute in-app paths only. A protocol-relative or absolute URL in a menu
    // entry would be an open redirect wearing a menu's clothes.
    if (typeof href !== 'string' || !href.startsWith('/') || href.startsWith('//')) return null;

    const item: NavigationItem = { key, label, href };
    if (typeof raw.section === 'string' && raw.section !== '') {
        item.section = raw.section;
    }
    return item;
}

/** Only real booleans survive. A truthy string is not a capability. */
function normalizeCapabilities(raw: unknown): Record<string, boolean> {
    if (!isRecord(raw)) return {};

    const out: Record<string, boolean> = {};
    for (const [key, value] of Object.entries(raw)) {
        if (typeof value === 'boolean') out[key] = value;
    }
    return out;
}

export function normalizeWorkspace(raw: unknown): Workspace {
    if (!isRecord(raw)) return SAFE_MINIMUM;

    const key = raw.key;
    if (typeof key !== 'string' || !KNOWN_KEYS.includes(key)) {
        // An unknown workspace key means this client is older than the server.
        // Guessing which menu it meant is exactly the wrong instinct.
        return SAFE_MINIMUM;
    }

    if (!Array.isArray(raw.navigation)) return SAFE_MINIMUM;

    const navigation = raw.navigation
        .map(normalizeItem)
        .filter((item): item is NavigationItem => item !== null);

    // A payload whose entries were all unreadable is not a workspace with an
    // empty menu; it is a payload we did not understand.
    if (navigation.length === 0) return SAFE_MINIMUM;

    const home = typeof raw.home === 'string' && raw.home.startsWith('/') && !raw.home.startsWith('//')
        ? raw.home
        : navigation[0].href;

    return {
        key: key as WorkspaceKey,
        home,
        navigation,
        capabilities: normalizeCapabilities(raw.capabilities),
        notice: typeof raw.notice === 'string' && raw.notice !== '' ? raw.notice : null,
    };
}

/**
 * Whether a page may be offered.
 *
 * Keyed on the navigation the server sent, not on a role. A route guard using
 * this is a courtesy that keeps somebody off a page that would only 403; the
 * API refuses them either way.
 */
export function hasNavigationKey(workspace: Workspace | null, key: string): boolean {
    return (workspace?.navigation ?? []).some((item) => item.key === key);
}

/** A server-computed capability, false unless it arrived as exactly true. */
export function can(workspace: Workspace | null, capability: string): boolean {
    return workspace?.capabilities?.[capability] === true;
}

/**
 * The ONE navigation entry a page belongs to, by key: the entry whose href is
 * the longest that is the path itself or a whole-segment parent of it.
 *
 * Matching each entry on its own by prefix lit two at once — `/admin/intake`
 * is a parent of `/admin/intake/operators`, so «إدارة الاستقبال» and
 * «مشغّلو الاستقبال» were both active on the Operator page. The longest match
 * keeps what the prefix rule was for — `/admin/users/123` under
 * «المستخدمون» — and never lights a parent beside its own child.
 *
 * Whole segments only: `/admin/users` is not a parent of `/admin/users-old`
 * (a trailing slash on the path is a segment boundary like any other), and `/`
 * matches only itself, so a root entry cannot claim every page. Two entries
 * with the same href are the same destination, and the first one sent wins.
 */
export function activeNavigationKey(pathname: string, items: readonly NavigationItem[]): string | null {
    let best: NavigationItem | null = null;

    for (const item of items) {
        const matches = pathname === item.href || (item.href !== '/' && pathname.startsWith(item.href + '/'));
        if (matches && (best === null || item.href.length > best.href.length)) {
            best = item;
        }
    }

    return best?.key ?? null;
}

/**
 * The menu, split into its sections in the order the server sent them.
 *
 * Entries without a section come first, which is what every workspace but the
 * admin one consists of entirely.
 */
export function groupedNavigation(workspace: Workspace | null): Array<{
    section: string | null;
    items: NavigationItem[];
}> {
    // Keyed by section, not accumulated by consecutive run.
    //
    // The run version produced a new group every time the section changed, so a
    // single unsectioned item sitting in the middle of the admin block split it
    // in two: the إدارة header rendered twice, with an unlabelled group between
    // them, and React saw duplicate keys because the group key is the section.
    //
    // The server now orders items by section, so runs would be contiguous
    // anyway. Keying by section makes a duplicate header impossible rather than
    // merely unlikely — if the ordering is ever bypassed, the items merge into
    // the group that already exists instead of opening a second one.
    const groups = new Map<string, { section: string | null; items: NavigationItem[] }>();

    for (const item of workspace?.navigation ?? []) {
        const section = item.section ?? null;
        const key = section ?? ' main';
        const existing = groups.get(key);
        if (existing) {
            existing.items.push(item);
        } else {
            groups.set(key, { section, items: [item] });
        }
    }

    // A group exists only because an item created it, so an empty section
    // cannot be rendered.
    return [...groups.values()];
}
