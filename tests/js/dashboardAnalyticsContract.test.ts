/**
 * The operations dashboard's client contract.
 *
 * Two promises are tested here. The payload is read defensively — a section is
 * rendered only if the server sent it, a malformed number is "unknown" and
 * never a fabricated zero — and the chart palette's mirrored brand tokens are
 * the ones `app.css` actually declares.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    OPERATION_TYPES,
    arabicPluralForm,
    count,
    dashboardExportUrl,
    durationParts,
    hasActivity,
    moneyToNumber,
    isOperationType,
    normalizeDashboardAnalytics,
    normalizeOperationDrilldown,
    operationDrilldownExportUrl,
    operationDrilldownPath,
    operationTrend,
    shareOf,
    statusSlices,
} from '../../resources/js/api/dashboardAnalyticsContract.js';
import { CATEGORICAL, OPERATION_COLORS, TOKENS } from '../../resources/js/components/dashboard/chartTheme.js';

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
    if (!condition) throw new Error(message);
}

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
}

const PERIOD = { key: 'this_month', start: '2026-09-01T00:00:00+00:00', end: '2026-09-20T12:00:00+00:00', timezone: 'UTC', days: 20 };

function point(date: string, overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return { date, new_activation: 0, device_stop: 0, device_temporary_stop: 0, stopped_device_reactivation: 0, fault: 0, password_change: 0, plan_change: 0, technical_account_addition: 0, not_done: 0, ...overrides };
}

function payload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        generated_at: '2026-09-20T12:00:00+00:00',
        period: PERIOD,
        scope: { kind: 'classification', classifications: [{ id: 3, name: 'شركة الشام' }] },
        sections: ['inventory', 'operations'],
        inventory: {
            total: 0, active_now: 0, suspended_now: 0, ready_now: 0, not_yet_activated_now: 0,
            by_service_status: [{ status: 'فعال', kind: 'canonical', count: 0 }],
            by_device_type: { standard: 0, mini: 0, unknown: 0 },
            by_package: { '100gb': 0, unlimited: 0, unknown: 0 },
        },
        operations: {
            types: [...OPERATION_TYPES],
            operations: Object.fromEntries(OPERATION_TYPES.map((t) => [t, { count: 0, devices: 0 }])),
            total: 0,
            trend: [point('2026-09-01'), point('2026-09-02')],
        },
        ...overrides,
    };
}

// ---- sections come from the server, never from a guess -------------------------

test('a listed and well-formed section is kept; the period is carried whole', () => {
    const data = normalizeDashboardAnalytics(payload());
    assert(data !== null, 'a valid payload was refused');
    assertEqual(data?.sections, ['inventory', 'operations'], 'the sections');
    assertEqual(data?.period.key, 'this_month', 'the period key');
    assertEqual(data?.period.timezone, 'UTC', 'the timezone the server used');
    assertEqual(data?.scope.classifications, [{ id: 3, name: 'شركة الشام' }], 'the scope names');
});

test('a section the server did not list is not rendered even when an object is present', () => {
    const data = normalizeDashboardAnalytics(payload({ sections: ['inventory'], health: { classifications_active: 4 } }));
    assertEqual(data?.sections, ['inventory'], 'only the listed section');
    assert(data?.operations === undefined, 'an unlisted section was kept');
    assert(data?.health === undefined, 'an unlisted health section was kept');
});

test('a listed section that is not an object is dropped, and the rest still render', () => {
    const data = normalizeDashboardAnalytics(payload({ sections: ['inventory', 'operations', 'finance'], finance: 'nope' }));
    assertEqual(data?.sections, ['inventory', 'operations'], 'the malformed section was dropped alone');
});

test('nothing about a role decides a section — a role field is ignored', () => {
    const data = normalizeDashboardAnalytics(payload({ sections: [], role: 'admin', is_admin: true }));
    assertEqual(data?.sections, [], 'no section may be inferred from a role');
});

test('an unreadable or unknown period refuses the payload', () => {
    assert(normalizeDashboardAnalytics(payload({ period: null })) === null, 'a missing period was accepted');
    assert(normalizeDashboardAnalytics(payload({ period: { ...PERIOD, key: 'forever' } })) === null, 'an unknown period key was accepted');
    assert(normalizeDashboardAnalytics(payload({ period: { ...PERIOD, days: -1 } })) === null, 'a negative day count was accepted');
    assert(normalizeDashboardAnalytics('[]') === null, 'a string was accepted');
});

// ---- a zero is a zero; garbage is unknown -----------------------------------------

test('true zeros survive as 0', () => {
    const data = normalizeDashboardAnalytics(payload());
    assertEqual(data?.inventory?.activeNow, 0, 'active now');
    assertEqual(data?.operations?.total, 0, 'operations total');
    assertEqual(data?.operations?.byType.device_stop, { count: 0, devices: 0 }, 'a type with no work');
});

test('a malformed count is unknown, never zero', () => {
    for (const bad of ['5', -1, 1.5, Number.NaN, null, undefined, {}, true]) {
        assertEqual(count(bad), null, `count(${String(bad)})`);
    }
    const data = normalizeDashboardAnalytics(payload({ inventory: { total: '7', active_now: -2 } }));
    assertEqual(data?.inventory?.total, null, 'a string total');
    assertEqual(data?.inventory?.activeNow, null, 'a negative count');
    assertEqual(data?.inventory?.statuses, [], 'a missing status list is empty, not invented');
});

test('status buckets must name their status when their kind says they have one', () => {
    const data = normalizeDashboardAnalytics(payload({
        inventory: {
            by_service_status: [
                { status: 'فعال', kind: 'canonical', count: 2 },
                { status: null, kind: 'canonical', count: 9 },
                { status: 'محجوز', kind: 'legacy', count: 1 },
                { status: 'ignored', kind: 'other', count: 3 },
                { status: 'x', kind: 'weird', count: 4 },
            ],
        },
    }));
    assertEqual(data?.inventory?.statuses, [
        { status: 'فعال', kind: 'canonical', count: 2 },
        { status: 'محجوز', kind: 'legacy', count: 1 },
        { status: null, kind: 'other', count: 3 },
    ], 'the readable buckets, with an "other" bucket never carrying a raw value');
});

test('the Operator-only conversion figure is absent for everybody else', () => {
    const requests = {
        outcomes: {}, filed_by_type: {}, performance: {},
        conversions: { total: 1, requests: 1, pairs: [{ from: 'fault', to: 'device_stop', count: 1 }], filed: 2, filed_converted: 1, by_you: null },
    };
    const data = normalizeDashboardAnalytics(payload({ sections: ['requests'], requests }));
    assertEqual(data?.requests?.conversions.byYou, undefined, 'null means "not an Operator"');
    const mine = normalizeDashboardAnalytics(payload({ sections: ['requests'], requests: { ...requests, conversions: { ...requests.conversions, by_you: 3 } } }));
    assertEqual(mine?.requests?.conversions.byYou, 3, 'an Operator\'s own count');
});

test('the filed-type mix keeps the unknown count apart from every real type', () => {
    const requests = {
        outcomes: {}, performance: {}, conversions: {},
        filed_by_type: { fault: 1, stopped_device_reactivation: 0, unknown: 2 },
    };
    const data = normalizeDashboardAnalytics(payload({ sections: ['requests'], requests }));
    assertEqual(data?.requests?.filedByType.fault, 1, 'the filed type');
    assertEqual(data?.requests?.filedByType.stopped_device_reactivation, 0, 'a real zero');
    assertEqual(data?.requests?.filedUnknown, 2, 'the unknown count');
    const older = normalizeDashboardAnalytics(payload({ sections: ['requests'], requests: { ...requests, filed_by_type: { fault: 1 } } }));
    assertEqual(older?.requests?.filedUnknown, null, 'a server that sends no unknown count is unknown, not zero');
});

test('a breakdown row keeps absent columns absent, so an Operator has no account column', () => {
    const data = normalizeDashboardAnalytics(payload({
        sections: ['breakdowns'],
        breakdowns: { by_classification: [{ id: 1, name: 'أ', filed: 2, done: 1, not_done: 0, open_now: 1 }, { id: 'x', name: 'ب' }] },
    }));
    const rows = data?.breakdowns?.byClassification ?? [];
    assertEqual(rows.length, 1, 'the row without a numeric id was dropped');
    assert(!('accounts' in rows[0]), 'an absent account count was invented');
    assertEqual(rows[0].notDone, 0, 'a real zero');
});

// ---- chart series ----------------------------------------------------------------------

test('the trend drops a malformed day rather than drawing it at zero', () => {
    const trend = operationTrend([point('2026-09-01', { device_stop: 2 }), point('2026-09-02', { fault: 'x' }), point('bad-date'), { date: '2026-09-04' }]);
    assertEqual(trend.map((p) => p.date), ['2026-09-01'], 'only the readable day');
    assertEqual(trend[0].values.device_stop, 2, 'its value');
    assert(hasActivity(trend), 'a stop is activity');
    assert(!hasActivity(operationTrend([point('2026-09-01')])), 'an all-zero period is not activity');
});

test('the status donut folds a long tail and drops empty buckets', () => {
    const slices = statusSlices([
        { status: 'فعال', kind: 'canonical', count: 50 },
        { status: 'إيقاف مؤقت', kind: 'canonical', count: 20 },
        { status: 'محظور', kind: 'canonical', count: 0 },
        { status: 'جاهز للتفعيل', kind: 'canonical', count: 5 },
        { status: 'غير مفعل بعد', kind: 'canonical', count: 4 },
        { status: 'محجوز', kind: 'legacy', count: 3 },
        { status: null, kind: 'unset', count: 2 },
    ]);
    assertEqual(slices.map((s) => s.key), ['فعال', 'إيقاف مؤقت', 'جاهز للتفعيل', 'غير مفعل بعد', 'rest'], 'four largest plus the rest');
    assertEqual(slices[4].count, 5, 'the rest adds up');
    assertEqual(statusSlices([{ status: 'فعال', kind: 'canonical', count: 0 }]), [], 'no slice for a zero');
});

test('shares, money and durations', () => {
    assertEqual(shareOf(1, 3), 33.3, 'one third');
    assertEqual(shareOf(1, 0), null, 'no share of nothing');
    assertEqual(shareOf(null, 3), null, 'no share of an unknown');
    assertEqual(moneyToNumber('0.30'), 0.3, 'two places');
    assertEqual(moneyToNumber('115.5'), 115.5, 'one decimal place');
    assertEqual(moneyToNumber('1234567.89'), 1234567.89, 'large amounts stay exact to the cent');
    assertEqual(durationParts(4), { value: 4, unit: 'hours' }, 'hours');
    assertEqual(durationParts(72), { value: 3, unit: 'days' }, 'days past 48 hours');
    assertEqual(durationParts(null), null, 'unknown');
});

// ---- the palette -------------------------------------------------------------------

/*
 * The server counts every registered request type (`RequestOperationsAnalytics::
 * types()` reads the registry) and a trend day missing one is dropped, so the
 * fixed list here must be exactly the public request types — read from the PHP
 * itself. «إضافة حساب تقني» (2026-10-22) took the eighth slot.
 */
