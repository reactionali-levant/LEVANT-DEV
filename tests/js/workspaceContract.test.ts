/**
 * Unit tests for the workspace normalizer.
 *
 * Same harness as the other contract tests — the TypeScript compiler and Node,
 * both already required to build the app, with no test framework introduced.
 * A failing assertion throws, so the process exits non-zero.
 *
 *     npm run test:contract
 *
 * This is the module that decides what a person is shown, so the interesting
 * cases are the malformed ones: a payload from an older or newer server, a
 * truncated response, a `navigation` that arrived as an object. Every one of
 * them must land on the safe minimum rather than a guess, because a
 * half-rendered menu looks like a permission bug and gets reported as one.
 *
 * None of it is an authorisation boundary — the server refuses regardless.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    activeNavigationKey,
    can,
    groupedNavigation,
    hasNavigationKey,
    normalizeWorkspace,
    SAFE_MINIMUM,
    WORKSPACE_KEYS,
    type Workspace,
} from '../../resources/js/api/workspaceContract.js';

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed++;
    } catch (error) {
        failures.push(`${name}\n    ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) {
        throw new Error(message);
    }
}

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) {
        throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
    }
}

/** The shape the server actually sends for a supervisor. */
function supervisorPayload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        key: 'classification_supervisor',
        home: '/tools/accounts',
        navigation: [
            { key: 'accounts', label: 'nav_accounts', href: '/tools/accounts' },
            { key: 'approvals', label: 'nav_approvals', href: '/approvals' },
            { key: 'hierarchy', label: 'nav_hierarchy', href: '/hierarchy' },
            { key: 'senders', label: 'nav_senders', href: '/senders' },
            { key: 'security', label: 'nav_security', href: '/profile/security' },
        ],
        capabilities: { can_view_accounts: true, can_export: true, can_import: false },
        notice: null,
        ...overrides,
    };
}

/* ---- the happy path ------------------------------------------------------ */

test('a supervisor payload survives intact', () => {
    const workspace = normalizeWorkspace(supervisorPayload());

    assertEqual(workspace.key, 'classification_supervisor', 'key');
    assertEqual(workspace.home, '/tools/accounts', 'home');
    assertEqual(
        workspace.navigation.map((i) => i.key),
        ['accounts', 'approvals', 'hierarchy', 'senders', 'security'],
        'exactly the approved supervisor menu',
    );
    assertEqual(workspace.notice, null, 'no notice');
});

test('an admin payload keeps its sections in order', () => {
    const workspace = normalizeWorkspace({
        key: 'admin',
        home: '/dashboard',
        navigation: [
            { key: 'dashboard', label: 'nav_dashboard', href: '/dashboard' },
            { key: 'users', label: 'nav_users', href: '/admin/users', section: 'admin' },
            { key: 'audit', label: 'nav_audit', href: '/admin/audit', section: 'admin' },
            { key: 'help', label: 'nav_help', href: '/help' },
        ],
        capabilities: {},
        notice: null,
    });

    // This asserted [[null,1],['admin',2],[null,1]] — the unsectioned group
    // appearing twice — which is the defect, not the contract. The old
    // implementation opened a new group whenever the section changed, so a menu
    // whose sections were not contiguous rendered its header more than once and
    // handed React duplicate keys. An owner screenshot showed إدارة twice.
    //
    // Grouping is keyed by section now, so items merge into the group that
    // already exists no matter where they appear in the list.
    assertEqual(
        groupedNavigation(workspace).map((g) => [g.section, g.items.length]),
        [[null, 2], ['admin', 2]],
        'each section forms exactly one group',
    );
});

/* ---- failing closed ------------------------------------------------------- */

test('null, undefined and a string all yield the safe minimum', () => {
    for (const bad of [null, undefined, 'workspace', 42, []]) {
        assertEqual(normalizeWorkspace(bad), SAFE_MINIMUM, `refused: ${JSON.stringify(bad)}`);
    }
});

test('an unknown workspace key yields the safe minimum', () => {
    // An older client meeting a newer server. Guessing which menu was meant is
    // exactly the wrong instinct.
    const workspace = normalizeWorkspace(supervisorPayload({ key: 'superuser' }));
    assertEqual(workspace, SAFE_MINIMUM, 'unknown key');
});

