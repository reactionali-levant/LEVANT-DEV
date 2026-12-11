/**
 * Unit tests for the Request Center normalizer.
 *
 * Same harness as the other contract tests — the TypeScript compiler and Node,
 * no test framework introduced. A failing assertion throws, so the process
 * exits non-zero.
 *
 *     npm run test:contract
 *
 * This module decides which buttons appear next to work that changes account
 * state, so the malformed cases are the ones that matter: a payload from an
 * older or newer server, a row with no identifier, a capability that arrived
 * as a truthy string. Every one of them must fail closed.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    activeSupplierHandoff,
    approvalNoticeKey,
    can,
    EMPTY_REQUEST_CENTER,
    hasView,
    normalizeCapabilities,
    normalizeRequestCenter,
    REQUEST_CENTER_MODES,
    rowActivationHold,
    rowCan,
    rowPendingConversion,
    rowPlanChange,
    rowRejectionReason,
    rowRevision,
    rowSelectsPackage,
    rowSupplierHandoffs,
    rowTechnicalAccount,
    normalizeSupplierTask,
    normalizeSupplierTasks,
} from '../../resources/js/api/requestCenterContract.js';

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

/** What the server actually sends a billing user. */
function billingPayload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        mode: 'billing',
        title: 'request_center_title_billing',
        views: [{ key: 'billing', label: 'request_center_view_billing' }],
        filters: { status: ['pending', 'activated', 'failed'] },
        capabilities: { can_view: true, can_complete_activation: true, can_fail_activation: true },
        items: [{
            job_id: 7,
            reference: 'REQ90001',
            type: 'new_activation',
            job_status: 'pending',
            identifier_value: 'ut-9001',
            capabilities: { can_complete_activation: true, can_fail_activation: true },
        }],
        meta: { total: 1, page: 1, last_page: 1, per_page: 25 },
        notice: null,
        ...overrides,
    };
}

/* ---- the happy path ------------------------------------------------------ */

test('a billing payload survives intact', () => {
    const payload = normalizeRequestCenter(billingPayload());

    assertEqual(payload.mode, 'billing', 'mode');
    assertEqual(payload.items.length, 1, 'one row');
    assertEqual(payload.items[0].job_id, 7, 'keyed by job');
    assert(rowCan(payload.items[0], 'can_complete_activation'), 'complete offered');
    assert(rowCan(payload.items[0], 'can_fail_activation'), 'fail offered');
});

test('a supervisor payload keeps its per-row approval capabilities', () => {
    const payload = normalizeRequestCenter({
        mode: 'supervisor',
        title: 'request_center_title_supervisor',
        views: [{ key: 'supervisor', label: 'request_center_view_supervisor' }],
        filters: {},
        capabilities: { can_view: true, can_approve: true, can_reject: true },
        items: [
            { id: 1, reference: 'A', type: 'new_activation', capabilities: { can_approve: true, can_reject: true } },
            { id: 2, reference: 'B', type: 'fault', capabilities: { can_approve: false, can_reject: false } },
        ],
        meta: { total: 2, page: 1, last_page: 1, per_page: 25 },
        notice: null,
    });

    assert(rowCan(payload.items[0], 'can_approve'), 'pending row actionable');
    assert(!rowCan(payload.items[1], 'can_approve'), 'history row not actionable');
});

test('the assigned view is titled الطلبات المسندة إليّ', () => {
    const payload = normalizeRequestCenter({
        mode: 'assigned',
        title: 'request_center_title_assigned',
        views: [{ key: 'assigned', label: 'request_center_view_assigned' }],
        filters: {},
        capabilities: { can_view: true },
        items: [],
        meta: { total: 0, page: 1, last_page: 1, per_page: 25 },
        notice: null,
    });

    // The label is an i18n key; the Arabic lives in the SPA strings, where
    // `request_center_title_assigned` is 'الطلبات المسندة إليّ' — deliberately
    // not 'طلباتي', which is reserved for sender-created requests.
    assertEqual(payload.title, 'request_center_title_assigned', 'assigned title key');
    assertEqual(payload.mode, 'assigned', 'mode');
});

