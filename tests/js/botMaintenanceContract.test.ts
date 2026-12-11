/**
 * The bot-status card on «إعدادات البوت» (2026-10-22): the status is what the
 * bot is doing, and the card never offers to "restart" a bot the server keeps
 * in maintenance.
 *
 * Same harness as the other contract tests: the TypeScript compiler and Node,
 * no framework. A failing assertion throws and the process exits non-zero.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { botMaintenanceView, normalizeBotMaintenance, type BotMaintenance } from '../../resources/js/api/botMaintenanceContract.js';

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

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) {
        throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
    }
}

function state(enabled: boolean, runtimeEnabled: boolean, serverEnforced: boolean): BotMaintenance {
    return { bot: 'starlink-intake', enabled, runtimeEnabled, serverEnforced, changedAt: null, changedBy: null };
}

test('running: says so, and offers to pause', () => {
    assertEqual(botMaintenanceView(state(false, false, false)), { status: 'running', action: 'pause', serverEnforced: false }, 'running');
});

test('paused from this page: offers to restart', () => {
    assertEqual(botMaintenanceView(state(true, true, false)), { status: 'maintenance', action: 'resume', serverEnforced: false }, 'paused here');
});

test('forced by the server: never reads as running, and offers nothing', () => {
    assertEqual(botMaintenanceView(state(true, false, true)), { status: 'maintenance', action: null, serverEnforced: true }, 'server only');
});

test('forced by the server and paused here too: still no "restart", which would not restart it', () => {
    assertEqual(botMaintenanceView(state(true, true, true)), { status: 'maintenance', action: null, serverEnforced: true }, 'both');
});

test('the server answer is read field by field, and only real booleans count', () => {
    const good = { bot: 'starlink-intake', enabled: true, runtime_enabled: true, server_enforced: false, changed_at: '2026-10-22T10:00:00+03:00', changed_by: 'مدير' };
    assertEqual(normalizeBotMaintenance(good), {
        bot: 'starlink-intake', enabled: true, runtimeEnabled: true, serverEnforced: false,
        changedAt: '2026-10-22T10:00:00+03:00', changedBy: 'مدير',
    }, 'a full answer');
    for (const broken of [null, [], 'on', { ...good, enabled: 'false' }, { ...good, runtime_enabled: 1 }, { ...good, server_enforced: undefined }, { ...good, bot: 7 }]) {
        assertEqual(normalizeBotMaintenance(broken), null, `${JSON.stringify(broken)} read as a state`);
    }
    assertEqual(normalizeBotMaintenance({ ...good, changed_at: '', changed_by: null })?.changedAt, null, 'an empty time is no time');
});

test('the page draws the card from the view, with both confirmations', () => {
    const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/AdminIntakeBotSettingsPage.tsx'), 'utf8');
    for (const needle of [
        "view.action === 'pause'",
        "view.action === 'resume'",
        'window.confirm(enabled ? ar.bot_status_confirm_pause : ar.bot_status_confirm_resume)',
        'view.serverEnforced',
    ]) {
        if (!page.includes(needle)) throw new Error(`the card does not use ${needle}`);
    }
    const strings = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');
    for (const [key, text] of [
        ['bot_status_running', 'حالة البوت: يعمل بشكل طبيعي'],
        ['bot_status_maintenance', 'حالة البوت: متوقف للصيانة'],
        ['bot_status_pause', 'إيقاف البوت مؤقتًا'],
        ['bot_status_resume', 'إعادة تشغيل البوت'],
    ]) {
        if (!new RegExp(`^\\s*${key}:\\s*'${text}',`, 'm').test(strings)) throw new Error(`${key} is not «${text}»`);
    }
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`botMaintenanceContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`botMaintenanceContract: ${passed} passing, 0 failing`);
