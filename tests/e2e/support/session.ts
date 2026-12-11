import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, type Page } from '@playwright/test';

/**
 * Getting a real session, the way a person gets one.
 *
 * No test-only login route and no session forged in the database. The suite
 * types the password and answers the two-factor challenge, because a login
 * shortcut is a bypass that has to exist in production to be useful — and every
 * regression in the login screen itself would then go unnoticed.
 *
 * The credentials come from the file `UiFixtureSeeder` writes.
 */
type Account = {
    email: string;
    password: string;
    totp_secret: string;
};

type Fixture = Account & { supervisor: Account; plans: Account };

export function fixture(): Fixture {
    const path = resolve(process.cwd(), 'storage/app/private/ui-fixture.json');

    try {
        return JSON.parse(readFileSync(path, 'utf8')) as Fixture;
    } catch {
        throw new Error(
            `No UI fixture at ${path}. Run:\n`
            + '  DB_DATABASE=starlink_helper_ui php artisan migrate:fresh --seed '
            + '--seeder="Database\\Seeders\\UiFixtureSeeder"',
        );
    }
}

/**
 * A TOTP code, computed here rather than fetched.
 *
 * Second implementation of the algorithm in this repository — the first is
 * `TotpService` — and the duplication is unavoidable rather than careless: the
 * seeder enrols in PHP and the browser answers in Node, and a code is only
 * valid for thirty seconds so it cannot be handed over in the fixture file.
 *
 * Kept honest by construction: if this drifts from the PHP one, every test that
 * logs in fails immediately and loudly.
 */
export function totp(secret: string, atSeconds = Math.floor(Date.now() / 1000)): string {
    const key = base32Decode(secret);
    const counter = Math.floor(atSeconds / 30);

    const buffer = Buffer.alloc(8);
    buffer.writeUInt32BE(Math.floor(counter / 2 ** 32), 0);
    buffer.writeUInt32BE(counter >>> 0, 4);

    const hmac = createHmac('sha1', key).update(buffer).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const value = ((hmac[offset] & 0x7f) << 24)
        | ((hmac[offset + 1] & 0xff) << 16)
        | ((hmac[offset + 2] & 0xff) << 8)
        | (hmac[offset + 3] & 0xff);

    return String(value % 1_000_000).padStart(6, '0');
}

function base32Decode(input: string): Buffer {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const clean = input.replace(/=+$/, '').toUpperCase().replace(/\s+/g, '');

    let bits = 0;
    let value = 0;
    const out: number[] = [];

    for (const char of clean) {
        const index = alphabet.indexOf(char);
        if (index === -1) throw new Error(`invalid base32 character: ${char}`);

        value = (value << 5) | index;
        bits += 5;

        if (bits >= 8) {
            bits -= 8;
            out.push((value >>> bits) & 0xff);
        }
    }

    return Buffer.from(out);
}

/**
 * Log in and land on a page that requires a verified session.
 *
 * Deliberately driven through the interface rather than the API: a broken
 * login form should fail the suite, and it is the one screen every user meets.
 */
export async function signIn(page: Page, as: 'admin' | 'supervisor' | 'plans' = 'admin'): Promise<void> {
    // The suite used to know one user, an administrator, so every screen a
    // scoped role sees went unvisited — and three defects reached the owner
    // that way. A role is a parameter now. `plans` is the one person holding
    // the explicit-only plan catalog permission (see UiFixtureSeeder).
    const all = fixture();
    const account = as === 'supervisor' ? all.supervisor : as === 'plans' ? all.plans : all;

    await page.goto('/login');
    await page.getByLabel(/بريد|email/i).fill(account.email);
    await page.getByLabel(/كلمة|password/i).fill(account.password);
    await page.getByRole('button', { name: /دخول|تسجيل/i }).click();

    // The challenge field appears once the password is accepted. Waiting for it
    // rather than for a fixed delay, so a slow machine does not fail and a fast
    // one does not idle.
    const code = page.getByLabel(/رمز|code/i);
    await code.waitFor({ state: 'visible', timeout: 15_000 });

    /*
     * Twice at most. The server accepts each 30-second step ONCE
     * (`TwoFactorService::verifyTotp`, a seen code is a second login), so a
     * sign-in a moment ago — the previous test, as the same person — has
     * already spent this step's code and the challenge refuses it. The next
     * step's code is then the only honest answer, so wait for it.
     */
    for (let attempt = 0; attempt < 2; attempt++) {
        await code.fill(totp(account.totp_secret));
        await page.getByRole('button', { name: /تحقق|متابعة|دخول/i }).click();

        // Wait for a page that requires a verified session, not merely for one
        // that is not `/login`. The challenge lives at `/two-factor`, which
        // satisfied "not /login" — so this returned before the second factor
        // was answered and every request afterwards came back 401. The test
        // then reported an application fault that was entirely its own.
        try {
            await page.waitForURL(
                (url) => !url.pathname.startsWith('/login') && !url.pathname.startsWith('/two-factor'),
                { timeout: attempt === 0 ? 8_000 : 15_000 },
            );
            return;
        } catch (refused) {
            if (attempt === 1) throw refused;
        }
        // The wait is the harness's, not the page's: give the running test
        // the time it is about to spend, so the wait itself is not a timeout.
        const wait = 30_000 - (Date.now() % 30_000) + 500;
        test.info().setTimeout(test.info().timeout + wait + 5_000);
        await page.waitForTimeout(wait);
    }
}

/**
 * Everything that makes a page safe to photograph.
 *
 * Fonts first: Manoto is fetched, and a capture taken mid-swap records the
 * fallback face, which then differs from every baseline including its own.
 */
export async function settle(page: Page): Promise<void> {
    // The network first: a page still fetching renders controls that are not
    // there a moment later, and measuring one of those produced a failure that
    // did not reproduce when the test ran alone.
    await page.waitForLoadState('networkidle');

    // `document.fonts.ready` resolves to a FontFaceSet, which Playwright cannot
    // serialise back across the boundary — returning it crashed the worker
    // outright rather than failing. Await it and return nothing.
    await page.evaluate(async () => {
        await document.fonts.ready;
    });
    await page.addStyleTag({
        content: `
            *, *::before, *::after {
                animation-duration: 0s !important;
                animation-delay: 0s !important;
                transition-duration: 0s !important;
                transition-delay: 0s !important;
                caret-color: transparent !important;
            }
        `,
    });
}
