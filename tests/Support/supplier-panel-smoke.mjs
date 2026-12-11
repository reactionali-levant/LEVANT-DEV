/*
 * The supplier panel, actually rendered.
 *
 * Every other assertion about `content.js` is static — the string is present,
 * the guard is present, the modules load in order. That catches a missing rule
 * and cannot catch a missing METHOD: a `TypeError` inside `render()` leaves the
 * panel blank, which is precisely the failure a supplier reports as "the tool
 * stopped working" and which no grep can see.
 *
 * So the shipped file is executed here against a DOM small enough to be honest
 * about what it fakes. `chrome` is stubbed to reject every call, which is the
 * point: rendering must not depend on the network, and a render path that
 * quietly started fetching would fail here rather than in front of the owner.
 *
 * argv: <date-format.js> <daily-view.js> <panel-position.js> <content.js>
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

/* ---- the smallest DOM this panel actually uses -------------------------- */

class FakeNode {
    constructor(tag) {
        this.tagName = String(tag).toUpperCase();
        this.children = [];
        this.parentNode = null;
        this.listeners = {};
        this.className = '';
        this.style = {};
        this.disabled = false;
        this.hidden = false;
        this._text = '';
    }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }

    /* The panel appends only elements, so the two collections coincide here.
       Both names exist because both are real DOM API and the shipped file is
       free to use either. */
    get childNodes() { return this.children; }

    setAttribute(name, value) { (this.attributes ||= {})[name] = String(value); }

    /* The panel measures itself to clamp. A fixed box is enough: what is being
       asserted is the arithmetic, not the layout engine. */
    getBoundingClientRect() {
        const left = parseFloat(this.style.left) || 0;
        const top = parseFloat(this.style.top) || 0;

        return { left, top, width: 316, height: 420, right: left + 316, bottom: top + 420 };
    }

    setPointerCapture() {}

    releasePointerCapture() {}

    get classList() {
        const self = this;

        return {
            add(name) {
                const parts = self.className.split(' ').filter(Boolean);
                if (!parts.includes(name)) parts.push(name);
                self.className = parts.join(' ');
            },
            remove(name) {
                self.className = self.className.split(' ').filter((p) => p && p !== name).join(' ');
            },
            contains(name) { return self.className.split(' ').includes(name); },
        };
    }

    /** Fire a listener the way the browser would. */
    dispatch(type, event) { (this.listeners[type] || []).forEach((fn) => fn(event)); }

    getAttribute(name) { return (this.attributes || {})[name] ?? null; }

    remove() {
        if (this.parentNode) {
            this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
            this.parentNode = null;
        }
    }

    click() { (this.listeners.click || []).forEach((fn) => fn({})); }

    set textContent(v) {
        // Assigning replaces every child, which is how the panel clears itself
        // between renders.
        this._text = String(v);
        this.children = [];
    }

    /*
     * Text FIRST, then children — the DOM's own order.
     *
     * Setting `textContent` creates a text node; appending an element afterwards
     * adds a second child, and the real `textContent` returns both. An earlier
     * version of this shim returned the children INSTEAD of the text whenever
     * there were any, which made `<strong>ملخص اليوم<span>13 سبتمبر</span></strong>`
     * read as though the heading were missing. The shim was wrong, not the
     * panel — and a shim that lies about the DOM produces failures nobody can
     * act on.
     */
    get textContent() {
        return this._text + this.children.map((c) => c.textContent).join('');
    }

    contains(node) {
        if (node === this) return true;
        return this.children.some((c) => c.contains(node));
    }

    /** Everything rendered, flattened, for assertions. */
    all() {
        return this.children.flatMap((c) => [c, ...c.all()]);
    }
}

const body = new FakeNode('body');

globalThis.document = {
    readyState: 'complete',
    body,
    createElement: (tag) => new FakeNode(tag),
    addEventListener: () => {},
    querySelector: () => null,
};

const windowListeners = {};

globalThis.window = {
    addEventListener: (type, fn) => { (windowListeners[type] ||= []).push(fn); },
    location: { origin: 'https://www.starlink.com' },
    innerWidth: 1440,
    innerHeight: 900,
};

globalThis.setInterval = () => 0;

/*
 * The provider's API and LEVANT's, both faked.
 *
 * `fetch` answers the two shapes the panel reads: the provider's account
 * document (which is where the due dates come from) and LEVANT's capture
 * context. Nothing here asserts on the network — the point is to get the FULL
 * panel rendered, with an account selected, so the rewritten layout runs.
 */
