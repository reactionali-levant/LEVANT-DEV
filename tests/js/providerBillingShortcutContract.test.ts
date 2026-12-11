/*
 * What a KPI card promises, and what it must not quietly do instead.
 *
 * A card is a shortcut into the rows behind its own number. The defect it can
 * produce is not a wrong filter but a SMALLER one: press «مشاكل تحتاج متابعة»
 * while «بانتظار الدفع» is still selected and the table shows the intersection
 * under a card counting more. Nothing on screen would say why the list is short.
 *
 * There are two cards. There were four — two of them opened the capture-time
 * `match_state`, which never cleared — until the owner asked for one attention
 * concept (2026-10-14). Their cases below became the absence of those cards.
 *
 * Two rules carry that, and the second one replaced a wrong version of itself:
 *
 *  1. A press produces the COMPLETE shortcut state, never a patch, so every
 *     selection the pressed card does not name is off by construction.
 *  2. A card is ACTIVE only when every shortcut-owned field already equals
 *     that exact state. Checking only the field the card owns — which is what
 *     this module did first — makes a card look pressed over an intersection
 *     narrower than its own figure, and turns the next press into "clear
 *     everything" when what the operator meant was "show me THIS".
 *
 * The workspace — month, mailbox, search, operation type — is asserted against
 * by absence: it is not in this module's state at all, so a card cannot reach
 * it. That is the property, and it is structural rather than remembered.
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';

import {
    KPI_SHORTCUTS,
    NO_SHORTCUT,
    isShortcutActive,
    shortcutTarget,
    toggleKpiShortcut,
    type ShortcutFilters,
} from '../../resources/js/api/providerBillingShortcuts.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

const ALL_CARDS = Object.entries(KPI_SHORTCUTS);

/* ---- each card opens exactly its own rows --------------------------------- */

check('the remaining-amount card opens the unpaid rows and nothing narrower', () => {
    assert.deepEqual(shortcutTarget(KPI_SHORTCUTS.remaining), {
        settlementStatus: 'unpaid',
        needsReview: false,
    });
});

check('the attention card opens every row needing a person, and nothing narrower', () => {
    assert.deepEqual(shortcutTarget(KPI_SHORTCUTS.needsReview), {
        settlementStatus: 'all',
        needsReview: true,
    });
});

check('there is one attention card and no match-state card', () => {
    // The two match-state cards opened the capture-time state, which never
    // cleared; a third opened their union with the cycle. One concept now.
    assert.deepEqual(Object.keys(KPI_SHORTCUTS).sort(), ['needsReview', 'remaining']);
    assert.deepEqual(Object.keys(NO_SHORTCUT).sort(), ['needsReview', 'settlementStatus']);
});

check('one card replaces the other rather than adding to it', () => {
    const open = toggleKpiShortcut(NO_SHORTCUT, KPI_SHORTCUTS.remaining);

    assert.deepEqual(
        toggleKpiShortcut(open, KPI_SHORTCUTS.needsReview),
        shortcutTarget(KPI_SHORTCUTS.needsReview),
    );
});

/* ---- 1. the exact state, and only it, is active --------------------------- */

check('a card is active on its exact state, and pressing it comes back out', () => {
    for (const [name, shortcut] of ALL_CARDS) {
        const target = shortcutTarget(shortcut);

        assert.ok(isShortcutActive(target, shortcut), `${name} is not active on its own target`);
        assert.deepEqual(
            toggleKpiShortcut(target, shortcut),
            NO_SHORTCUT,
            `${name} could not be pressed off`,
        );
    }
});

check('a card is active only for the state it actually sets', () => {
    const unpaid = shortcutTarget(KPI_SHORTCUTS.remaining);

    assert.equal(isShortcutActive(unpaid, KPI_SHORTCUTS.remaining), true);
    assert.equal(isShortcutActive(unpaid, { settlement: 'paid' }), false);
    assert.equal(isShortcutActive(unpaid, KPI_SHORTCUTS.needsReview), false);
});

check('a filter chosen in the bar lights its card up', () => {
    // The card and the dropdown are one state, so an operator cannot end up
    // looking at unpaid rows with no card saying so.
    const fromTheBar: ShortcutFilters = { ...NO_SHORTCUT, settlementStatus: 'unpaid' };

    assert.equal(isShortcutActive(fromTheBar, KPI_SHORTCUTS.remaining), true);
});