/** What the server actually sends a Sender for «طلباتي» (`RequestCenterController::senderIndex`). */
function senderPayload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        mode: 'sender',
        title: 'request_center_title_sender',
        views: [{ key: 'sender', label: 'request_center_view_sender' }],
        filters: { status: ['pending', 'done', 'not_done'], type: ['fault', 'device_stop'] },
        capabilities: { can_view: true },
        items: [
            {
                id: 41, reference: 'SND00041', type: 'fault', status: 'pending', approval_status: 'not_required',
                stage: 'in_progress', display_status: 'قيد المعالجة', display_status_tone: 'active',
                identifier_type: 'account_number', identifier_value: '1300', rejection_reason: null,
                capabilities: [],
            },
            {
                id: 40, reference: 'SND00040', type: 'device_stop', status: 'not_done', approval_status: 'rejected',
                stage: 'rejected', display_status: 'مرفوض', display_status_tone: 'error',
                identifier_type: 'account_number', identifier_value: '1299', rejection_reason: 'الجهاز ليس ضمن جهتك',
                capabilities: [],
            },
        ],
        meta: { total: 2, page: 1, last_page: 1, per_page: 25 },
        notice: null,
        ...overrides,
    };
}

/*
 * Was: there was no `sender` mode, and nothing said so. The server has answered
 * a Sender with `mode: 'sender'` since «طلباتي» shipped (2026-07-29); the
 * normalizer refused the unknown mode, as it should, and every Sender's page was
 * the empty centre — «لا توجد طلبات مطابقة» over requests that existed.
 */
test('a sender payload survives intact — «طلباتي» shows the requests', () => {
    const payload = normalizeRequestCenter(senderPayload());

    assertEqual(payload.mode, 'sender', 'mode');
    assertEqual(payload.title, 'request_center_title_sender', 'title key');
    assertEqual(payload.views.map((v) => v.key), ['sender'], 'the one view a sender holds');
    assertEqual(payload.items.map((row) => row.reference), ['SND00041', 'SND00040'], 'both rows, in order');
    assertEqual(payload.items[0].display_status, 'قيد المعالجة', 'the server\'s wording survives');
    assertEqual(payload.filters, { status: ['pending', 'done', 'not_done'], type: ['fault', 'device_stop'] }, 'filters');
    assert(can(payload, 'can_view'), 'the page may be viewed');
});

test('a sender row offers no action at all', () => {
    const payload = normalizeRequestCenter(senderPayload());

    for (const row of payload.items) {
        assertEqual(row.capabilities, {}, `row ${row.reference} carries no capability`);
        for (const action of ['can_approve', 'can_reject', 'can_set_status', 'can_hand_off_to_supplier']) {
            assert(!rowCan(row, action), `${action} is not offered to a requester`);
        }
    }
});

test('a rejected row carries its reason; nothing else does', () => {
    const payload = normalizeRequestCenter(senderPayload());

    assertEqual(rowRejectionReason(payload.items[1]), 'الجهاز ليس ضمن جهتك', 'the requester reads why');
    assertEqual(rowRejectionReason(payload.items[0]), null, 'a pending row has no reason');
    // Control: the reason is drawn only on a REJECTED row, whatever text arrives.
    const base = payload.items[1];
    assertEqual(rowRejectionReason({ ...base, approval_status: 'approved' }), null, 'an approved row says no reason');
    assertEqual(rowRejectionReason({ ...base, rejection_reason: '   ' }), null, 'blank is no reason');
    assertEqual(rowRejectionReason({ ...base, rejection_reason: 42 }), null, 'a number is no reason');
    assertEqual(rowRejectionReason({ ...base, rejection_reason: '  ليس ضمن جهتك  ' }), 'ليس ضمن جهتك', 'trimmed');
});

/* ---- the client knows every view the server can send -------------------------- */

/** `RequestCenterService::VIEW_*`, read from the PHP itself. */
function serverViews(): string[] {
    const php = readFileSync(
        resolve(process.cwd(), 'app/Modules/StarlinkIntake/Services/RequestCenter/RequestCenterService.php'),
        'utf8',
    );

    return [...php.matchAll(/public\s+const\s+VIEW_\w+\s*=\s*'([^']+)'\s*;/g)].map((m) => m[1]);
}

test('the client mode list is exactly the server\'s VIEW_* constants', () => {
    // Both directions: a view the server sends that the SPA drops is an empty
    // page (the 2026-07-29 defect); a mode the SPA accepts that no server sends
    // is a projection nobody defined. A regex that matched nothing fails here
    // too — the client list is never empty.
    assertEqual(
        [...REQUEST_CENTER_MODES].sort(),
        serverViews().sort(),
        'the SPA and the server disagree about the views',
    );
});

