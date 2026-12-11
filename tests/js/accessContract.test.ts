/*
 * The access page's rules, and the absence of the old hard-coded role lists.
 *
 * Each rule here restates a server refusal so the page never offers an action
 * that would be refused: «فردي فقط» can never be ticked on a role, billing is
 * an allow-list, a deactivated or intake role is never offered as a new
 * assignment, and restricted-with-no-grants is described as NOTHING.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

import {
    assignableRoleOptions,
    canTickInRole,
    extensionWiderThanScope,
    isException,
    overrideStatesFor,
    scopeSourceKind,
    summariseScope,
    surfaceReach,
    togglePermission,
    type AccessRole,
    type AccessSurface,
    type CatalogPermission,
} from '../../resources/js/api/accessContract.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

function permission(key: string, explicitOnly = false, billingAllowed = false): CatalogPermission {
    return { key, label: key, description: '', explicit_only: explicitOnly, billing_allowed: billingAllowed };
}

function role(key: string, overrides: Partial<AccessRole> = {}): AccessRole {
    return {
        key, name: `دور ${key}`, description: null, is_system: false, is_active: true, is_assignment_role: false,
        version: 1, account_scope_default: 'restricted', permissions: [], permissions_count: 0,
        users_count: 0, active_users_count: 0, pending_invites_count: 0, ...overrides,
    };
}

/* ---- the central summary --------------------------------------------------------- */

const surface = (key: AccessSurface['key'], allowed: boolean, accounts: AccessSurface['accounts']): AccessSurface =>
    ({ key, permission: null, allowed, accounts });

check('only a per-person answer counts as an exception', () => {
    assert.equal(isException({ override: 'inherit' }), false);
    assert.equal(isException({ override: 'allow' }), true);
    assert.equal(isException({ override: 'deny' }), true);
});

check('reach follows the server, and a refused channel reaches nothing', () => {
    assert.equal(surfaceReach(surface('extension_operations', true, 'all')), 'all');
    assert.equal(surfaceReach(surface('website_accounts', true, 'generic_scope')), 'scope');
    assert.equal(surfaceReach(surface('intake_bot', true, 'intake_identity')), 'intake');
    // A stale `accounts` beside `allowed: false` never reads as reach.
    assert.equal(surfaceReach(surface('extension_operations', false, 'all')), 'none');
});

check('the scope source names the dedicated identity that owns it', () => {
    assert.equal(scopeSourceKind('role', 'employee'), 'role');
    assert.equal(scopeSourceKind('user', 'employee'), 'user');
    assert.equal(scopeSourceKind('assignment', 'sender'), 'sender_assignment');
    assert.equal(scopeSourceKind('assignment', 'classification_supervisor'), 'supervisor_assignment');
});

check('the Extension note appears exactly when it reaches more than the website', () => {
    const allowed = [surface('extension_operations', true, 'all')];
    const scope = (mode: 'all' | 'restricted' | 'assignment') => ({
        mode, source: 'role' as const, role_default: 'all' as const, setting: null, locked_by_assignment: false,
        grants: { classification: 0, entity: 0, distribution_place: 0, account: 0 },
    });
    assert.equal(extensionWiderThanScope({ surfaces: allowed, scope: scope('restricted') }), true);
    assert.equal(extensionWiderThanScope({ surfaces: allowed, scope: scope('assignment') }), true);
    assert.equal(extensionWiderThanScope({ surfaces: allowed, scope: null }), true);
    assert.equal(extensionWiderThanScope({ surfaces: allowed, scope: scope('all') }), false);
    assert.equal(extensionWiderThanScope({ surfaces: [surface('extension_operations', false, 'none')], scope: scope('restricted') }), false);
});

/* ---- the role editor ---------------------------------------------------------- */

check('an explicit-only permission can never be ticked, on any role', () => {
    for (const key of ['admin', 'employee', 'custom_team', 'billing']) {
        assert.equal(canTickInRole(permission('starlink-accounts.export', true, true), key), false, key);
    }
});

check('billing is an allow-list; other roles are not', () => {
    assert.equal(canTickInRole(permission('starlink-accounts.view', false, false), 'billing'), false);
    assert.equal(canTickInRole(permission('starlink-intake.activations.view', false, true), 'billing'), true);
    assert.equal(canTickInRole(permission('starlink-accounts.view', false, false), 'employee'), true);
});