test('the drawn types are exactly the request types the server counts', () => {
    const php = readFileSync(resolve(process.cwd(), 'app/Modules/StarlinkIntake/Services/Commands/PublicRequestTypes.php'), 'utf8');
    const block = php.slice(php.indexOf('private const TYPES = ['), php.indexOf('];', php.indexOf('private const TYPES = [')));
    const server = [...block.matchAll(/^ {8}'([a-z_]+)' => \[/gm)].map((m) => m[1]);
    assert(server.length > 0, 'no type read from the server');
    assertEqual([...OPERATION_TYPES].sort(), server.sort(), 'the dashboard and the server disagree about the request types');
});

test('each request type has its own colour, drawn from the validated palette', () => {
    const colors = OPERATION_TYPES.map((type) => OPERATION_COLORS[type]);
    assertEqual(new Set(colors).size, OPERATION_TYPES.length, 'two types share a colour');
    for (const color of colors) {
        assert((CATEGORICAL as readonly string[]).includes(color), `${color} is not in the validated palette`);
    }
});

test('the mirrored brand tokens are the ones app.css declares', () => {
    const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');
    const start = css.indexOf(':root {');
    const block = css.slice(start, css.indexOf('}', start));
    const declared: Record<string, string> = {};
    for (const line of block.split('\n')) {
        const match = /^\s*--([a-z0-9-]+):\s*([^;]+);/i.exec(line);
        if (match !== null) declared[match[1]] = match[2].trim().toUpperCase();
    }
    const mirror: Record<string, string> = {
        teal: TOKENS.teal, ink: TOKENS.ink, 'ink-soft': TOKENS.inkSoft, 'ink-mute': TOKENS.inkMute,
        line: TOKENS.line, card: TOKENS.card, bg: TOKENS.bg, success: TOKENS.success, danger: TOKENS.danger, warn: TOKENS.warn,
    };
    for (const [token, value] of Object.entries(mirror)) {
        assertEqual(value.toUpperCase(), declared[token], `--${token} drifted from app.css`);
    }
});

// ---- the drill-down --------------------------------------------------------------

test('Arabic counted forms follow the last two digits', () => {
    const forms = [0, 1, 2, 3, 10, 11, 99, 100, 101, 102, 103, 111, 1000].map(arabicPluralForm);
    assertEqual(forms, ['zero', 'one', 'two', 'few', 'few', 'many', 'many', 'other', 'other', 'other', 'few', 'many', 'other'], 'forms');
    assertEqual(arabicPluralForm(-1), 'other', 'a negative is not counted');
    assertEqual(arabicPluralForm(1.5), 'other', 'a fraction is not counted');
});

test('only the six request types are drill-down types, and the paths carry nothing else', () => {
    assert(isOperationType('device_stop'), 'a real type');
    assert(!isOperationType('DEVICE_STOP'), 'case matters');
    assert(!isOperationType('device_stop OR 1=1'), 'no injection through the type');
    assert(!isOperationType(undefined), 'absent');
    assertEqual(operationDrilldownPath('fault', 'last_7_days'), '/dashboard/operations/fault?period=last_7_days', 'page path');
    assertEqual(operationDrilldownExportUrl('fault', 'last_7_days'), '/api/platform/dashboard/operations/export?type=fault&period=last_7_days', 'rows file');
    assertEqual(dashboardExportUrl('this_month'), '/api/platform/dashboard/export?period=this_month', 'workbook');
});

function drilldown(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        type: 'device_stop',
        period: PERIOD,
        scope: { kind: 'classification', classifications: [{ id: 3, name: 'شركة الشام' }] },
        total: 2,
        devices: 1,
        shows_executor: true,
        items: [
            { reference: 'R1', type: 'device_stop', identifier_type: 'account_number', identifier_value: '271', account_number: '271', completed_at: '2026-09-08T10:00:00+00:00', executor: 'سامي', classification: 'شركة الشام', entity: 'فرع', distribution_place: 'مكان', hierarchy_resolved: true, final_state: 'تم إيقاف الجهاز', final_state_tone: 'ok' },
            { reference: 'R2', type: 'device_stop', identifier_type: 'account_number', identifier_value: '271', account_number: '271', completed_at: '2026-09-03T10:00:00+00:00', executor: null, classification: null, entity: 'نص قديم', distribution_place: null, hierarchy_resolved: false, final_state: 'تم إيقاف الجهاز', final_state_tone: 'ok' },
        ],
        meta: { page: 1, per_page: 25, total: 2, last_page: 1 },
        ...overrides,
    };
}