test('every view the server can send is rendered, not dropped', () => {
    const arabic = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');
    const views = serverViews();
    assert(views.length > 0, 'no VIEW_* constant was read, so the loop below would prove nothing');

    for (const view of views) {
        const payload = normalizeRequestCenter(senderPayload({
            mode: view,
            views: [{ key: view, label: `request_center_view_${view}` }],
        }));
        assertEqual(payload.mode, view, `mode '${view}' fell back to the empty centre`);
        assertEqual(payload.items.length, 2, `mode '${view}' lost its rows`);
        assertEqual(payload.views.map((v) => v.key), [view], `view '${view}' was dropped from the switcher`);
        // The switcher draws `t[view.label] ?? view.label`: a missing string
        // would put the raw key on the tab.
        assert(
            new RegExp(`\\brequest_center_view_${view}\\s*:`).test(arabic),
            `ar.ts has no request_center_view_${view}`,
        );
    }
});

/* ---- failing closed ------------------------------------------------------- */

test('null, a string and an array all yield the empty centre', () => {
    for (const bad of [null, undefined, 'requests', 42, []]) {
        assertEqual(normalizeRequestCenter(bad), EMPTY_REQUEST_CENTER, `refused: ${JSON.stringify(bad)}`);
    }
});

test('an unknown mode yields the empty centre', () => {
    // The page cannot know which projection it is looking at, so it cannot
    // know which actions are safe.
    assertEqual(
        normalizeRequestCenter(billingPayload({ mode: 'god_mode' })),
        EMPTY_REQUEST_CENTER,
        'unknown mode',
    );
});

test('a missing mode yields the empty centre', () => {
    const payload = billingPayload();
    delete payload.mode;
    assertEqual(normalizeRequestCenter(payload), EMPTY_REQUEST_CENTER, 'absent');
});

test('the empty centre offers nothing at all', () => {
    assertEqual(EMPTY_REQUEST_CENTER.items, [], 'no rows');
    assertEqual(EMPTY_REQUEST_CENTER.views, [], 'no views');
    assertEqual(EMPTY_REQUEST_CENTER.capabilities, {}, 'no capabilities');
    assert(!can(EMPTY_REQUEST_CENTER, 'can_complete_activation'), 'nothing actionable');
});

test('items sent as an object rather than a list become no rows', () => {
    const payload = normalizeRequestCenter(billingPayload({ items: { 0: { job_id: 1 } } }));
    assertEqual(payload.items, [], 'not a list');
});

test('a row with no identifier is dropped', () => {
    const payload = normalizeRequestCenter(billingPayload({
        items: [
            { type: 'new_activation', capabilities: {} },
            { job_id: 9, type: 'new_activation', capabilities: {} },
        ],
    }));

    assertEqual(payload.items.map((r) => r.job_id), [9], 'only the addressable row');
});

test('a row with no type is dropped', () => {
    const payload = normalizeRequestCenter(billingPayload({
        items: [{ job_id: 9, capabilities: {} }, { id: 4, type: 'fault', capabilities: {} }],
    }));

    assertEqual(payload.items.map((r) => r.id), [4], 'only the typed row');
});

test('malformed rows do not take the readable ones with them', () => {
    const payload = normalizeRequestCenter(billingPayload({
        items: [null, 'row', { job_id: 3, type: 'new_activation', capabilities: {} }, 42],
    }));

    assertEqual(payload.items.length, 1, 'the survivor');
});

/* ---- capabilities ---------------------------------------------------------- */

test('non-boolean capabilities are discarded, not coerced', () => {
    // 'yes' and 1 are truthy in JavaScript and are not permission to activate
    // somebody's account.
    const caps = normalizeCapabilities({ can_complete_activation: 'yes', can_fail_activation: 1, can_view: true });

    assertEqual(caps, { can_view: true }, 'booleans only');
});

test('a row capability is false unless it arrived as exactly true', () => {
    const payload = normalizeRequestCenter(billingPayload({
        items: [{
            job_id: 7, type: 'new_activation',
            capabilities: { can_complete_activation: 'true', can_fail_activation: false },
        }],
    }));

    assert(!rowCan(payload.items[0], 'can_complete_activation'), 'string is not true');
    assert(!rowCan(payload.items[0], 'can_fail_activation'), 'false is false');
    assert(!rowCan(payload.items[0], 'can_invent_things'), 'absent is false');
    assert(!rowCan(null, 'can_complete_activation'), 'no row grants nothing');
});

test('capabilities sent as a list are treated as none', () => {
    const payload = normalizeRequestCenter(billingPayload({ capabilities: ['can_view'] }));
    assertEqual(payload.capabilities, {}, 'not a map');
});

