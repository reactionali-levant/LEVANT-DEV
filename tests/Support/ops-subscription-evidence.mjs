/*
 * The subscription/data-block evidence builder, executed rather than read.
 *
 * Every fixture is SANITIZED: invented product ids, pool ids and block sizes
 * shaped on the structures observed in the Cyprus capture (2026-10-31) — no
 * cookie, header, token, URL or customer datum from any HAR is reproduced.
 *
 * What it must get right (the owner's acceptance bar):
 *   - a base Product ID is NEVER a unique monthly allowance;
 *   - the nominal recurring total comes from the reserved BLOCKS, with safe
 *     arithmetic (two 50 GB → 100 GB; one 500 GB → 500 GB; overflow refused);
 *   - the SAME base product with different recurring blocks is two distinct
 *     configurations; different country ids with equal blocks are equal totals;
 *   - a prorated current-cycle amount and a one-time top-up never change the
 *     nominal recurring total;
 *   - registration country is NEVER guessed from prefix/location/currency;
 *   - plan family is `unknown` on insufficient or conflicting evidence;
 *   - a scheduled next-cycle change stays separate from the active one;
 *   - failed reads are a status, never zero allowance or a fabricated family;
 *   - reason codes are codes, never URLs; legacy and enriched reports aggregate.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 * argv: <path to the extension directory>
 */
import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
await import(pathToFileURL(path.join(dir, 'ops/device-identity.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-snapshot.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-reads.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/subscription-evidence.js')).href);
const SE = globalThis.OPS_SUBSCRIPTION_EVIDENCE;
assert.ok(SE && typeof SE.build === 'function', 'subscription-evidence.js did not publish OPS_SUBSCRIPTION_EVIDENCE');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try { await fn(); passed++; console.log(`  ok   ${name}`); }
  catch (e) { failures.push(name); console.log(`  FAIL ${name}: ${e.message}`); }
}

const GB = 1_000_000_000;
const OBS = '2026-11-01T12:00:00.000Z';

// ---- sanitized fixture builders --------------------------------------------

const subRaw = (over = {}) => ({
  productId: 'cy-lp-standard',
  productDescription: 'Local Priority 100GB',
  subscriptionClass: 'priority',
  subscriptionReferenceId: 'SUB-TEST-0001',
  dataPoolId: 'DP-CY-0001',
  delayedProductId: null,
  delayedDataPoolId: null,
  consumeFromPool: true,
  active: true,
  isPaused: false,
  isSuspended: false,
  isStandby: false,
  isStandbyPending: false,
  ...over,
});

// A data-pool GET payload, the shape `DATA_POOL_URL` returns.
const poolPayload = ({ id = 'DP-CY-0001', base = 'cy-lp-standard', type = 'Priority', reserved = [], current = [], automatic = false } = {}) => ({
  content: {
    dataPoolId: id,
    productId: base,
    dataProductType: type,
    usageLimit: null,
    automaticTopUpEnabled: automatic,
    reservedDataBlocks: reserved.map((b) => ({ dataUnitType: 'Bytes', topUpProductId: b.pid, reservedUnits: b.units, dataPerTopUp: b.bytes })),
    dataBlocks: current.map((b) => ({
      dataUnitType: 'Bytes', topUpProductId: b.pid, topUpCount: b.count ?? 1, totalDataAmount: b.bytes,
      // Starlink's own value for a block that renews (it used to read
      // 'Recurring' here, a value Starlink never sends; the type now decides).
      ...(b.type === null ? {} : { dataBlockType: b.type ?? 'RecurringPerBillingCycle' }),
      // A cycle that is current at OBS (it used to end at OBS's own midnight,
      // a block already expired when the read was taken).
      startDate: b.start ?? '2026-10-21', expirationDate: b.exp ?? '2026-11-21',
      ...(b.archived ? { archivedDate: b.archived } : {}),
    })),
  },
});

// A change-options GET payload, the shape `URLS.changeOptions` returns.
const changeOptionsPayload = ({ currentId = 'cy-lp-standard', currentName = 'Local Priority', recurring = [], topUp = null, offers = [] } = {}) => ({
  content: {
    currentProduct: {
      productId: currentId,
      name: currentName,
      dataBlockProducts: {
        subscriptionProductId: currentId,
        recurringTopUpProducts: recurring.map((b) => ({ productId: b.pid, dataAmount: b.bytes })),
        overageTopUpProduct: topUp ? { productId: topUp.pid, dataAmount: topUp.bytes } : null,
      },
    },
    changeOptions: offers.map((o) => ({ productResponse: { productId: o.pid, name: o.name, description: o.desc ?? null, customerFacingPrice: o.price ?? null, isoCurrencyCode: o.currency ?? 'EUR', isStandby: false }, variants: [{ effectiveTimestamp: null, unusedDataAmount: 0 }] })),
  },
});

// ============================================================================

// (2) two reserved units × 50 GB = 100 GB nominal recurring.
await check('two 50GB reserved units derive 100GB nominal', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'ok');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
  assert.equal(ev.data_pool.nominal_recurring_total_gb, 100);
  assert.equal(ev.data_pool.nominal_total_status, 'derived');
});