test('the drill-down payload is read defensively', () => {
    const parsed = normalizeOperationDrilldown(drilldown());
    assert(parsed !== null, 'a good payload parses');
    assertEqual(parsed!.total, 2, 'total');
    assertEqual(parsed!.devices, 1, 'devices');
    assertEqual(parsed!.items.map((row) => row.executor), ['سامي', null], 'a recorded executor, and none recorded');
    assertEqual(parsed!.items[1].hierarchyResolved, false, 'historical text is flagged');
    assertEqual(normalizeOperationDrilldown(drilldown({ type: 'unknown' })), null, 'an unknown type is unreadable');
    assertEqual(normalizeOperationDrilldown(drilldown({ period: { key: 'forever' } })), null, 'an unreadable period is unreadable');
    assertEqual(normalizeOperationDrilldown(drilldown({ total: '2' }))!.total, null, 'a string is not a count');
});

test('rows carry no executor at all when the server shows none', () => {
    const parsed = normalizeOperationDrilldown(drilldown({ shows_executor: false }));
    assertEqual(parsed!.showsExecutor, false, 'flag');
    assertEqual(parsed!.items.map((row) => row.executor), [undefined, undefined], 'not null — absent');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`dashboardAnalyticsContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`dashboardAnalyticsContract: ${passed} passing, 0 failing`);