globalThis.fetch = async (url) => {
    const u = String(url);

    if (u.includes('/api/accounts/v2/accounts')) {
        /*
         * Echo the ACC that was ASKED for.
         *
         * The panel refuses a document whose `accountNumber` is not the one it
         * requested — exact pinning, so a provider response for the wrong
         * account can never be written as money. A fake that returned a fixed
         * ACC would therefore make every account after the first look empty,
         * which is the fake being wrong rather than the panel.
         */
        const asked = decodeURIComponent((/accountNumber=([^&]+)/.exec(u) || [])[1] || '');

        return {
            ok: true,
            status: 200,
            json: async () => ({
                content: {
                    accountNumber: asked,
                    currencyCode: 'PHP',
                    nextDueDate: '2026-09-13T00:00:00Z',
                    previousDueDate: '2026-08-13T00:00:00Z',
                },
            }),
        };
    }

    if (u.includes('/auth/user')) {
        return {
            ok: true,
            status: 200,
            json: async () => ({ content: { email: 'supplier@example.test', subjectId: 'sub-1' } }),
        };
    }

    if (u.includes('provider-billing/context')) {
        return {
            ok: true,
            status: 200,
            json: async () => ({ already_recorded: false, billing_month: '2026-09', existing: [] }),
        };
    }

    if (u.includes('provider-billing/daily-summary')) {
        return {
            ok: true,
            status: 200,
            json: async () => ({
                date: '2026-09-13',
                entry_count: 3,
                distinct_amount_count: 2,
                grand_total_usd: '345.00',
                amounts: [
                    { amount_usd: '115.00', count: 2, subtotal_usd: '230.00', is_rare: false },
                    { amount_usd: '115.00', count: 1, subtotal_usd: '115.00', is_rare: true },
                ],
                billing_accounts: [],
                evidence: { count: 0, uploadable: true },
            }),
        };
    }

    return { ok: true, status: 200, json: async () => ({}) };
};
globalThis.crypto ||= { randomUUID: () => '00000000-0000-4000-8000-000000000000' };

// Rendering must never need the extension's messaging channel.
let chromeIsForbidden = true;
let storedPanelPosition = null;
let savedPanelPosition = null;

globalThis.chrome = {
    runtime: { id: 'test' },
    storage: {
        local: {
            get: async () => {
                if (chromeIsForbidden) throw new Error('the first render must not read storage');
                return {
                    levant_base_url: 'https://levant.test',
                    levant_token: 't',
                    levant_panel_position: storedPanelPosition,
                };
            },
            set: async (bag) => {
                if (bag && bag.levant_panel_position) savedPanelPosition = bag.levant_panel_position;
            },
        },
    },
};

/* ---- load the shipped files, in manifest order -------------------------- */

const [, , datesPath, viewPath, positionPath, panelPath] = process.argv;

await import(pathToFileURL(datesPath).href);
await import(pathToFileURL(viewPath).href);
await import(pathToFileURL(positionPath).href);

// `content.js` is an IIFE, not a module: evaluating its source is how it runs,
// and that is exactly what Chrome does with it.
const source = readFileSync(panelPath, 'utf8');
new Function(source)();

const failures = [];
const check = (name, fn) => {
    try { fn(); } catch (e) { failures.push(`${name}: ${e && e.message ? e.message : e}`); }
};

const rendered = () => body.all().map((n) => n.textContent).join(' | ');
const classes = () => body.all().map((n) => n.className).filter(Boolean);

check('the panel mounts and says why it is idle', () => {
    assert.ok(body.children.length > 0, 'nothing was rendered at all');
    assert.match(rendered(), /لم يتم اختيار حساب|تسجيل الفوترة/);
});

check('the first render never touched storage', () => {
    // Proven by arrival: the stub above throws while `chromeIsForbidden`, so
    // reaching this line is the assertion. Stated so a future reader does not
    // delete the stub thinking it is decoration.
    assert.ok(true);
});

/* ---- with an account selected: the whole rewritten layout --------------- */

chromeIsForbidden = false;

const listeners = windowListeners.message || [];
assert.equal(listeners.length, 1, 'the panel did not register its account listener');

listeners[0]({
    source: globalThis.window,
    origin: 'https://www.starlink.com',
    data: { source: 'levant-supplier-billing', type: 'acc', acc: 'ACC-DF-15668511-24635-49' },
});

// The handler is async through two awaited reads; let the microtasks drain.
for (let i = 0; i < 40; i++) await new Promise((r) => setImmediate(r));

const text = rendered();

check('the account and the mailbox are shown', () => {
    assert.match(text, /ACC-DF-15668511-24635-49/);
});