/* ---- views and filters ------------------------------------------------------ */

test('an unknown view key is dropped without losing the known ones', () => {
    const payload = normalizeRequestCenter(billingPayload({
        views: [
            { key: 'billing', label: 'request_center_view_billing' },
            { key: 'god_mode', label: 'x' },
            { key: 'assigned', label: 'request_center_view_assigned' },
        ],
    }));

    assertEqual(payload.views.map((v) => v.key), ['billing', 'assigned'], 'known views only');
    assert(hasView(payload, 'assigned'), 'offered');
    assert(!hasView(payload, 'god_mode'), 'not offered');
    assert(!hasView(null, 'billing'), 'no payload offers nothing');
});

test('a view with no label is dropped', () => {
    const payload = normalizeRequestCenter(billingPayload({ views: [{ key: 'billing' }] }));
    assertEqual(payload.views, [], 'unlabelled');
});

test('filters keep only string choices', () => {
    const payload = normalizeRequestCenter(billingPayload({
        filters: { status: ['pending', 42, null, 'failed'], broken: 'not-a-list', empty: [] },
    }));

    assertEqual(payload.filters, { status: ['pending', 'failed'] }, 'usable choices only');
});

test('malformed meta falls back rather than producing NaN pagination', () => {
    const payload = normalizeRequestCenter(billingPayload({ meta: { total: 'many', page: -3 } }));

    assertEqual(payload.meta, { total: 0, page: 1, last_page: 1, per_page: 25 }, 'safe defaults');
});

/* ---- what each role is offered ------------------------------------------------ */

test('billing receives only billing actions', () => {
    const payload = normalizeRequestCenter(billingPayload());

    for (const supervisorAction of ['can_approve', 'can_reject', 'can_set_status']) {
        assert(!rowCan(payload.items[0], supervisorAction), `${supervisorAction} absent`);
    }
});

test('a sender-shaped denial leaves no operational view', () => {
    // The API answers 403 for somebody with no part in requests; if a payload
    // ever arrived anyway, it must still offer nothing.
    const payload = normalizeRequestCenter({ mode: 'minimal', items: [], views: [] });

    assertEqual(payload, EMPTY_REQUEST_CENTER, 'no view');
    assert(!can(payload, 'can_view'), 'nothing to view');
});

/* ---- the revision a decision is bound to ---------------------------------------- */

test('a supervisor row carries the revision its decision is bound to', () => {
    const payload = normalizeRequestCenter({
        mode: 'supervisor',
        items: [{ id: 7, type: 'device_stop', command_revision: 2, capabilities: { can_approve: true } }],
        views: [],
    });

    assertEqual(rowRevision(payload.items[0]), 2, 'the revision survives normalisation');
});

test('a missing or malformed revision offers no decision rather than a guessed one', () => {
    for (const revision of [undefined, null, '1', -1, 1.5]) {
        const payload = normalizeRequestCenter({
            mode: 'supervisor',
            items: [{ id: 7, type: 'device_stop', command_revision: revision, capabilities: { can_approve: true } }],
            views: [],
        });

        assertEqual(rowRevision(payload.items[0]), null, `revision ${String(revision)} is not trusted`);
    }
});

/* ---- a New Activation is approved by choosing its package ------------------------- */

test('a row that says its approval selects a package asks for one', () => {
    const payload = normalizeRequestCenter({
        mode: 'supervisor',
        items: [{ id: 9, type: 'new_activation', approval_selects_package: true, command_revision: 0, capabilities: {} }],
        views: [],
    });

    assert(rowSelectsPackage(payload.items[0]), 'package prompt expected');
});

test('only an explicit true asks for a package', () => {
    for (const flag of [undefined, null, false, 'true', 1]) {
        const payload = normalizeRequestCenter({
            mode: 'supervisor',
            items: [{ id: 9, type: 'device_stop', approval_selects_package: flag, capabilities: {} }],
            views: [],
        });

        assert(!rowSelectsPackage(payload.items[0]), `flag ${String(flag)} must not ask for a package`);
    }
});

/* ---- an Operator's type change awaiting its Supervisor ------------------------------ */