test('navigation sent as an object rather than a list yields the safe minimum', () => {
    const workspace = normalizeWorkspace(
        supervisorPayload({ navigation: { accounts: { href: '/tools/accounts' } } }),
    );
    assertEqual(workspace, SAFE_MINIMUM, 'not a list');
});

test('a missing navigation yields the safe minimum', () => {
    const payload = supervisorPayload();
    delete payload.navigation;
    assertEqual(normalizeWorkspace(payload), SAFE_MINIMUM, 'absent');
});

test('a payload whose every entry is unreadable yields the safe minimum', () => {
    // Not "a workspace with an empty menu" — a payload we did not understand.
    const workspace = normalizeWorkspace(
        supervisorPayload({ navigation: [{}, { key: 'x' }, null, 'accounts'] }),
    );
    assertEqual(workspace, SAFE_MINIMUM, 'nothing usable');
});

test('unreadable entries are dropped without taking the readable ones with them', () => {
    const workspace = normalizeWorkspace(
        supervisorPayload({
            navigation: [
                { key: 'accounts', label: 'nav_accounts', href: '/tools/accounts' },
                { key: 'broken', label: 'nav_broken' },
                { key: 'security', label: 'nav_security', href: '/profile/security' },
            ],
        }),
    );

    assertEqual(workspace.navigation.map((i) => i.key), ['accounts', 'security'], 'partial');
});

test('an off-site href is not a menu entry', () => {
    // A protocol-relative or absolute URL in a menu entry is an open redirect
    // wearing a menu's clothes.
    for (const href of ['//evil.test/admin', 'https://evil.test', 'javascript:alert(1)', 'admin/users']) {
        const workspace = normalizeWorkspace(
            supervisorPayload({
                navigation: [
                    { key: 'bad', label: 'nav_x', href },
                    { key: 'security', label: 'nav_security', href: '/profile/security' },
                ],
            }),
        );
        assertEqual(workspace.navigation.map((i) => i.key), ['security'], `rejected: ${href}`);
    }
});

test('an unusable home falls back to the first entry rather than off-site', () => {
    for (const home of ['//evil.test', 'https://evil.test/x', 42, undefined]) {
        const workspace = normalizeWorkspace(supervisorPayload({ home }));
        assertEqual(workspace.home, '/tools/accounts', `home: ${JSON.stringify(home)}`);
    }
});

test('non-boolean capabilities are discarded, not coerced', () => {
    const workspace = normalizeWorkspace(
        supervisorPayload({
            capabilities: { can_export: 'yes', can_import: 1, can_approve: true, can_reject: false },
        }),
    );

    // 'yes' and 1 are truthy in JavaScript and are not permission to do
    // anything.
    assertEqual(workspace.capabilities, { can_approve: true, can_reject: false }, 'booleans only');
    assert(!can(workspace, 'can_export'), 'a truthy string is not a capability');
    assert(can(workspace, 'can_approve'), 'a real true survives');
});

test('capabilities sent as a list are treated as none', () => {
    const workspace = normalizeWorkspace(supervisorPayload({ capabilities: ['can_export'] }));
    assertEqual(workspace.capabilities, {}, 'not a map');
});

/* ---- what the guards read -------------------------------------------------- */

test('a navigation key gates a page, and a missing one closes it', () => {
    const workspace = normalizeWorkspace(supervisorPayload());

    assert(hasNavigationKey(workspace, 'approvals'), 'offered');
    assert(!hasNavigationKey(workspace, 'users'), 'not offered');
    assert(!hasNavigationKey(null, 'approvals'), 'no workspace grants nothing');
});

test('a capability is false unless it arrived as exactly true', () => {
    const workspace = normalizeWorkspace(supervisorPayload());

    assert(can(workspace, 'can_export'), 'true');
    assert(!can(workspace, 'can_import'), 'false');
    assert(!can(workspace, 'can_invent_things'), 'absent');
    assert(!can(null, 'can_export'), 'no workspace grants nothing');
});

/* ---- the forbidden links stay absent ----------------------------------------- */

test('a billing workspace offers nothing but its own account', () => {
    const workspace = normalizeWorkspace({
        key: 'billing',
        home: '/profile/security',
        navigation: [{ key: 'security', label: 'nav_security', href: '/profile/security' }],
        capabilities: { can_view_accounts: false, can_export: false },
        notice: 'billing_workspace_pending',
    });

    assertEqual(workspace.navigation.map((i) => i.key), ['security'], 'security only');
    for (const forbidden of ['accounts', 'hierarchy', 'users', 'senders', 'excel_lab', 'intake']) {
        assert(!hasNavigationKey(workspace, forbidden), `${forbidden} absent`);
    }
    assertEqual(workspace.notice, 'billing_workspace_pending', 'and it says why');
});