// also the two-ENTRIES form (two blocks of one unit each) derives the same.
await check('two 50GB reserved entries derive 100GB nominal', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 1, bytes: 50 * GB }, { pid: 'cy-block-50gb', units: 1, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
  assert.equal(ev.data_pool.recurring_block_count, 2);
});

// (3) one reserved unit × 500 GB = 500 GB nominal recurring.
await check('one 500GB reserved unit derives 500GB nominal', () => {
  const ev = SE.build({ subscription: subRaw({ productDescription: 'Local Priority 500GB' }), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-500gb', units: 1, bytes: 500 * GB }] }), observedAt: OBS });
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 500 * GB);
  assert.equal(ev.data_pool.nominal_total_status, 'derived');
});

// (4) same base id, different recurring configs → two distinct configurations.
await check('same base product id with different blocks is two configurations', () => {
  const a = SE.build({ subscription: subRaw({ dataPoolId: 'DP-A' }), dataPoolPayload: poolPayload({ id: 'DP-A', base: 'cy-lp-standard', reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  const b = SE.build({ subscription: subRaw({ dataPoolId: 'DP-B' }), dataPoolPayload: poolPayload({ id: 'DP-B', base: 'cy-lp-standard', reserved: [{ pid: 'cy-block-500gb', units: 1, bytes: 500 * GB }] }), observedAt: OBS });
  assert.equal(a.data_pool.base_product_id, b.data_pool.base_product_id, 'same base id');
  assert.notEqual(a.data_pool.nominal_recurring_total_bytes, b.data_pool.nominal_recurring_total_bytes, 'different nominal totals');
  const agg = SE.aggregate([{ service_lines: [{ subscription_evidence: a }, { subscription_evidence: b }] }]);
  assert.equal(Object.keys(agg.by_configuration).length, 2, 'two distinct configuration keys under one base id');
});

// (5) different country product ids, equivalent configs → equal totals.
await check('different country ids with equal blocks derive equal totals', () => {
  const cy = SE.build({ subscription: subRaw({ productId: 'cy-lp-standard' }), dataPoolPayload: poolPayload({ base: 'cy-lp-standard', reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  const de = SE.build({ subscription: subRaw({ productId: 'de-lp-standard', dataPoolId: 'DP-DE-0001' }), dataPoolPayload: poolPayload({ id: 'DP-DE-0001', base: 'de-lp-standard', reserved: [{ pid: 'de-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(cy.data_pool.nominal_recurring_total_bytes, de.data_pool.nominal_recurring_total_bytes);
  assert.notEqual(cy.data_pool.base_product_id, de.data_pool.base_product_id);
});

// (6) a prorated current-cycle amount does not change nominal recurring.
await check('prorated current-cycle block does not change nominal recurring', () => {
  const ev = SE.build({
    subscription: subRaw({ productDescription: 'Local Priority 500GB' }),
    dataPoolPayload: poolPayload({
      reserved: [{ pid: 'cy-block-500gb', units: 1, bytes: 500 * GB }],
      current: [{ pid: 'cy-block-500gb', count: 1, bytes: 411290322581 }], // observed proration
    }),
    observedAt: OBS,
  });
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 500 * GB, 'nominal stays 500GB');
  const block = ev.current_cycle_blocks.blocks.find((b) => b.product_id === 'cy-block-500gb');
  assert.equal(block.bytes, 411290322581, 'current-cycle keeps the prorated amount');
  assert.equal(block.role, 'recurring', 'the recurring block is recognised by its RecurringPerBillingCycle type');
});

// (7) one-time top-ups are excluded from the recurring total and cycle sum.
await check('one-time top-up stays out of recurring total and recurring cycle sum', () => {
  const ev = SE.build({
    subscription: subRaw(),
    dataPoolPayload: poolPayload({
      reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }],
      current: [
        { pid: 'cy-block-50gb', count: 2, bytes: 100 * GB },
        { pid: 'cy-topup-1tb', count: 1, bytes: 1000 * GB, type: 'OneTimePurchase' },
      ],
    }),
    changeOptionsPayload: changeOptionsPayload({ recurring: [{ pid: 'cy-block-50gb', bytes: 50 * GB }], topUp: { pid: 'cy-topup-1tb', bytes: 1000 * GB } }),
    observedAt: OBS,
  });
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB, 'top-up not in nominal');
  const top = ev.current_cycle_blocks.blocks.find((b) => b.product_id === 'cy-topup-1tb');
  assert.equal(top.role, 'top_up', 'the top-up is identified by the catalogue');
  assert.equal(ev.current_cycle_blocks.recurring_cycle_bytes, 100 * GB, 'recurring cycle sum excludes the top-up');
});

// (8) reservedDataBlocks: a genuinely present empty array is `empty`, but an
// ABSENT or MALFORMED one is `unknown` — "reserved nothing" must not be read
// from "we did not see what it reserves". A malformed ENTRY still refuses.
await check('a present empty reserved array is empty, not a fabricated total', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [] }), observedAt: OBS });
  assert.equal(ev.data_pool.reserved_blocks_presence, 'empty');
  assert.equal(ev.data_pool.nominal_total_status, 'empty');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, null);
});
await check('an ABSENT reserved-blocks key is unknown, never empty', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] });
  delete payload.content.reservedDataBlocks; // the key is not present at all
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.data_pool.reserved_blocks_presence, 'absent');
  assert.equal(ev.data_pool.nominal_total_status, 'unknown', 'absence is not "reserved nothing"');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, null);
});
await check('a MALFORMED (non-array) reserved-blocks value is unknown, never empty', () => {
  const payload = poolPayload({ reserved: [] });
  payload.content.reservedDataBlocks = 'oops'; // present but not an array
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.data_pool.reserved_blocks_presence, 'malformed');
  assert.equal(ev.data_pool.nominal_total_status, 'unknown');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, null);
});
await check('malformed reserved block refuses the pool, inventing no total', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] });
  delete payload.content.reservedDataBlocks[0].reservedUnits; // malformed
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.data_pool.status, 'unreadable');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, null, 'no total on an unreadable collection');
});
await check('derive marks an incomplete block set without a total', () => {
  const r = SE.deriveNominalRecurring([{ product_id: 'cy-block-50gb', units: null, unit_bytes: 50 * GB }]);
  assert.equal(r.status, 'incomplete');
  assert.equal(r.nominal_total_bytes, null);
});