test('a row carrying a pending conversion reads as one — from, to, why, by whom', () => {
    const payload = normalizeRequestCenter({
        mode: 'supervisor',
        items: [{
            id: 9, type: 'device_temporary_stop', command_revision: 1, capabilities: {},
            pending_conversion: { from: 'device_stop', to: 'device_temporary_stop', reason: 'مؤقت فقط', converted_by: 'مشغل' },
        }],
        views: [],
    });

    const conversion = rowPendingConversion(payload.items[0]);
    assert(conversion !== null, 'conversion expected');
    assert(conversion?.from === 'device_stop' && conversion?.to === 'device_temporary_stop', 'from and to');
    assert(conversion?.reason === 'مؤقت فقط' && conversion?.convertedBy === 'مشغل', 'reason and converter');
});

test('a missing or malformed conversion is an ordinary approval', () => {
    for (const raw of [undefined, null, 'x', [], { from: 'fault' }, { from: 'fault', to: 'device_stop', reason: 7 }]) {
        const payload = normalizeRequestCenter({
            mode: 'supervisor',
            items: [{ id: 9, type: 'device_stop', capabilities: {}, pending_conversion: raw }],
            views: [],
        });

        assert(rowPendingConversion(payload.items[0]) === null, `${JSON.stringify(raw)} read as a conversion`);
    }
});

/* ---- plan change ---------------------------------------------------------------- */

test('a plan change row carries the server\'s pair, in raw canonical values', () => {
    const payload = normalizeRequestCenter({
        mode: 'supervisor',
        items: [{ id: 4, type: 'plan_change', capabilities: {}, plan_change: { current_package: '100gb', target_package: 'unlimited' } }],
        views: [],
    });

    const change = rowPlanChange(payload.items[0]);
    assert(change?.current === '100gb' && change?.target === 'unlimited', 'the pair');
});

test('anything that is not one of the two moves draws no pair', () => {
    for (const raw of [
        undefined, null, 'unlimited', [],
        { current_package: '100gb' },
        { current_package: '100gb', target_package: '100gb' },
        { current_package: '100gb', target_package: 'cy-consumer-subscription-roam-unlimited' },
        { current_package: 65, target_package: 130 },
    ]) {
        const payload = normalizeRequestCenter({
            mode: 'assigned',
            items: [{ id: 4, type: 'plan_change', capabilities: {}, plan_change: raw }],
            views: [],
        });

        assert(rowPlanChange(payload.items[0]) === null, `${JSON.stringify(raw)} read as a plan change`);
    }
});

/* ---- activation hold ------------------------------------------------------------ */

test('a held attempt reads as a hold, with its account where the row carries one', () => {
    const operator = normalizeRequestCenter({
        mode: 'assigned',
        items: [{ id: 3, type: 'new_activation', capabilities: {}, activation_hold: { code: 'email_used_known_serial', reason_code: 'email_used', account_number: '770' } }],
        views: [],
    });
    const hold = rowActivationHold(operator.items[0]);
    assert(hold !== null && hold.accountNumber === '770', `operator hold: ${JSON.stringify(hold)}`);

    const billing = normalizeRequestCenter({
        mode: 'billing',
        items: [{ job_id: 4, type: 'new_activation', capabilities: {}, hold_code: 'email_used_known_serial' }],
        views: [],
    });
    const billingHold = rowActivationHold(billing.items[0]);
    assert(billingHold !== null && billingHold.accountNumber === null, `billing hold: ${JSON.stringify(billingHold)}`);
});

test('no hold, or an unknown code, reads as no hold', () => {
    for (const row of [
        { id: 5, type: 'new_activation', capabilities: {} },
        { id: 6, type: 'new_activation', capabilities: {}, activation_hold: null },
        { id: 7, type: 'new_activation', capabilities: {}, activation_hold: { code: 'something_else' } },
        { id: 8, type: 'new_activation', capabilities: {}, activation_hold: 'email_used_known_serial' },
        { job_id: 9, type: 'new_activation', capabilities: {}, hold_code: null },
    ]) {
        const payload = normalizeRequestCenter({ mode: 'assigned', items: [row], views: [] });
        assert(rowActivationHold(payload.items[0]) === null, `${JSON.stringify(row)} read as a hold`);
    }
});

/* ---- report -------------------------------------------------------------------- */

// -- «إحالة للمورد» -------------------------------------------------------------------

function handoffRow(handoffs: unknown): Parameters<typeof rowSupplierHandoffs>[0] {
    return { id: 1, job_id: null, reference: 'R1', type: 'device_stop', capabilities: {}, supplier_handoffs: handoffs };
}