test('a sender workspace offers no accounts or export', () => {
    const workspace = normalizeWorkspace({
        key: 'minimal',
        home: '/profile/security',
        navigation: [{ key: 'security', label: 'nav_security', href: '/profile/security' }],
        capabilities: { can_view_accounts: false, can_export: false },
        notice: 'sender_workspace_pending',
    });

    assert(!hasNavigationKey(workspace, 'accounts'), 'no accounts');
    assert(!can(workspace, 'can_export'), 'no export');
});

test('the safe minimum itself never offers anything scoped', () => {
    const minimum: Workspace = SAFE_MINIMUM;

    assertEqual(minimum.navigation.map((i) => i.key), ['security'], 'security only');
    assertEqual(minimum.capabilities, {}, 'no capabilities at all');
    for (const forbidden of ['accounts', 'hierarchy', 'senders', 'approvals', 'users']) {
        assert(!hasNavigationKey(minimum, forbidden), `${forbidden} absent`);
    }
});

/* ---- the client knows every workspace the server can send ---------------------- */

/** What the server sends a Finance account holding `provider-billing.view` (`WorkspaceService::finance`). */
function financePayload(): Record<string, unknown> {
    return {
        key: 'finance',
        home: '/tools/provider-billing',
        navigation: [
            { key: 'dashboard', label: 'nav_dashboard', href: '/dashboard' },
            { key: 'provider_billing', label: 'nav_provider_billing', href: '/tools/provider-billing', section: 'accounts' },
            { key: 'help', label: 'nav_help', href: '/help', section: 'account' },
            { key: 'security', label: 'nav_security', href: '/profile/security', section: 'account' },
        ],
        capabilities: {
            can_view_accounts: false,
            can_view_provider_billing: true,
            can_correct_provider_billing: true,
            can_delete_provider_billing: true,
            can_settle_provider_billing_days: false,
        },
        notice: null,
    };
}

/*
 * Was: there was no `finance` key, and nothing said so. The server has sent it
 * since 2026-09-07; the normalizer refused the unknown key, as it should, and
 * every Finance account landed on the safe minimum — no Provider Billing in
 * the menu, and none of the capabilities the page reads.
 */
test('a finance workspace keeps Provider Billing and its capabilities', () => {
    const workspace = normalizeWorkspace(financePayload());

    assertEqual(workspace.key, 'finance', 'fell back to the safe minimum');
    assertEqual(workspace.home, '/tools/provider-billing', 'home');
    assert(hasNavigationKey(workspace, 'provider_billing'), 'Provider Billing is in the menu');
    assert(can(workspace, 'can_view_provider_billing'), 'the page may be viewed');
    assert(can(workspace, 'can_correct_provider_billing'), 'corrections are offered');
    assert(!can(workspace, 'can_settle_provider_billing_days'), 'an explicit false stays false');
    assert(!hasNavigationKey(workspace, 'accounts'), 'Finance is not given the account module');
});

/** `WorkspaceService::WORKSPACE_*`, read from the PHP itself. */
function serverWorkspaces(): string[] {
    const php = readFileSync(resolve(process.cwd(), 'app/Platform/Workspace/WorkspaceService.php'), 'utf8');

    return [...php.matchAll(/public\s+const\s+WORKSPACE_\w+\s*=\s*'([^']+)'\s*;/g)].map((m) => m[1]);
}

test('the client workspace list is exactly the server\'s WORKSPACE_* constants', () => {
    // Both directions, and never two empty lists: the client list always has
    // entries, so a regex that matched nothing fails here as well.
    assertEqual([...WORKSPACE_KEYS].sort(), serverWorkspaces().sort(), 'the SPA and the server disagree about the workspaces');
});

test('every workspace the server can send is kept, not replaced by the safe minimum', () => {
    const keys = serverWorkspaces();
    assert(keys.length > 0, 'no WORKSPACE_* constant was read, so the loop below would prove nothing');

    for (const key of keys) {
        const workspace = normalizeWorkspace({ ...financePayload(), key });
        assertEqual(workspace.key, key, `workspace '${key}' fell back to the safe minimum`);
        assertEqual(workspace.notice, null, `workspace '${key}' was replaced by the fallback`);
    }
});