// (9) invalid/overflowing quantities refused.
await check('overflowing recurring total is refused, not emitted', () => {
  const r = SE.deriveNominalRecurring([{ product_id: 'cy-block-x', units: 10000, unit_bytes: 1e15 }]);
  assert.equal(r.status, 'overflow');
  assert.equal(r.nominal_total_bytes, null);
});
await check('invalid counts are treated as missing, not zero', () => {
  const r = SE.deriveNominalRecurring([{ product_id: 'cy-block-x', units: -1, unit_bytes: 50 * GB }]);
  assert.equal(r.status, 'incomplete');
});

// (10)/(12)/(17) failed and refused reads are a status, never a total.
await check('a data-pool id mismatch is an error, with no evidence crossing over', () => {
  const ev = SE.build({ subscription: subRaw({ dataPoolId: 'DP-REQUESTED' }), poolId: 'DP-REQUESTED', dataPoolPayload: poolPayload({ id: 'DP-OTHER' }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'error');
  assert.equal(ev.data_pool.reason, 'data_pool_mismatch');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, undefined);
});
await check('a failed pool read is unavailable, not zero allowance', () => {
  const ev = SE.build({ subscription: subRaw(), poolId: 'DP-CY-0001', dataPoolStatus: { status: 'unavailable', reason: 'timeout' }, observedAt: OBS });
  assert.equal(ev.data_pool.status, 'unavailable');
  assert.equal(ev.data_pool.reason, 'timeout');
  assert.equal(ev.current_cycle_blocks.status, 'unavailable');
});
await check('a 403 change-options read never invalidates the rest', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), changeOptionsStatus: { status: 'error', reason: 'http_403' }, observedAt: OBS });
  assert.equal(ev.change_options.status, 'error');
  assert.equal(ev.change_options.reason, 'http_403');
  assert.equal(ev.data_pool.status, 'ok', 'the pool evidence survives a failed change-options');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
});
await check('a too-large pool is refused, never truncated into a confident total', () => {
  const reserved = Array.from({ length: 21 }, (_, i) => ({ pid: `cy-block-${i}`, units: 1, bytes: 50 * GB }));
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'unreadable');
  assert.equal(ev.data_pool.reason, 'data_pool_too_large');
});

// (13) unknown / conflicting plan family.
await check('insufficient evidence yields unknown plan family', () => {
  const r = SE.classifyFamily({ productDescription: 'Fixed Standard', subscriptionClass: 'fixed' });
  assert.equal(r.value, 'unknown');
  assert.equal(r.confidence, 'unknown');
  assert.equal(r.reason, 'no_signal');
});
await check('conflicting signals yield unknown, never a fabricated family', () => {
  const r = SE.classifyFamily({ productDescription: 'Local Priority and Global Priority bundle' });
  assert.equal(r.value, 'unknown');
  assert.equal(r.reason, 'conflicting_signals');
});
await check('a single clear family signal is inferred, never proven from a name', () => {
  const r = SE.classifyFamily({ productDescription: 'Local Priority 100GB' });
  assert.equal(r.value, 'local_priority');
  assert.equal(r.confidence, 'inferred');
});