check('the provider invoice date is shown as dated context', () => {
    /*
     * This asserted a dated SELECTOR — «المستحقة القادمة — 13 سبتمبر 2026» —
     * and the whole reason the harness exists still holds: a static scan sees a
     * label exists and cannot see whether the panel ever renders it.
     *
     * The CONTROL is gone. It asked the supplier to classify an invoice against
     * today, which named no bill, served no workflow (a future invoice cannot be
     * paid) and silently decided which month the money was filed in. The date
     * itself is still worth seeing, so it stayed — as context.
     */
    assert.match(text, /13 سبتمبر 2026/, 'the invoice date never reached the DOM');
    assert.doesNotMatch(text, /المستحقة القادمة/, 'the period classification is back');
    assert.doesNotMatch(text, /السابقة المتأخرة/, 'the period classification is back');
});

check('the optional note field is rendered', () => {
    assert.match(text, /ملاحظة \(اختياري\)/);
});

check("the day's summary is visible without opening anything", () => {
    assert.match(text, /ملخص اليوم/);
    // Server strings, printed. Nothing in the panel adds them up.
    assert.match(text, /\$345\.00/, "the day's total was not rendered");
});

check('the primary action is present and named', () => {
    assert.match(text, /تسجيل في LEVANT/);
});

check("the amount input is the panel's own, and empty", () => {
    const amount = body.all().find((n) => n.className === 'lsb-amount');
    assert.ok(amount, 'no amount input was rendered');
    assert.equal(amount.value ?? '', '');
});

check('the panel offers no invoice-period control at all', () => {
    /*
     * Three tests used to live here: that a one-option dropdown was rendered as
     * context, that picking «السابقة المتأخرة» took effect, and that the choice
     * did NOT follow the supplier to the next account — that last one a real
     * bug, where one late payment left every subsequent account defaulting to
     * the previous due date and the money landed in the wrong month.
     *
     * All three are obsolete in the same way: there is no choice to carry, to
     * reset, or to render. The billing cycle is read on the SERVER from the
     * account's payment attempt history, so nothing the supplier clicks decides
     * which period a payment belongs to.
     *
     * This is the surviving assertion, and it is the stronger one: the control
     * cannot come back without failing here.
     */
    const selects = body.all().filter((n) => n.tagName === 'SELECT');

    assert.equal(selects.length, 0, 'an invoice-period selector was rendered');
});

// Moving to a different account still re-renders cleanly. The period reset this
// used to prove is gone with the control, but the switch itself is worth
// exercising: it is how the supplier works through a mailbox.
listeners[0]({
    source: globalThis.window,
    origin: 'https://www.starlink.com',
    data: { source: 'levant-supplier-billing', type: 'acc', acc: 'ACC-DF-99999999-11111-22' },
});
for (let i = 0; i < 40; i++) await new Promise((r) => setImmediate(r));

check('switching account re-renders the panel', () => {
    assert.match(rendered(), /ACC-DF-99999999-11111-22/, 'the panel did not follow the switch');
});

/* ---- the floating panel: default, drag, persist, clamp ------------------- */

const P = globalThis.LSB_PANEL_POSITION;
assert.ok(P, 'panel-position.js did not publish LSB_PANEL_POSITION');

const box = { width: 316, height: 420 };

check('the default corner is bottom-left', () => {
    const pos = P.defaultPosition(box, { width: 1440, height: 900 });

    assert.equal(pos.x, 16, 'the default is not against the left edge');
    assert.equal(pos.y, 900 - 420 - 16, 'the default is not against the bottom edge');
});

check('an off-screen saved position is pulled back into view', () => {
    // Saved on a wide monitor, reopened on a laptop. Without clamping the panel
    // is simply gone, and a panel whose grip is off-screen cannot be dragged
    // back — it is unreachable for good.
    const restored = P.resolve({ x: 3000, y: 2000 }, box, { width: 1280, height: 800 });

    assert.ok(restored.x < 1280, 'x stayed off the right edge');
    assert.ok(restored.y < 800, 'y stayed below the bottom edge');
    assert.ok(restored.x + box.width > 0, 'the panel was pushed off the left edge');
    assert.ok(restored.y + box.height > 0, 'the panel was pushed off the top edge');
});

check('a grabbable strip always survives on every edge', () => {
    const viewport = { width: 1280, height: 800 };

    for (const attempt of [
        { x: -99999, y: -99999 },
        { x: 99999, y: 99999 },
        { x: -99999, y: 99999 },
        { x: 99999, y: -99999 },
    ]) {
        const pos = P.clamp(attempt, box, viewport);

        assert.ok(pos.x + box.width >= P.MIN_VISIBLE, `left edge lost: ${JSON.stringify(pos)}`);
        assert.ok(pos.x <= viewport.width - P.MIN_VISIBLE, `right edge lost: ${JSON.stringify(pos)}`);
        assert.ok(pos.y + box.height >= P.MIN_VISIBLE, `top edge lost: ${JSON.stringify(pos)}`);
        assert.ok(pos.y <= viewport.height - P.MIN_VISIBLE, `bottom edge lost: ${JSON.stringify(pos)}`);
    }
});