test('an operator row reads its handoffs, newest first, and the active one', () => {
    const row = handoffRow([
        { id: 2, status: 'active', reason_code: 'other', reason_text: 'لا يظهر', outcome_note: null, requested_by: 'سامي', requested_at: '2026-09-30T10:00:00+00:00', decided_by: null, decided_at: null, supplier_delivery: 'sent' },
        { id: 1, status: 'unresolved', reason_code: 'payment_due', reason_text: null, outcome_note: 'غير موجود', requested_by: 'سامي', requested_at: '2026-09-29T10:00:00+00:00', decided_by: 'المورد', decided_at: '2026-09-29T11:00:00+00:00', supplier_delivery: 'sent' },
    ]);
    const handoffs = rowSupplierHandoffs(row);
    assertEqual(handoffs.map((h) => h.id), [2, 1], 'both, in order');
    assertEqual(activeSupplierHandoff(row)?.reasonText, 'لا يظهر', 'the active one');
    assertEqual(handoffs[1].outcomeNote, 'غير موجود', 'the supplier note');
});

test('a withdrawn handoff is history, never the active one', () => {
    const row = handoffRow([{ id: 3, status: 'cancelled', reason_code: 'payment_due', decided_by: 'سامي', decided_at: '2026-09-30T11:00:00+00:00' }]);
    assertEqual(rowSupplierHandoffs(row).map((h) => [h.status, h.decidedBy]), [['cancelled', 'سامي']], 'kept, with who withdrew it');
    assertEqual(activeSupplierHandoff(row), null, 'nothing waiting on the supplier');
});

test('anything malformed or unknown is no handoff at all', () => {
    assertEqual(rowSupplierHandoffs(handoffRow(undefined)), [], 'a row that carries none');
    assertEqual(rowSupplierHandoffs(handoffRow('nope')), [], 'not a list');
    assertEqual(rowSupplierHandoffs(handoffRow([{ id: 1, status: 'expired', reason_code: 'payment_due' }])), [], 'an unknown status');
    assertEqual(rowSupplierHandoffs(handoffRow([{ id: 1, status: 'active', reason_code: 'bribe' }])), [], 'an unknown reason');
    assertEqual(rowSupplierHandoffs(handoffRow([{ id: '1', status: 'active', reason_code: 'other' }])), [], 'a string id');
    assertEqual(activeSupplierHandoff(handoffRow([{ id: 1, status: 'resolved', reason_code: 'payment_due' }])), null, 'nothing waiting');
});

test('a «✅» says whether it finished the request, and an unknown outcome says nothing', () => {
    const outcome = (value: unknown) => rowSupplierHandoffs(handoffRow([{ id: 1, status: 'resolved', reason_code: 'payment_due', completion_outcome: value }]))[0].completionOutcome;
    assertEqual(outcome('request_completed'), 'request_completed', 'finished by the answer');
    assertEqual(outcome('account_not_matched'), 'account_not_matched', 'handed back, and why');
    assertEqual(outcome(null), null, 'an answer from before the rule');
    assertEqual(outcome('paid_and_done'), null, 'an outcome this client does not know is none');
    assertEqual(outcome(undefined), null, 'absent');
});

// -- «طلبات المورد» -----------------------------------------------------------------------

test('a supplier task page reads its tasks and whether a new one can be sent', () => {
    const page = normalizeSupplierTasks({
        items: [
            { id: '01J9', type: 'payment', status: 'open', account_number: '271', note: 'عاجل', outcome_note: null, requested_by: 'سامي', requested_at: '2026-10-04T10:00:00+00:00', decided_by: null, decided_at: null, supplier_delivery: 'sent' },
            { id: '01J8', type: 'add_card', status: 'not_done', account_number: 'M204', note: null, outcome_note: 'لا توجد بطاقة', requested_by: 'سامي', requested_at: '2026-10-03T10:00:00+00:00', decided_by: 'المورد', decided_at: '2026-10-03T11:00:00+00:00', supplier_delivery: 'sent' },
        ],
        meta: { page: 1, per_page: 25, total: 2, last_page: 1 },
        capabilities: { can_create: true },
    });
    assertEqual(page.items.map((t) => [t.type, t.status, t.accountNumber]), [['payment', 'open', '271'], ['add_card', 'not_done', 'M204']], 'both, in order');
    assertEqual(page.items[1].outcomeNote, 'لا توجد بطاقة', 'the supplier reason');
    assertEqual(page.canCreate, true, 'a supplier group is configured');
});