check('toggling returns a new sorted set and never mutates', () => {
    const before = ['b', 'a'];
    const after = togglePermission(before, 'c');
    assert.deepEqual(after, ['a', 'b', 'c']);
    assert.deepEqual(before, ['b', 'a']);
    assert.deepEqual(togglePermission(after, 'b'), ['a', 'c']);
});

/* ---- person-level controls ------------------------------------------------------- */

check('an explicit-only key has no deny state', () => {
    assert.deepEqual(overrideStatesFor({ explicit_only: true }), ['inherit', 'allow']);
    assert.deepEqual(overrideStatesFor({ explicit_only: false }), ['inherit', 'allow', 'deny']);
});

check('role options: active, non-intake roles; the current one always shown', () => {
    const roles = [
        role('admin', { is_system: true }),
        role('sender', { is_system: true, is_assignment_role: true }),
        role('seasonal', { is_active: false }),
        role('field_team'),
    ];
    assert.deepEqual(assignableRoleOptions(roles).map((o) => o.value), ['admin', 'field_team']);

    const withCurrent = assignableRoleOptions(roles, 'seasonal');
    const current = withCurrent.find((o) => o.value === 'seasonal');
    assert.ok(current, 'the current role vanished from the control');
    assert.equal(current.disabled, true, 'a deactivated role was offered as a choice');
});

/* ---- scope ---------------------------------------------------------------------- */

check('restricted with no grants is nothing, never everything', () => {
    assert.deepEqual(summariseScope({ effective_mode: 'restricted', grants: [] }), { kind: 'nothing' });
    assert.deepEqual(summariseScope({ effective_mode: 'all', grants: [] }), { kind: 'all' });
    assert.deepEqual(summariseScope({ effective_mode: 'assignment', grants: [] }), { kind: 'assignment' });
    const grants = [{ level: 'account' as const, id: 1, label: '201', sublabel: null }];
    assert.deepEqual(summariseScope({ effective_mode: 'restricted', grants }), { kind: 'grants', count: 1 });
});

/* ---- the pages ------------------------------------------------------------------ */

const usersPage = readFileSync('resources/js/pages/AdminUsersPage.tsx', 'utf8');
const detailPage = readFileSync('resources/js/pages/AdminUserDetailPage.tsx', 'utf8');
const rolesPanel = readFileSync('resources/js/components/access/AccessRolesPanel.tsx', 'utf8');
const client = readFileSync('resources/js/api/client.ts', 'utf8');

check('the user screens no longer carry a hard-coded role list', () => {
    const literal = /\{\s*value:\s*'(employee|billing|finance|admin)'/;
    assert.ok(literal.test("{ value: 'employee', label: x }"), 'control: the pattern catches the old shape');
    assert.ok(!literal.test(usersPage), 'AdminUsersPage still lists roles by hand');
    assert.ok(!literal.test(detailPage), 'AdminUserDetailPage still lists roles by hand');
    assert.ok(usersPage.includes('useRoleOptions('));
    assert.ok(detailPage.includes('useRoleOptions('));
    assert.ok(!client.includes('ASSIGNABLE_ROLES'), 'the constant came back');
});

check('the role editor asks canTickInRole before offering a checkbox', () => {
    assert.ok(rolesPanel.includes('canTickInRole(permission, selected.key)'));
    assert.ok(/disabled=\{!canManage \|\| !tickable\}/.test(rolesPanel));
});

const summaryCard = readFileSync('resources/js/components/access/AccessSummaryCard.tsx', 'utf8');
const usersPanel = readFileSync('resources/js/components/access/AccessUsersPanel.tsx', 'utf8');

check('the summary card renders the server\'s reach and never works one out', () => {
    assert.ok(summaryCard.includes('surfaceReach(surface)'));
    assert.ok(summaryCard.includes('extensionWiderThanScope(summary)'));
    // No precedence and no scope arithmetic on the page: the Extension line
    // must come from the server, never from the website scope's mode.
    assert.ok(!summaryCard.includes('.mode'), 'the card reads the scope mode');
    assert.ok(!summaryCard.includes('.source'), 'the card reads a permission source');
    assert.ok(!summaryCard.includes('starlink-operations.use'), 'the card decides the Extension from a permission key');
});

check('the users panel shows the summary and filters exceptions with the shared rule', () => {
    assert.ok(usersPanel.includes('<AccessSummaryCard access={access} />'));
    assert.ok(usersPanel.includes('isException(effective)'));
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('accessContract: ok');