// This test used to sit BELOW the report block: it ran after the verdict was
// printed, so a failure here was pushed onto a list nobody read and the suite
// still said "0 failing". Every test belongs above the report.
test('a section split across the payload still renders one group', () => {
    // The precise shape that reached production: an unsectioned item sitting
    // between two admin ones. The server orders sections now, so this payload
    // should not occur — and if the ordering is ever bypassed, the client must
    // not print the header twice anyway.
    const workspace = normalizeWorkspace({
        key: 'admin',
        home: '/dashboard',
        navigation: [
            { key: 'users', label: 'nav_users', href: '/admin/users', section: 'admin' },
            { key: 'requests', label: 'nav_requests', href: '/requests' },
            { key: 'audit', label: 'nav_audit', href: '/admin/audit', section: 'admin' },
        ],
        capabilities: {},
        notice: null,
    });

    const groups = groupedNavigation(workspace);
    const sections = groups.map((g) => g.section);

    assertEqual(sections.length, new Set(sections).size, 'a section appeared in more than one group');
    assertEqual(groups.find((g) => g.section === 'admin')?.items.length, 2, 'the admin items did not merge');
});

/* ---- the active entry ------------------------------------------------------ */

/** The admin menu's intake and user entries, as the server sends them. */
const adminMenu = [
    { key: 'dashboard', label: 'nav_dashboard', href: '/dashboard' },
    { key: 'users', label: 'nav_users', href: '/admin/users', section: 'platform' },
    { key: 'intake', label: 'nav_intake', href: '/admin/intake', section: 'intake' },
    { key: 'intake_operators', label: 'nav_intake_operators', href: '/admin/intake/operators', section: 'intake' },
    { key: 'supervisor_identities', label: 'nav_supervisor_identities', href: '/admin/intake/supervisor-identities', section: 'intake' },
    { key: 'senders', label: 'nav_senders', href: '/senders', section: 'intake' },
];

test('a child page lights only itself, never its parent beside it', () => {
    // The defect: «إدارة الاستقبال» and «مشغّلو الاستقبال» both active.
    assertEqual(activeNavigationKey('/admin/intake/operators', adminMenu), 'intake_operators', 'operators');
    assertEqual(activeNavigationKey('/admin/intake/supervisor-identities', adminMenu), 'supervisor_identities', 'supervisors');
    assertEqual(activeNavigationKey('/admin/intake', adminMenu), 'intake', 'the parent itself');
});

test('a page under an entry with no entry of its own lights that entry', () => {
    assertEqual(activeNavigationKey('/admin/users/123', adminMenu), 'users', 'a user detail page');
    assertEqual(activeNavigationKey('/admin/intake/announcements', adminMenu), 'intake', 'an intake page with no menu entry');
    assertEqual(activeNavigationKey('/admin/intake/operators/7', adminMenu), 'intake_operators', 'deeper than the child');
});

test('only whole segments match, and nothing matches a page outside the menu', () => {
    assertEqual(activeNavigationKey('/admin/users-old', adminMenu), null, 'a sibling that merely shares a prefix');
    assertEqual(activeNavigationKey('/sendersx', adminMenu), null, 'a prefix inside one segment');
    assertEqual(activeNavigationKey('/profile/security', adminMenu), null, 'a page with no entry');
});

test('a trailing slash is ignored and a root entry claims only the root', () => {
    assertEqual(activeNavigationKey('/admin/intake/operators/', adminMenu), 'intake_operators', 'trailing slash');
    const withRoot = [{ key: 'home', label: 'nav_home', href: '/' }, ...adminMenu];
    assertEqual(activeNavigationKey('/', withRoot), 'home', 'the root itself');
    assertEqual(activeNavigationKey('/admin/audit', withRoot), null, 'the root is not everybody\'s parent');
});

test('the order the server sends entries in does not change the answer', () => {
    const reversed = [...adminMenu].reverse();
    for (const path of ['/admin/intake/operators', '/admin/intake', '/admin/users/9', '/senders']) {
        assertEqual(activeNavigationKey(path, reversed), activeNavigationKey(path, adminMenu), path);
    }
});

/* ---- report ------------------------------------------------------------------- */

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`workspaceContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`workspaceContract: ${passed} passing, 0 failing`);