// (14) registration country never guessed.
await check('registration country is unknown without an authoritative field', () => {
  const ev = SE.build({ subscription: subRaw({ productId: 'cy-lp-standard' }), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.registration_country.value, null, 'never inferred from the cy- prefix');
  assert.equal(ev.registration_country.status, 'unknown');
  assert.equal(ev.registration_country.reason, 'no_authoritative_registration_field');
});
await check('registration country is set only from an authoritative field', () => {
  const ev = SE.build({ subscription: subRaw(), registration: { code: 'cy', source: 'account.registeredCountryCode' }, observedAt: OBS });
  assert.equal(ev.registration_country.value, 'CY');
  assert.equal(ev.registration_country.status, 'ok');
});

// (15) scheduled next-cycle change stays separate from the active one.
await check('a scheduled next-cycle change is kept separate from the active subscription', () => {
  const ev = SE.build({ subscription: subRaw({ productId: 'cy-lp-standard', delayedProductId: 'cy-lp-premium', delayedDataPoolId: 'DP-CY-NEXT' }), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.current.product_id, 'cy-lp-standard', 'the active product is the current one, not the scheduled one');
  assert.equal(ev.scheduled_change.has_scheduled_change, true);
  assert.equal(ev.scheduled_change.delayed_product_id, 'cy-lp-premium');
  assert.equal(ev.scheduled_change.future_capacity_status, 'unknown', 'the future block config is not read or inferred');
  assert.equal(ev.scheduled_change.effective_at, null, 'no effective date inferred without evidence');
});

// (16) provenance: source, timestamp present; product name only from change-options.
await check('provenance carries observed_at, sources, and a name only from change-options', () => {
  const ev = SE.build({
    subscription: subRaw(),
    dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }),
    changeOptionsPayload: changeOptionsPayload({ currentId: 'cy-lp-standard', currentName: 'Local Priority 100GB' }),
    observedAt: OBS,
  });
  assert.equal(ev.observed_at, OBS);
  assert.equal(ev.data_pool.source, 'data_pool');
  assert.equal(ev.change_options.source, 'change_options');
  assert.equal(ev.current.product_name, 'Local Priority 100GB');
  assert.equal(ev.current.product_name_source, 'change_options');
});
await check('no product name is substituted for a missing one when change-options is off', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.current.product_name, null);
  assert.equal(ev.change_options.status, 'not_collected');
  assert.equal(ev.current.product_id, 'cy-lp-standard', 'the id is still present; description never fills in for a name');
});

// change-options bound to the line: a foreign current product is refused.
await check('change-options for another product is refused, offers withheld', () => {
  const ev = SE.build({ subscription: subRaw({ productId: 'cy-lp-standard' }), changeOptionsPayload: changeOptionsPayload({ currentId: 'xx-foreign-product' }), observedAt: OBS });
  assert.equal(ev.change_options.status, 'error');
  assert.equal(ev.change_options.reason, 'change_options_identity_mismatch');
});

// Binding cannot be bypassed: a missing line product id, or a missing document
// current product, is `unverified` — never a trusted `ok` carrying a name/offers.
await check('a missing LINE product id yields unverified change-options, no trusted name', () => {
  const ev = SE.build({ subscription: subRaw({ productId: null }), changeOptionsPayload: changeOptionsPayload({ currentId: 'cy-lp-standard' }), observedAt: OBS });
  assert.equal(ev.change_options.status, 'unverified');
  assert.equal(ev.change_options.reason, 'line_product_unknown');
  assert.equal(ev.change_options.current_product ?? null, null, 'no current_product attached');
  assert.equal(ev.current.product_name, null, 'no name trusted onto the active subscription');
});
await check('a missing DOCUMENT current product yields unverified, not ok', () => {
  const ev = SE.build({ subscription: subRaw({ productId: 'cy-lp-standard' }), changeOptionsPayload: { content: { changeOptions: [] } }, observedAt: OBS });
  assert.equal(ev.change_options.status, 'unverified');
  assert.equal(ev.change_options.reason, 'change_options_current_unknown');
  assert.equal(ev.current.product_name, null);
});

// Active A, delayed B, change-options identifying B: B's name and top-up must
// NOT land on A's current-subscription fields; they are the SCHEDULED product.
await check('a delayed-only change-options match names the scheduled product, never the active fields', () => {
  const ev = SE.build({
    subscription: subRaw({ productId: 'cy-lp-active', delayedProductId: 'cy-lp-delayed' }),
    changeOptionsPayload: changeOptionsPayload({ currentId: 'cy-lp-delayed', currentName: 'Local Priority 500GB', topUp: { pid: 'cy-topup-1tb', bytes: 1000 * GB } }),
    observedAt: OBS,
  });
  assert.equal(ev.change_options.status, 'ok');
  assert.equal(ev.change_options.matched, 'delayed');
  // Active current-subscription fields keep A; B's name/top-up never attach.
  assert.equal(ev.current.product_id, 'cy-lp-active');
  assert.equal(ev.current.product_name, null, 'the delayed product B does not name the active subscription A');
  assert.equal(ev.change_options.current_product ?? null, null);
  assert.equal(ev.change_options.top_up_product_id ?? null, null, 'B top-up is not applied to A');
  // The scheduled change carries B's name, with scheduled provenance.
  assert.equal(ev.scheduled_change.delayed_product_id, 'cy-lp-delayed');
  assert.equal(ev.scheduled_change.delayed_product_name, 'Local Priority 500GB');
  assert.equal(ev.scheduled_change.delayed_product_name_source, 'change_options');
});
await check('an active change-options match names the active subscription and its top-up', () => {
  const ev = SE.build({
    subscription: subRaw({ productId: 'cy-lp-active' }),
    changeOptionsPayload: changeOptionsPayload({ currentId: 'cy-lp-active', currentName: 'Local Priority 100GB', topUp: { pid: 'cy-topup-1tb', bytes: 1000 * GB } }),
    observedAt: OBS,
  });
  assert.equal(ev.change_options.matched, 'active');
  assert.equal(ev.current.product_name, 'Local Priority 100GB');
  assert.equal(ev.change_options.top_up_product_id, 'cy-topup-1tb');
  assert.equal(ev.scheduled_change.delayed_product_name ?? null, null);
});