/* ---- 2-4. its own field UNDER competitors is not its state ---------------- */

/**
 * Every card's field on, plus whatever else could narrow the table further.
 *
 * This is the shape the first version of this module got wrong: it read each
 * of these as "the card is already on", so a press cleared everything instead
 * of opening the rows the card counts.
 */
function crowded(over: Partial<ShortcutFilters>): ShortcutFilters {
    return {
        settlementStatus: 'paid',
        needsReview: true,
        ...over,
    };
}

check('the needs-review card is NOT active under competing drilldowns', () => {
    const state = crowded({ needsReview: true });

    assert.equal(isShortcutActive(state, KPI_SHORTCUTS.needsReview), false,
        'the card reads as active over a list smaller than its own number');
    assert.deepEqual(toggleKpiShortcut(state, KPI_SHORTCUTS.needsReview),
        shortcutTarget(KPI_SHORTCUTS.needsReview),
        'pressing it cleared everything instead of opening the queue');
});

check('the remaining card is NOT active under competing drilldowns', () => {
    const state = crowded({ settlementStatus: 'unpaid' });

    assert.equal(isShortcutActive(state, KPI_SHORTCUTS.remaining), false);
    assert.deepEqual(toggleKpiShortcut(state, KPI_SHORTCUTS.remaining),
        shortcutTarget(KPI_SHORTCUTS.remaining));
});

check('a single leftover drilldown is enough to make a card inactive', () => {
    // Not only the fully crowded case: ONE competitor is already a table the
    // card's number does not describe. The competitor was a review reason
    // until that filter was retired; the settlement drilldown carries it now.
    const nearly: ShortcutFilters = { ...shortcutTarget(KPI_SHORTCUTS.needsReview), settlementStatus: 'unpaid' };

    assert.equal(isShortcutActive(nearly, KPI_SHORTCUTS.needsReview), false);
    assert.deepEqual(toggleKpiShortcut(nearly, KPI_SHORTCUTS.needsReview),
        shortcutTarget(KPI_SHORTCUTS.needsReview));
});

/* ---- 5. the page presents from the same authority ------------------------- */

const PAGE = 'resources/js/pages/ProviderBillingPage.tsx';
const MODULE = 'resources/js/api/providerBillingShortcuts.ts';

/** Comments are stripped: both files explain these rules in prose. */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/\{\/\*[\s\S]*?\*\/\}/g, '')
        .replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

const page = withoutComments(readFileSync(PAGE, 'utf8'));

check('the KPI cards take their active state from the shortcut module', () => {
    // Behaviour and presentation from one authority. Two of them is how a card
    // ends up lit while the rows underneath it are somebody else's.
    const buttons = page.match(/pb-kpi-action\$\{[^}]*\}/g) ?? [];
    assert.equal(buttons.length, 2, `expected two shortcut cards, found ${buttons.length}`);

    for (const button of buttons) {
        assert.ok(button.includes('cardIsActive('), button);
    }

    for (const shortcut of Object.keys(KPI_SHORTCUTS)) {
        assert.ok(
            page.includes(`aria-pressed={cardIsActive(KPI_SHORTCUTS.${shortcut})}`),
            `the ${shortcut} card announces a pressed state it worked out for itself`,
        );
    }
});

check('the page states no card-active rule of its own', () => {
    // The exact comparisons that were there, and that disagreed with the
    // module the moment a second drilldown was on.
    for (const direct of [
        "settlementStatus === 'unpaid'",
        'needsReview === true',
    ]) {
        assert.ok(!page.includes(direct), `${PAGE} decides a card's state itself: ${direct}`);
    }
});

/* ---- the workspace is out of reach ---------------------------------------- */

check('no card can touch the workspace filters', () => {
    // Asserted against the source because what is being proved is an ABSENCE,
    // and absence is what exercising the functions cannot show. These four
    // define the slice the KPI was computed under; a card that cleared one
    // would open a list its own number never described.
    const source = withoutComments(readFileSync(MODULE, 'utf8'));

    for (const workspace of ['month', 'billingAccount', 'search', 'operationType']) {
        assert.ok(
            !source.includes(workspace),
            `${MODULE} names the workspace filter ${workspace}`,
        );
    }
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingShortcutContract: ok');