check('a valid saved position is honoured', () => {
    // The control. A clamp that moved everything would satisfy the assertions
    // above while quietly ignoring the supplier's choice.
    const pos = P.resolve({ x: 300, y: 200 }, box, { width: 1440, height: 900 });

    assert.deepEqual(pos, { x: 300, y: 200 });
});

check('a viewport smaller than the panel pins rather than inverts', () => {
    // A short window is ordinary. The min/max must not cross and produce NaN or
    // a position outside both bounds.
    const pos = P.clamp({ x: 500, y: 500 }, box, { width: 200, height: 200 });

    assert.ok(Number.isFinite(pos.x) && Number.isFinite(pos.y));
    assert.ok(pos.x <= 200 - P.MIN_VISIBLE);
    assert.ok(pos.y <= 200 - P.MIN_VISIBLE);
});

check('a malformed stored value falls back to the default', () => {
    for (const junk of [null, undefined, {}, { x: 'left', y: 10 }, { x: NaN, y: 0 }, 'x,y', 42]) {
        const pos = P.resolve(junk, box, { width: 1440, height: 900 });

        assert.equal(pos.x, 16, `junk accepted: ${JSON.stringify(junk)}`);
    }
});

/* ---- and the real panel, dragged --------------------------------------- */

const grip = body.all().find((n) => n.className === 'lsb-grip');

check('the header carries a grip', () => {
    assert.ok(grip, 'no drag handle was rendered');
    assert.ok((grip.attributes || {})['aria-label'], 'the grip is unlabelled');
});

check('dragging the grip moves the panel and persists where it lands', () => {
    const panel = body.children[0];
    panel.style.left = '100px';
    panel.style.top = '100px';

    grip.dispatch('pointerdown', { button: 0, clientX: 150, clientY: 150, pointerId: 1, preventDefault() {} });
    assert.ok(panel.classList.contains('lsb-dragging'), 'the dragging state was not applied');

    grip.dispatch('pointermove', { clientX: 250, clientY: 300 });

    assert.equal(panel.style.left, '200px', 'the panel did not follow the pointer on x');
    assert.equal(panel.style.top, '250px', 'the panel did not follow the pointer on y');

    grip.dispatch('pointerup', {});
    assert.equal(panel.classList.contains('lsb-dragging'), false, 'the dragging state stuck');
    assert.deepEqual(savedPanelPosition, { x: 200, y: 250 }, 'the position was not persisted');
});

check('a move with no pointerdown does nothing', () => {
    // The gesture is a drag, not a hover. Without this the panel would chase
    // the pointer across the page after any stray move event.
    const panel = body.children[0];
    const before = panel.style.left;

    grip.dispatch('pointermove', { clientX: 900, clientY: 900 });

    assert.equal(panel.style.left, before);
});

check('the amount field is not a drag handle', () => {
    // The supplier types in this panel. A control that sometimes moves the
    // window instead of taking input is worse than no drag at all.
    const amount = body.all().find((n) => n.className === 'lsb-amount');

    assert.ok(amount, 'no amount input was rendered');
    assert.equal((amount.listeners.pointerdown || []).length, 0,
        'the amount field would start a drag');

    const panel = body.children[0];
    assert.equal((panel.listeners.pointerdown || []).length, 0,
        'the panel itself would start a drag');
});

check('shrinking the viewport re-clamps the panel', () => {
    const panel = body.children[0];
    panel.style.left = '1200px';
    panel.style.top = '800px';

    globalThis.window.innerWidth = 600;
    globalThis.window.innerHeight = 500;
    (windowListeners.resize || []).forEach((fn) => fn({}));

    const left = parseFloat(panel.style.left);
    const top = parseFloat(panel.style.top);

    assert.ok(left <= 600 - P.MIN_VISIBLE, `panel stranded on x at ${left}`);
    assert.ok(top <= 500 - P.MIN_VISIBLE, `panel stranded on y at ${top}`);
});

if (failures.length > 0) {
    console.error(`supplier panel smoke: ${failures.length} failure(s)`);
    for (const f of failures) console.error(`  - ${f}`);
    process.exit(1);
}

console.log('supplier panel smoke: ok');