// a line without a subscription is not applicable, not an invented record.
await check('a line with no subscription is not_applicable', () => {
  const ev = SE.build({ subscription: null, observedAt: OBS });
  assert.equal(ev.enrichment_status, 'not_applicable');
});

// (19)/(20) purity and no leak: reason codes are codes, never URLs or tokens.
await check('every reason code is a safe code, never a URL or token', () => {
  const samples = [
    SE.build({ subscription: subRaw({ dataPoolId: 'DP-REQ' }), poolId: 'DP-REQ', dataPoolPayload: poolPayload({ id: 'DP-OTHER' }), observedAt: OBS }),
    SE.build({ subscription: subRaw(), poolId: 'DP-CY-0001', dataPoolStatus: { status: 'error', reason: 'http_500' }, observedAt: OBS }),
  ];
  const codes = [];
  for (const ev of samples) {
    if (ev.data_pool && ev.data_pool.reason) codes.push(ev.data_pool.reason);
    if (ev.change_options && ev.change_options.reason) codes.push(ev.change_options.reason);
  }
  assert.ok(codes.length > 0, 'expected some reason codes to check');
  for (const c of codes) assert.match(c, /^[a-z0-9_]+$/, `reason "${c}" is not a bare code`);
});

// (23) legacy and enriched reports aggregate together; unknown never dropped.
await check('aggregation counts legacy and enriched lines without fabricating evidence', () => {
  const enriched = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), observedAt: OBS });
  const legacyReport = { report_version: 1, service_lines: [{ service_line_number: 'SL-LEGACY', subscription: { product_id: 'cy-lp-standard' } }] };
  const newReport = { report_version: 1, service_lines: [{ service_line_number: 'SL-NEW', subscription_evidence: enriched }] };
  const agg = SE.aggregate([legacyReport, newReport]);
  assert.equal(agg.lines_total, 2);
  assert.equal(agg.enrichment.collected, 1);
  assert.equal(agg.enrichment.not_collected, 1, 'the legacy line is counted, not dropped');
  assert.equal(agg.registration_country.unknown, 2, 'both lines count as unknown country, none dropped from the denominator');
  assert.ok(Object.keys(agg.by_configuration).length >= 1);
});

