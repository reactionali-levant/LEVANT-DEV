/**
 * ARCH-05: the admin activations page reads the inventory the server sends.
 *
 * The page rendered V1 keys — `available`, `waiting_jobs`, `shortage`, keyed
 * on `intake_party_id` — long after `ActivationInventoryReadinessService`
 * started answering `ready`, `in_flight` and `activated` per Classification:
 * blank numbers, colliding React keys, and the anomaly counts never shown. Its
 * per-job `allocation_status` column read `disabled` for every V2 job.
 *
 * A component, so its source is what can be read, beside the service's.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { strict as assert } from 'node:assert';

const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/AdminIntakeActivationsPage.tsx'), 'utf8');
const service = readFileSync(resolve(process.cwd(), 'app/Modules/StarlinkIntake/Services/ActivationInventoryReadinessService.php'), 'utf8');

const failures: string[] = [];
let passed = 0;
function check(name: string, fn: () => void): void {
    try { fn(); passed += 1; } catch (error) { failures.push(`${name}: ${(error as Error).message}`); }
}

check('the page reads every bucket count the server sends', () => {
    for (const key of ['ready', 'in_flight', 'activated', 'classification_id']) {
        assert.ok(service.includes(`'${key}' =>`), `the service no longer sends ${key}; update this test and the page`);
        assert.ok(page.includes(`row.${key}`), `the page does not read ${key}`);
    }
});

check('no V1 key is read', () => {
    for (const key of ['row.available', 'row.waiting_jobs', 'row.shortage', 'row.intake_party_id', 'row.allocation_status']) {
        assert.ok(!page.includes(key), `${key} is read again`);
    }
});

check('the anomaly counts are shown', () => {
    assert.ok(page.includes('inventory.anomalies'), 'the anomalies are not rendered');
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}
console.log(`activationInventoryPage: ${passed} passing, 0 failing`);