test('anything malformed is no supplier task, and no capability is assumed', () => {
    assertEqual(normalizeSupplierTask({ id: 1, type: 'payment', status: 'open', account_number: '271' }), null, 'a numeric id');
    assertEqual(normalizeSupplierTask({ id: 'x', type: 'refund', status: 'open', account_number: '271' }), null, 'an unknown type');
    // Was `cancelled`, which became a real status — «سحب الطلب» — the day this
    // fixture was written (be570be4); the assertion then failed and, because the
    // suites were chained with &&, hid every suite after it. An unknown word is
    // what this line means.
    assertEqual(normalizeSupplierTask({ id: 'x', type: 'payment', status: 'expired', account_number: '271' }), null, 'an unknown status');
    assertEqual(normalizeSupplierTask({ id: 'x', type: 'payment', status: 'open' }), null, 'no account');
    assertEqual(normalizeSupplierTasks(null).items, [], 'no payload');
    assertEqual(normalizeSupplierTasks({ items: 'nope', capabilities: { can_create: 'yes' } }).canCreate, false, 'only a literal true allows');
});

test('a withdrawn task is kept, attributed to who withdrew it, and never withdrawable again', () => {
    const task = normalizeSupplierTask({
        id: '01JA', type: 'add_card', status: 'cancelled', account_number: 'M204', note: null, outcome_note: null,
        requested_by: 'سامي', requested_at: '2026-10-04T10:00:00+00:00',
        decided_by: 'ليلى', decided_at: '2026-10-04T12:00:00+00:00', supplier_delivery: 'sent',
        // A stale or forged hint: a withdrawn task has nothing left to withdraw.
        can_withdraw: true,
    });

    assert(task !== null, 'a withdrawn task was dropped from the list');
    assertEqual(task?.status, 'cancelled', 'status');
    assertEqual(task?.decidedBy, 'ليلى', 'who withdrew it');
    assertEqual(task?.decidedAt, '2026-10-04T12:00:00+00:00', 'when');
    assertEqual(task?.canWithdraw, false, '«سحب الطلب» offered on a task already withdrawn');

    // Control: an OPEN task with the same hint is withdrawable, so the false
    // above is the status rule and not a blanket refusal.
    const open = normalizeSupplierTask({ id: '01JB', type: 'payment', status: 'open', account_number: '271', can_withdraw: true });
    assertEqual(open?.canWithdraw, true, 'an open task may be withdrawn');
});

test('an approval is told in an activation\'s words only for a New Activation (FE-11)', () => {
    for (const type of ['device_stop', 'stopped_device_reactivation', 'plan_change', 'fault']) {
        if (approvalNoticeKey('approved', type) !== 'request_center_approved') throw new Error(`${type} approved as an activation`);
    }
    if (approvalNoticeKey('approved', 'new_activation') !== null) throw new Error('a New Activation lost its own notice');
    if (approvalNoticeKey('conversion_rejected', 'plan_change') !== null) throw new Error('a rejected conversion was called approved');
    if (approvalNoticeKey('no_stock', 'new_activation') !== null) throw new Error('a refusal was called approved');
});

test('every request type the filter can offer has an Arabic label (FE-12)', () => {
    const strings = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');
    const types = ['new_activation', 'fault', 'password_change', 'device_stop', 'device_temporary_stop', 'stopped_device_reactivation', 'plan_change', 'technical_account_addition'];
    const missing = types.filter((type) => !new RegExp(`^\\s*request_center_value_${type}:`, 'm').test(strings));
    if (missing.length > 0) throw new Error(`shown as their English key: ${missing.join(', ')}`);
});

test('the supplier tasks panel keeps a withdraw refusal on screen and says who withdrew a task (FE-13)', () => {
    // A component, so its source is what can be read: the refusal used to be
    // set and then cleared by the reload, and a withdrawn task named nobody.
    const panel = readFileSync(resolve(process.cwd(), 'resources/js/components/SupplierTasksPanel.tsx'), 'utf8');
    const body = panel.slice(panel.indexOf('async function withdraw('), panel.indexOf('const ready ='));
    const reload = body.lastIndexOf('await load(page.page);');
    const told = body.lastIndexOf('setError(refusal);');
    if (reload < 0 || told < 0 || told < reload) throw new Error('the refusal is set before the reload that clears it');
    if (!panel.includes('ar.supplier_task_withdrawn_by(task.decidedBy)')) throw new Error('a withdrawn task does not say who withdrew it');
});

// -- «إضافة حساب تقني» (2026-10-22) ------------------------------------------------------