// (24) a nonempty but MALFORMED dataPoolId means a pool WAS named and could not
// be read — it must be `unreadable`, never collapse to "this line has no pool".
// A genuinely absent/empty id stays `not_applicable`. No read is issued either
// way (no dataPoolPayload is passed), matching the door, which never calls
// getDataPool when poolIdOf() returns null.
await check('a nonempty malformed dataPoolId is unreadable, not no_data_pool', () => {
  const ev = SE.build({ subscription: subRaw({ dataPoolId: 'has spaces!!' }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'unreadable');
  assert.equal(ev.data_pool.reason, 'malformed_data_pool_id');
  assert.equal(ev.data_pool.data_pool_id ?? null, null, 'an invalid id is never echoed as a read target');
});
await check('a non-string dataPoolId value is unreadable, not no_data_pool', () => {
  const ev = SE.build({ subscription: subRaw({ dataPoolId: 12345 }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'unreadable');
  assert.equal(ev.data_pool.reason, 'malformed_data_pool_id');
});
await check('a genuinely absent dataPoolId stays not_applicable (control)', () => {
  const ev = SE.build({ subscription: subRaw({ dataPoolId: null }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'not_applicable');
  assert.equal(ev.data_pool.reason, 'no_data_pool');
});
await check('a blank/empty dataPoolId is no pool, not malformed (control)', () => {
  const ev = SE.build({ subscription: subRaw({ dataPoolId: '   ' }), observedAt: OBS });
  assert.equal(ev.data_pool.status, 'not_applicable');
  assert.equal(ev.data_pool.reason, 'no_data_pool');
});
await check('dataPoolIdPresence tells absent from malformed from valid', () => {
  assert.equal(SE.dataPoolIdPresence({ dataPoolId: 'DP-CY-0001' }), 'valid');
  assert.equal(SE.dataPoolIdPresence({ dataPoolId: 'bad id!' }), 'malformed');
  assert.equal(SE.dataPoolIdPresence({ dataPoolId: 12345 }), 'malformed');
  assert.equal(SE.dataPoolIdPresence({ dataPoolId: '' }), 'absent');
  assert.equal(SE.dataPoolIdPresence({ dataPoolId: null }), 'absent');
  assert.equal(SE.dataPoolIdPresence({}), 'absent');
});
// Regression: presence and extraction share ONE normalization rule, so a
// padded-but-valid id is neither "valid-but-null" (a false no_data_pool) nor
// read against its un-normalized form.
await check('poolIdOf and dataPoolIdPresence agree on a padded valid id', () => {
  const sub = { dataPoolId: '  DP-CY-0001  ' };
  assert.equal(SE.dataPoolIdPresence(sub), 'valid');
  assert.equal(SE.poolIdOf(sub), 'DP-CY-0001', 'poolIdOf normalizes the same way presence validates');
});
await check('a padded-but-valid dataPoolId is normalized and read, not no_data_pool', () => {
  const ev = SE.build({
    subscription: subRaw({ dataPoolId: '  DP-CY-0001  ' }),
    dataPoolPayload: poolPayload({ id: 'DP-CY-0001', reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }),
    observedAt: OBS,
  });
  assert.equal(ev.data_pool.status, 'ok', 'the padded id is trimmed and the pool is read');
  assert.equal(ev.data_pool.data_pool_id, 'DP-CY-0001');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
  assert.equal(ev.raw_subscription_metadata.data_pool_id, 'DP-CY-0001', 'extraction agrees with presence on the trimmed id');
});

// (25) current-cycle dataBlocks presence is read from the RAW payload, because
// the shared parser refuses absent/non-array and malformed collections. They
// stay unknown, while explicit [] remains a readable empty cycle. Valid recurring
// facts survive an unreadable current collection.
// The recurring/nominal evidence is independent and survives all of these.
await check('an explicit empty dataBlocks is a readable empty cycle (control)', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }], current: [] }), observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.status, 'ok');
  assert.equal(ev.current_cycle_blocks.current_blocks_presence, 'empty');
  assert.equal(ev.current_cycle_blocks.block_count, 0);
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB, 'recurring evidence preserved');
});
await check('an ABSENT dataBlocks key is unknown current-cycle, not an empty collection', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }], current: [] });
  delete payload.content.dataBlocks; // the key is not present at all
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.status, 'unknown');
  assert.equal(ev.current_cycle_blocks.current_blocks_presence, 'absent');
  assert.equal(ev.current_cycle_blocks.reason, 'current_blocks_unreadable');
  assert.equal(ev.current_cycle_blocks.block_count ?? null, null, 'no block count invented for an unread cycle');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB, 'recurring evidence independent of the current cycle');
});
await check('a non-array dataBlocks value is unknown current-cycle, never empty', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }], current: [] });
  payload.content.dataBlocks = 'oops'; // present but not an array
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.status, 'unknown');
  assert.equal(ev.current_cycle_blocks.current_blocks_presence, 'malformed');
  assert.equal(ev.data_pool.status, 'ok', 'the pool itself is still readable');
});
await check('mixed valid + malformed dataBlocks is unknown, never a trusted subset', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }], current: [{ pid: 'cy-block-50gb', count: 1, bytes: 50 * GB }] });
  payload.content.dataBlocks.push(null); // a malformed entry that refuses this collection
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.status, 'unknown');
  assert.equal(ev.current_cycle_blocks.current_blocks_presence, 'present_with_malformed');
  assert.equal(ev.current_cycle_blocks.reason, 'current_blocks_unreadable');
  assert.equal(ev.current_cycle_blocks.block_count, undefined, 'no partial list presented as a complete cycle');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB, 'recurring/nominal preserved');
});
await check('a present non-empty valid dataBlocks is a readable ok cycle (control)', () => {
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }], current: [{ pid: 'cy-block-50gb', count: 1, bytes: 50 * GB }] }), observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.status, 'ok');
  assert.equal(ev.current_cycle_blocks.current_blocks_presence, 'present');
  assert.equal(ev.current_cycle_blocks.block_count, 1);
});
await check('currentBlocksPresence distinguishes empty, present, malformed, absent', () => {
  assert.equal(SE.currentBlocksPresence({ dataBlocks: [] }), 'empty');
  assert.equal(SE.currentBlocksPresence({ dataBlocks: [{ topUpProductId: 'cy-block-50gb' }] }), 'present');
  assert.equal(SE.currentBlocksPresence({ dataBlocks: [{}, null] }), 'present_with_malformed');
  assert.equal(SE.currentBlocksPresence({ dataBlocks: 'x' }), 'malformed');
  assert.equal(SE.currentBlocksPresence({ dataBlocks: null }), 'absent');
  assert.equal(SE.currentBlocksPresence({}), 'absent');
});

// ============================================================================

