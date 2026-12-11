/**
 * Runs every SPA contract suite, and reports every failure.
 *
 *     npm run test:contract     (compiles with tests/js/tsconfig.json, then runs this)
 *
 * The suites used to be chained in package.json with `&&`. The first failing
 * suite stopped the chain, so every suite after it silently did not run — and
 * from 2026-10-04 one stale fixture in requestCenterContract (a supplier-task
 * status that had just become real) kept the twenty-five suites after it from
 * running at all, while the report showed only that one failure.
 *
 * The suite list lives in ONE place: the `*.test.ts` files in this directory.
 * tests/js/tsconfig.json compiles the same glob, and this runner discovers the
 * suites from their SOURCES — never from the compiled output, where a deleted
 * suite's stale .js would keep running and a suite that failed to emit would
 * simply be missing. A source with no compiled file is a failure, and so is a
 * run that found no suites: a harness that produced nothing is not a pass.
 *
 * Each suite runs in its own process from the repository root (several read
 * PHP or CSS files by relative path), and the exit code is non-zero when any
 * suite failed.
 */

import { spawnSync } from 'node:child_process';
import { existsSync, readdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const compiledDir = join(root, '.tmp', 'js-tests', 'tests', 'js');

const suites = readdirSync(here)
    .filter((name) => name.endsWith('.test.ts'))
    .sort()
    .map((name) => name.replace(/\.ts$/, '.js'));

const failed = [];

for (const suite of suites) {
    const compiled = join(compiledDir, suite);
    if (!existsSync(compiled)) {
        failed.push(suite);
        console.log(`✗ ${suite}: no compiled output at ${compiled} — did tsc run?`);
        continue;
    }

    const run = spawnSync(process.execPath, [compiled], { cwd: root, encoding: 'utf8' });
    const output = `${run.stdout ?? ''}${run.stderr ?? ''}`.trim();

    if (run.status === 0) {
        const lines = output.split('\n');
        console.log(`✓ ${lines[lines.length - 1] || suite}`);
        continue;
    }

    failed.push(suite);
    console.log(`✗ ${suite} (exit ${run.status ?? run.signal})`);
    if (output !== '') {
        console.log(output.replace(/^/gm, '    '));
    }
}

console.log('');
if (suites.length === 0) {
    console.log(`No *.test.ts suites found in ${here}.`);
    process.exit(1);
}
if (failed.length > 0) {
    console.log(`${failed.length} of ${suites.length} suites failed: ${failed.join(', ')}`);
    process.exit(1);
}
console.log(`All ${suites.length} suites passed.`);