test('a technical account row reads its two answers, the number as typed', () => {
    const payload = normalizeRequestCenter({
        mode: 'assigned',
        views: [],
        items: [{ id: 21, type: 'technical_account_addition', capabilities: {}, technical_account: { technical_email: 'tech@example.test', technical_number: '007700' } }],
    });
    assertEqual(rowTechnicalAccount(payload.items[0]), { email: 'tech@example.test', number: '007700' }, 'both answers, leading zeros kept');
});

test('anything else draws no technical answers', () => {
    for (const raw of [undefined, null, 'tech@example.test', [], { technical_email: 'tech@example.test' }, { technical_email: 'tech@example.test', technical_number: 7700 }, { technical_email: ' ', technical_number: '1' }]) {
        const payload = normalizeRequestCenter({ mode: 'assigned', views: [], items: [{ id: 22, type: 'technical_account_addition', capabilities: {}, technical_account: raw }] });
        assert(rowTechnicalAccount(payload.items[0]) === null, `${JSON.stringify(raw)} read as technical answers`);
    }
});

// -- «📌 حجز الطلب» (2026-10-22) ------------------------------------------------------------

test('an unclaimed assigned row offers the claim and nothing that works it', () => {
    const payload = normalizeRequestCenter({
        mode: 'assigned',
        views: [],
        items: [
            { id: 11, reference: 'CLM1', type: 'fault', capabilities: { can_claim: true, can_set_status: false, can_add_note: false, can_hand_off_to_supplier: false, can_withdraw_supplier_handoff: false } },
            { id: 12, reference: 'CLM2', type: 'fault', capabilities: { can_claim: false, can_set_status: true, can_add_note: true } },
        ],
    });

    assert(rowCan(payload.items[0], 'can_claim'), 'the unclaimed row is claimable');
    for (const action of ['can_set_status', 'can_add_note', 'can_hand_off_to_supplier']) {
        assert(!rowCan(payload.items[0], action), `${action} before the claim`);
    }
    // Control: the Operator's own row works and is not claimed again.
    assert(!rowCan(payload.items[1], 'can_claim'), 'an owned row offered the claim');
    assert(rowCan(payload.items[1], 'can_set_status'), 'an owned row lost its work');
});

test('a claim capability that is not a real boolean offers nothing', () => {
    for (const value of ['true', 1, null, undefined, {}]) {
        const payload = normalizeRequestCenter({ mode: 'assigned', views: [], items: [{ id: 13, type: 'fault', capabilities: { can_claim: value } }] });
        assert(!rowCan(payload.items[0], 'can_claim'), `${JSON.stringify(value)} read as permission to claim`);
    }
});

test('the claim button is drawn only from can_claim, and both refusals are worded', () => {
    const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/RequestCenterPage.tsx'), 'utf8');
    if (!/rowCan\(row, 'can_claim'\) && \(\s*<button[^>]*onClick=\{onClaim\}/.test(page)) {
        throw new Error('the claim button is not behind can_claim');
    }
    const errors = readFileSync(resolve(process.cwd(), 'resources/js/api/errors.ts'), 'utf8');
    const controller = readFileSync(resolve(process.cwd(), 'app/Modules/StarlinkIntake/Http/Controllers/RequestCenterController.php'), 'utf8');
    for (const code of ['request_already_claimed', 'request_not_claimable']) {
        if (!new RegExp(`^\\s*'${code}' => 409,`, 'm').test(controller)) throw new Error(`the server does not answer ${code} with 409`);
        if (!new RegExp(`^\\s*${code}: '[^']*[\\u0600-\\u06FF]`, 'm').test(errors)) throw new Error(`${code} is not worded in Arabic`);
    }
});

test('commercial plan IDs and frozen labels render 100 to 200 without a package toggle', () => {
    const value = { current_plan_id: 1, target_plan_id: 3, current_plan_name: 'باقة 100', target_plan_name: 'باقة 200' };
    const row = { id: 1, job_id: null, reference: 'DYN1', type: 'plan_change', capabilities: {}, plan_change: value };
    assertEqual(rowPlanChange(row), { current: null, target: null, currentPlanId: 1, targetPlanId: 3, currentLabel: 'باقة 100', targetLabel: 'باقة 200' }, 'commercial identity');
    assertEqual(rowPlanChange({ ...row, plan_change: { ...value, target_plan_id: 1 } }), null, 'same plan is not a change');
    assertEqual(rowPlanChange({ ...row, plan_change: { ...value, target_plan_name: '' } }), null, 'missing label');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`requestCenterContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`requestCenterContract: ${passed} passing, 0 failing`);