await check('a stale requested pool cannot override current subscription identity', () => {
  const ev = SE.build({ subscription: subRaw(), poolId: 'DP-OLD', dataPoolPayload: poolPayload({ id: 'DP-OLD' }) });
  assert.equal(ev.data_pool.status, 'error');
  assert.equal(ev.data_pool.reason, 'data_pool_mismatch');
});
await check('same delayed base SKU never binds future offers to current capacity', () => {
  const ev = SE.build({ subscription: subRaw({ delayedProductId: 'cy-lp-standard', delayedDataPoolId: 'DP-FUTURE' }), dataPoolPayload: poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }] }), changeOptionsPayload: changeOptionsPayload() });
  assert.equal(ev.change_options.status, 'unverified');
  assert.equal(ev.current.product_name, null);
  assert.equal(ev.scheduled_change.has_scheduled_change, true);
  assert.equal(ev.scheduled_change.future_capacity_status, 'unknown');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
});
await check('zero quantity is preserved and unknown units cannot manufacture a total', () => {
  const payload = poolPayload({ reserved: [{ pid: 'cy-block-50gb', units: 0, bytes: 50 * GB }] });
  const ev = SE.build({ subscription: subRaw(), dataPoolPayload: payload });
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 0);
  assert.equal(ev.data_pool.recurring_blocks[0].units, 0);
  payload.content.reservedDataBlocks[0].dataUnitType = 'GB';
  const unknown = SE.build({ subscription: subRaw(), dataPoolPayload: payload });
  assert.equal(unknown.data_pool.nominal_total_status, 'incomplete');
  assert.equal(unknown.data_pool.nominal_recurring_total_bytes, null);
  assert.equal(SE.deriveNominalRecurring(null).status, 'unknown');
});
await check('equal totals retain SKU identity and duplicate rows normalize by quantity', () => {
  const ev = (reserved) => SE.build({ subscription: subRaw(), dataPoolPayload: poolPayload({ reserved }) });
  const a = ev([{ pid: 'cy-block-50gb', units: 2, bytes: 50 * GB }]);
  const b = ev([{ pid: 'cy-block-100gb', units: 1, bytes: 100 * GB }]);
  const duplicate = ev([{ pid: 'cy-block-50gb', units: 1, bytes: 50 * GB }, { pid: 'cy-block-50gb', units: 1, bytes: 50 * GB }]);
  const agg = SE.aggregate([{ service_lines: [a, b, duplicate].map((subscription_evidence) => ({ subscription_evidence })) }]);
  assert.deepEqual(Object.values(agg.by_configuration).sort(), [1, 2]);
});
// (2026-11-10, observed) «add to current cycle» 50 → 100 GB: one 50 GB block
// renews, ANOTHER of the same id is a one-off, two are reserved for next
// cycle, usageLimit 100 GB. The same SKU must never be counted twice.
const B50 = 'cy-consumer-local-priority-50gb-data-block';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const cycleCase = (reserved, current, usageLimit = null) => {
  const payload = poolPayload({ base: 'cy-consumer-local-priority-terminal-access-fee', type: 'Land', reserved, current });
  payload.content.usageLimit = usageLimit;
  return SE.build({ subscription: subRaw({ productId: 'cy-consumer-local-priority-terminal-access-fee' }), dataPoolPayload: payload, observedAt: OBS });
};
await check('the observed add-to-current-cycle keeps current capacity, current recurring and next configuration apart', () => {
  const ev = cycleCase(
    [{ pid: B50, units: 2, bytes: 50 * GB }, { pid: B500, units: 0, bytes: 500 * GB }],
    [{ pid: B50, count: 1, bytes: 50 * GB, type: 'RecurringPerBillingCycle', exp: '2026-12-05' },
      { pid: B50, count: 1, bytes: 50 * GB, type: 'OneTimePurchase', start: '2026-11-11', exp: '2026-12-05' }],
    100 * GB,
  );
  const c = ev.current_cycle_blocks;
  assert.deepEqual(c.blocks.map((b) => b.role), ['recurring', 'one_time'], 'the same SKU, told apart by its type');
  assert.equal(c.recurring_cycle_bytes, 50 * GB, 'current recurring is the one renewing block, not both');
  assert.deepEqual(c.recurring_cycle_units, { [B50]: 1 });
  assert.equal(c.one_time_cycle_bytes, 50 * GB);
  assert.equal(c.cycle_total_bytes, 100 * GB, 'current capacity holds both, once each');
  assert.equal(ev.data_pool.usage_limit_bytes, 100 * GB, "Starlink's own capacity stays beside it");
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB, 'the next configuration is the reserved 2 × 50 GB');
  assert.equal(c.monthly_change_pending, true, 'what renews now differs from what is reserved');
});
await check('a one-off purchase beside an unchanged reservation is no pending change', () => {
  const c = cycleCase([{ pid: B50, units: 1, bytes: 50 * GB }],
    [{ pid: B50, count: 1, bytes: 50 * GB }, { pid: B50, count: 1, bytes: 50 * GB, type: 'OneTimePurchase' }]).current_cycle_blocks;
  assert.equal(c.recurring_cycle_bytes, 50 * GB);
  assert.equal(c.one_time_cycle_bytes, 50 * GB);
  assert.equal(c.monthly_change_pending, false);
});
await check('a change reserved for the next cycle alone is pending, with nothing one-off', () => {
  const c = cycleCase([{ pid: B50, units: 2, bytes: 50 * GB }], [{ pid: B50, count: 1, bytes: 50 * GB }]).current_cycle_blocks;
  assert.equal(c.recurring_cycle_bytes, 50 * GB);
  assert.equal(c.one_time_cycle_bytes, null, 'no one-off block is invented');
  assert.equal(c.monthly_change_pending, true);
});
await check('a block with no type, or an unseen type, is unknown and decides nothing', () => {
  for (const type of [null, 'Promotional']) {
    const c = cycleCase([{ pid: B50, units: 1, bytes: 50 * GB }], [{ pid: B50, count: 1, bytes: 50 * GB, type }]).current_cycle_blocks;
    assert.equal(c.blocks[0].role, 'unknown', String(type));
    assert.equal(c.recurring_cycle_bytes, null, 'an unknown block is never summed as recurring');
    assert.equal(c.monthly_change_pending, null, 'no pending verdict on an unknown block');
    assert.equal(c.has_unknown_role, true);
  }
});
await check('a malformed reservation beside a readable cycle is no pending change', () => {
  const payload = poolPayload({ base: 'cy-consumer-local-priority-terminal-access-fee', type: 'Land', current: [{ pid: B50, count: 1, bytes: 50 * GB }] });
  payload.content.reservedDataBlocks = 'garbage';
  const ev = SE.build({ subscription: subRaw({ productId: 'cy-consumer-local-priority-terminal-access-fee' }), dataPoolPayload: payload, observedAt: OBS });
  assert.equal(ev.current_cycle_blocks.recurring_cycle_bytes, 50 * GB, 'the cycle itself is still read');
  assert.equal(ev.current_cycle_blocks.monthly_change_pending, null, 'nobody read the reservation, so nothing is pending');
});
await check("a previous cycle's block left unarchived is expired, never summed into this cycle", () => {
  const c = cycleCase([{ pid: B50, units: 1, bytes: 50 * GB }], [
    { pid: B50, count: 1, bytes: 50 * GB, exp: '2026-10-21' },
    { pid: B50, count: 1, bytes: 50 * GB },
  ]).current_cycle_blocks;
  assert.deepEqual(c.blocks.map((b) => b.role), ['expired', 'recurring']);
  assert.equal(c.recurring_cycle_bytes, 50 * GB, 'what renews is counted once');
  assert.equal(c.cycle_total_bytes, 50 * GB);
  assert.equal(c.monthly_change_pending, false);
});
await check("Starlink's type is the authority: a block typed recurring renews, whatever its id", () => {
  const cycle = SE.classifyCycleBlocks([{ product_id: 'cy-topup', bytes: 50 * GB, count: 1, type: 'RecurringPerBillingCycle' }], 'cy-topup', [], null);
  assert.equal(cycle.blocks[0].role, 'recurring');
});
await check('an unread reservation makes no pending claim, and nothing renewing says nothing either', () => {
  const unread = SE.classifyCycleBlocks([{ product_id: B50, bytes: 50 * GB, count: 1, type: 'RecurringPerBillingCycle' }], null, null, null);
  assert.equal(unread.monthly_change_pending, null, 'an unread reservation is not an empty one');
  const paused = SE.classifyCycleBlocks([], null, [{ product_id: B50, units: 1, unit_bytes: 50 * GB }], null);
  assert.equal(paused.monthly_change_pending, null, 'a paused line with no blocks is no pending change');
});
await check('known one-time top-up wins over overlapping recurring SKU', () => {
  const cycle = SE.classifyCycleBlocks([{ product_id: 'cy-block-50gb', bytes: 50 * GB, count: 1 }], 'cy-block-50gb', [{ product_id: 'cy-block-50gb', units: 1, unit_bytes: 50 * GB }], null);
  assert.equal(cycle.blocks[0].role, 'top_up');
  assert.equal(cycle.recurring_cycle_bytes, null);
});

await check('unreported or malformed scheduled IDs are unknown, never explicit no schedule', () => {
  for (const key of ['delayedProductId', 'delayedDataPoolId']) {
    for (const value of [undefined, false, 42, {}, [], ' ', 'bad id!', 'https://evil.example/id']) {
      const subscription = subRaw();
      if (value === undefined) delete subscription[key];
      else subscription[key] = value;
      const ev = SE.build({ subscription });
      assert.equal(ev.scheduled_change.has_scheduled_change, null);
      assert.equal(ev.scheduled_change.status, 'unknown');
      assert.equal(ev.scheduled_change.future_capacity_status, 'unknown');
      assert.equal(ev.scheduled_change.delayed_product_id, null);
      assert.equal(ev.scheduled_change.delayed_data_pool_id, null);
    }
  }
});
await check('only both explicit empty future IDs prove no scheduled change', () => {
  for (const product of [null, '']) for (const pool of [null, '']) {
    const ev = SE.build({ subscription: subRaw({ delayedProductId: product, delayedDataPoolId: pool }) });
    assert.equal(ev.scheduled_change.has_scheduled_change, false);
    assert.equal(ev.scheduled_change.status, 'ok');
    assert.equal(ev.scheduled_change.future_capacity_status, 'not_applicable');
  }
});
await check('either valid future ID proves a schedule despite the other being unknown', () => {
  for (const future of [{ delayedProductId: 'cy-lp-standard', delayedDataPoolId: undefined }, { delayedProductId: undefined, delayedDataPoolId: 'DP-FUTURE' }]) {
    const ev = SE.build({ subscription: subRaw(future) });
    assert.equal(ev.scheduled_change.has_scheduled_change, true);
    assert.equal(ev.scheduled_change.status, 'ok');
    assert.equal(ev.scheduled_change.future_capacity_status, 'unknown');
  }
});

if (failures.length) { console.error('FAILED: ' + failures.join(', ')); process.exit(1); }
console.log(`\n${passed} cases passed`);
