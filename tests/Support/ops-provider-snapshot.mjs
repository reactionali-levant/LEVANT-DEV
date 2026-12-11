/*
 * The provider snapshot builder, executed rather than read.
 *
 * What it must get right is a mapping and a distinction: which provider field
 * lands where (`serialNumber` is the KIT), and "the read FAILED" versus "the
 * provider reported nothing". Both stay green under structural assertions
 * while being wrong, so the shipped module runs here under Node against
 * fixtures shaped like the live responses verified on 2026-09-26.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['ops/account-context.js', 'ops/device-identity.js', 'ops/provider-snapshot.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const P = globalThis.OPS_PROVIDER_SNAPSHOT;
assert.ok(P, 'provider-snapshot.js did not publish OPS_PROVIDER_SNAPSHOT');

const failures = [];
let passed = 0;

async function check(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
}

const SL = 'SL-6230001-80';
const ACC = 'ACC-8550001-11111-12';

const serviceLine = (overrides = {}) => ({
  content: {
    accountReferenceId: ACC,
    userTerminals: [{
      dishSerialNumber: 'M1HT12345678ABC',
      serialNumber: 'KIT406770602WWC',
      userTerminalId: '2130880c-80616403-d992e656',
      active: true,
    }],
    subscription: {
      productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
      productDescription: 'Roam - Unlimited',
      dataPoolId: null, delayedDataPoolId: null, delayedProductId: null,
      active: true,
      isSuspended: false,
      isPaused: false,
      isStandby: false,
      isStandbyPending: false,
      // The provider's price is in the document and must never be carried.
      recurringPrice: { amount: 95, currency: 'EUR' },
    },
    ...overrides,
  },
});

const contactRows = (rows) => ({ content: rows });
const liveRow = {
  accountNumber: ACC,
  accountName: 'CUSTOMER NAME',
  billingDayOfMonth: 13,
  previousDueDate: '2026-09-13',
  nextDueDate: '2026-10-13',
};

const contacts = {
  content: {
    results: [
      { email: 'BG-13@shamstar.site', roles: [1004] },
      { email: 'person@gmail.com', roles: [1] },
    ],
  },
};

/** A reader over fixtures; an Error value in the map is thrown, like apiGet does. */
function reader(overrides = {}) {
  const calls = [];
  const map = {
    '/api/auth-rp/auth/user': { email: 'ahmadsham271@shamstar.site', name: 'Ahmad Employee' },
    '/api/auth/auth/user': { email: 'ahmadsham271@shamstar.site' },
    '/api/accounts/v3/accounts/contact': contactRows([liveRow]),
    '/api/webagg/v3/accounts/contacts?page=0&limit=100': contacts,
    // No hold on the account (0.22.0); a test that wants one overrides it.
    [`/api/accounts/v1/accounts/${ACC}/active-suspension-categories`]: { content: { activeSuspensionCategories: [] } },
    ...overrides,
  };
  const get = async (url) => {
    calls.push(url);
    if (!(url in map)) throw new Error('HTTP 404');
    const value = map[url];
    if (value instanceof Error) throw value;
    return value;
  };
  return { get, calls };
}

const run = (overrides = {}, line = serviceLine(), input = {}) => {
  const r = reader(overrides);
  const getServiceLine = async (sl) => {
    r.calls.push('service-line:' + sl);
    if (line instanceof Error) throw line;
    return line;
  };
  return P.collect({
    get: r.get,
    getServiceLine,
    href: 'https://www.starlink.com/account/home',
    serviceLineId: SL,
    operationId: '6f1c2d3e-4b5a-4c6d-8e7f-001122334455',
    extensionVersion: '0.6.0',
    observedAt: '2026-09-26T10:00:00.000Z',
    ...input,
  }).then((snapshot) => ({ snapshot, calls: r.calls }));
};

const FORBIDDEN = [
  'levent_account_number', 'account_number', 'starlink_account_id', 'device_type', 'financial_value_amount',
  'financial_status', 'package', 'service_status', 'provider_alias', 'classification_id', 'entity_id',
  'distribution_place_id', 'allocation_status', 'availability_status', 'billing_account',
  'billing_account_to_write', 'outcome', 'mode',
];

function keysOf(value, out = []) {
  if (value && typeof value === 'object') {
    for (const [k, v] of Object.entries(value)) {
      if (!Array.isArray(value)) out.push(k);
      keysOf(v, out);
    }
  }
  return out;
}

await check('the live-verified account becomes the raw snapshot, field for field', async () => {
  const { snapshot } = await run();
  assert.deepEqual(snapshot, {
    snapshot_version: 1,
    client_operation_id: '6f1c2d3e-4b5a-4c6d-8e7f-001122334455',
    extension_version: '0.6.0',
    observed_at: '2026-09-26T10:00:00.000Z',
    account: { provider_account_reference: ACC, account_name: 'CUSTOMER NAME', account_name_source: 'provider_account' },
    alias_evidence: [
      { source: 'auth_rp_user', email: 'ahmadsham271@shamstar.site' },
      { source: 'auth_user', email: 'ahmadsham271@shamstar.site' },
    ],
    service_line: {
      service_line_id: SL,
      account_reference_id: ACC,
      terminal_status: 'selected',
      terminal: {
        dish_serial_number: 'M1HT12345678ABC',
        kit_number: 'KIT406770602WWC',
        user_terminal_id: '2130880c-80616403-d992e656',
      },
      subscription: {
        product_id: 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
        product_description: 'Roam - Unlimited',
        subscription_reference_id: null, delayed_product_id: null,
        active: true,
        is_suspended: false,
        is_paused: false,
        is_standby: false,
        is_standby_pending: false,
        // Asked of every line (0.16.0): a Roam line has no pool.
        data_pool_id: null,
        delayed_data_pool_id: null,
        consume_from_pool: null,
      },
    },
    billing: { account_reference: ACC, billing_day_of_month: 13, previous_due_date: '2026-09-13', next_due_date: '2026-10-13' },
    billing_contacts: { mailboxes: ['bg-13@shamstar.site'] },
    // The account's suspension categories, read whole: none held (0.22.0).
    suspensions: { categories: [], read_error: null },
    data_pool: null,
    read_errors: [],
  });
});

await check('no server-derived key appears anywhere in the snapshot', async () => {
  const { snapshot } = await run();
  const leaked = keysOf(snapshot).filter((k) => FORBIDDEN.includes(k));
  assert.deepEqual(leaked, []);
  // Nor the provider's price, which is in the document it read.
  assert.ok(!JSON.stringify(snapshot).includes('95'), 'the recurring price reached the snapshot');
});

await check('serialNumber is the KIT and dishSerialNumber the serial', async () => {
  const { snapshot } = await run();
  assert.equal(snapshot.service_line.terminal.kit_number, 'KIT406770602WWC');
  assert.equal(snapshot.service_line.terminal.dish_serial_number, 'M1HT12345678ABC');
});

await check('a failed service-line read is a read error, never an empty device', async () => {
  const { snapshot } = await run({}, new Error('HTTP 503'));
  assert.equal(snapshot.service_line, null);
  assert.deepEqual(snapshot.read_errors, [{ source: 'service_line', reason: 'http_503' }]);
});

await check('no service line on the page is a read error', async () => {
  const { snapshot, calls } = await run({}, serviceLine(), { serviceLineId: null });
  assert.equal(snapshot.service_line, null);
  assert.deepEqual(snapshot.read_errors, [{ source: 'service_line', reason: 'service_line_not_found' }]);
  assert.ok(!calls.some((c) => c.startsWith('service-line:')));
});

await check('unreadable subscription flags stay null — never false', async () => {
  const { snapshot } = await run({}, serviceLine({ subscription: { productId: null, active: 'yes', isSuspended: undefined } }));
  assert.deepEqual(snapshot.service_line.subscription, {
    product_id: null, product_description: null, subscription_reference_id: null, active: null, is_suspended: null, is_paused: null,
    is_standby: null, is_standby_pending: null, consume_from_pool: null,
  });
});

await check('a line in Standby is reported raw, as Starlink states it — never as a status', async () => {
  const { snapshot } = await run({}, serviceLine({ subscription: { productId: 'cy-standby-mode', productDescription: 'Standby Mode',
    active: true, isSuspended: false, isPaused: false, isStandby: true, isStandbyPending: false } }));
  assert.deepEqual(snapshot.service_line.subscription, {
    product_id: 'cy-standby-mode', product_description: 'Standby Mode', subscription_reference_id: null, active: true, is_suspended: false, is_paused: false,
    is_standby: true, is_standby_pending: false, consume_from_pool: null,
  });
  assert.ok(!JSON.stringify(snapshot).includes('service_status'));
});

await check('a line with no terminal says so', async () => {
  const { snapshot } = await run({}, serviceLine({ userTerminals: [] }));
  assert.equal(snapshot.service_line.terminal_status, 'none');
  assert.equal(snapshot.service_line.terminal, null);
});

await check('two active terminals are ambiguous, never row zero', async () => {
  const two = [
    { dishSerialNumber: '4PBA00000001AA', serialNumber: 'KIT1', userTerminalId: 'a', active: true },
    { dishSerialNumber: '4PBA00000002AA', serialNumber: 'KIT2', userTerminalId: 'b', active: true },
  ];
  const { snapshot } = await run({}, serviceLine({ userTerminals: two }));
  assert.equal(snapshot.service_line.terminal_status, 'ambiguous');
  assert.equal(snapshot.service_line.terminal, null);
});

await check('a failed account read marks the name AND the billing day unread', async () => {
  const { snapshot } = await run({ '/api/accounts/v3/accounts/contact': new TypeError('Failed to fetch') });
  assert.equal(snapshot.account.account_name, null);
  assert.equal(snapshot.billing, null);
  assert.deepEqual(snapshot.read_errors, [
    { source: 'account_contact', reason: 'network' },
    { source: 'billing', reason: 'network' },
  ]);
});

await check('an account row that is simply absent is absent, not failed', async () => {
  const { snapshot } = await run({ '/api/accounts/v3/accounts/contact': contactRows([{ ...liveRow, accountNumber: 'ACC-OTHER-1-1' }]) });
  assert.equal(snapshot.account.account_name, null);
  assert.equal(snapshot.billing, null);
  assert.deepEqual(snapshot.read_errors, []);
});

await check('the row is chosen by the account the address bar names', async () => {
  const rows = [{ ...liveRow, accountNumber: 'ACC-OTHER-1-1', accountName: 'OTHER' }, liveRow];
  const { snapshot } = await run(
    { '/api/accounts/v3/accounts/contact': contactRows(rows) },
    serviceLine(),
    { href: `https://www.starlink.com/account/home?accountNumber=${ACC}` },
  );
  assert.equal(snapshot.account.provider_account_reference, ACC);
  assert.equal(snapshot.account.account_name, 'CUSTOMER NAME');
});

await check('without URL ACC, the selected live line and matching authenticated account row prove identity', async () => {
  const { snapshot } = await run();
  assert.equal(snapshot.account.provider_account_reference, ACC);
  assert.equal(snapshot.service_line.account_reference_id, ACC);
});

await check('an explicit URL account is never replaced by a conflicting line account', async () => {
  const { snapshot } = await run({}, serviceLine(), { href: 'https://www.starlink.com/account/home?accountNumber=ACC-OTHER-1-1' });
  assert.equal(snapshot.account.provider_account_reference, 'ACC-OTHER-1-1');
  assert.equal(snapshot.service_line.account_reference_id, ACC);
  assert.notEqual(snapshot.account.provider_account_reference, snapshot.service_line.account_reference_id);
});

await check('unpinned identity needs BOTH a selected line account and an authenticated matching row', async () => {
  for (const accountReferenceId of [null, undefined, '', 'bad account', 'ACC-OTHER-1-1']) {
    const { snapshot } = await run({}, serviceLine({ accountReferenceId }));
    assert.equal(snapshot.account.provider_account_reference, null);
  }
  for (const payload of [contactRows([]), contactRows([liveRow, liveRow]), contactRows([null, liveRow]), { content: { results: [liveRow] } }, contactRows([{ ...liveRow, accountNumber: 'ACC-OTHER-1-1' }]), new Error('HTTP 503')]) {
    const { snapshot } = await run({ '/api/accounts/v3/accounts/contact': payload });
    assert.equal(snapshot.account.provider_account_reference, null);
  }
  const { snapshot } = await run({}, new Error('HTTP 503'));
  assert.equal(snapshot.account.provider_account_reference, null);
});

await check('automatic sync has no URL pin and requires the same independent account proof', async () => {
  const { snapshot } = await run({}, serviceLine(), { href: null });
  assert.equal(snapshot.account.provider_account_reference, ACC);
});

await check('account switch during the asynchronous line/contact reads cannot mix identity', async () => {
  let current = ACC;
  const snapshot = await P.collect({
    getServiceLine: async () => {
      const result = serviceLine();
      await Promise.resolve();
      current = 'ACC-OTHER-1-1';
      return result;
    },
    get: async (url) => {
      await Promise.resolve();
      if (url === '/api/accounts/v3/accounts/contact') return contactRows([{ ...liveRow, accountNumber: current }]);
      throw new Error('fixture unrelated read unavailable');
    },
    href: null, serviceLineId: SL, operationId: '6f1c2d3e-4b5a-4c6d-8e7f-001122334456',
    extensionVersion: '0.21.2', observedAt: '2026-11-11T12:00:00.000Z',
  });
  assert.equal(snapshot.service_line.service_line_id, SL);
  assert.equal(snapshot.service_line.account_reference_id, ACC);
  assert.equal(snapshot.account.provider_account_reference, null);
});

await check('multiple account rows never prove unpinned identity even with a matching line', async () => {
  const { snapshot } = await run({ '/api/accounts/v3/accounts/contact': contactRows([{ ...liveRow, accountNumber: 'ACC-OTHER-1-1' }, liveRow]) });
  assert.equal(snapshot.account.provider_account_reference, null);
});

await check('with nothing naming the account, several rows answer nothing', async () => {
  const rows = [{ ...liveRow, accountNumber: 'ACC-A-1-1' }, { ...liveRow, accountNumber: 'ACC-B-1-1' }];
  const { snapshot } = await run(
    { '/api/accounts/v3/accounts/contact': contactRows(rows) },
    serviceLine({ accountReferenceId: null }),
  );
  assert.equal(snapshot.account.account_name, null);
  assert.equal(snapshot.billing, null);
});

await check('an unreadable billing day is recorded as unread', async () => {
  const { snapshot } = await run({ '/api/accounts/v3/accounts/contact': contactRows([{ ...liveRow, billingDayOfMonth: 40 }]) });
  assert.equal(snapshot.billing.billing_day_of_month, null);
  assert.deepEqual(snapshot.read_errors, [{ source: 'billing', reason: 'billing_day_unreadable' }]);
});

await check('one login endpoint down is still a login read', async () => {
  const { snapshot } = await run({ '/api/auth-rp/auth/user': new Error('HTTP 500') });
  assert.deepEqual(snapshot.alias_evidence, [{ source: 'auth_user', email: 'ahmadsham271@shamstar.site' }]);
  assert.deepEqual(snapshot.read_errors, []);
});

await check('both login endpoints down is a failed login read', async () => {
  const { snapshot } = await run({
    '/api/auth-rp/auth/user': new Error('HTTP 500'),
    '/api/auth/auth/user': new TypeError('Failed to fetch'),
  });
  assert.deepEqual(snapshot.alias_evidence, []);
  assert.deepEqual(snapshot.read_errors, [{ source: 'signed_in_user', reason: 'network' }]);
});

await check('a login read that answered with no email is empty, not failed', async () => {
  const { snapshot } = await run({ '/api/auth-rp/auth/user': {}, '/api/auth/auth/user': { content: {} } });
  assert.deepEqual(snapshot.alias_evidence, []);
  assert.deepEqual(snapshot.read_errors, []);
});

await check('billing contacts carry company mailboxes only, never a person', async () => {
  const { snapshot } = await run();
  assert.deepEqual(snapshot.billing_contacts.mailboxes, ['bg-13@shamstar.site']);
  assert.ok(!JSON.stringify(snapshot).includes('gmail'));
});

await check('a failed contacts read is recorded', async () => {
  const { snapshot } = await run({ '/api/webagg/v3/accounts/contacts?page=0&limit=100': new Error('HTTP 429') });
  assert.equal(snapshot.billing_contacts, null);
  assert.deepEqual(snapshot.read_errors, [{ source: 'billing_contacts', reason: 'http_429' }]);
});

await check('a failure reason never carries the error text', async () => {
  assert.equal(P.readErrorReason(new Error('https://api.starlink.com/x?token=secret')), 'unreadable');
  assert.equal(P.readErrorReason(new Error('HTTP 401')), 'http_401');
  assert.equal(P.readErrorReason(new TypeError('Failed to fetch https://x')), 'network');
  assert.equal(P.readErrorReason(undefined), 'unreadable');
});

await check('every read is a GET through the functions it was handed', async () => {
  const { calls } = await run();
  assert.deepEqual(calls.sort(), [
    '/api/accounts/v1/accounts/' + ACC + '/active-suspension-categories',
    '/api/accounts/v3/accounts/contact',
    '/api/auth-rp/auth/user',
    '/api/auth/auth/user',
    '/api/webagg/v3/accounts/contacts?page=0&limit=100',
    'service-line:' + SL,
  ]);
});

// ---- the account's suspension categories (0.22.0) ----------------------------

await check('a billing hold is carried as Starlink\'s own number, for the account the line names', async () => {
  const { snapshot, calls } = await run({ [P.SUSPENSIONS_URL(ACC)]: { content: { activeSuspensionCategories: [1, 0, 1] } } });
  assert.ok(calls.includes(P.SUSPENSIONS_URL(ACC)), 'the suspensions were not read for the line\'s account');
  // 0 is the enum's "none"; a repeat is one category; nothing is named here.
  assert.deepEqual(snapshot.suspensions, { categories: [1], read_error: null });
  assert.ok(!JSON.stringify(snapshot.suspensions).includes('billing'), 'the snapshot named a meaning');
  assert.deepEqual(snapshot.read_errors, [], 'the read failed elsewhere');
});

await check('the account the address bar names is the one asked', async () => {
  const other = 'ACC-9990001-22222-33';
  const { calls } = await run({}, serviceLine(), { href: 'https://www.starlink.com/account/home?accountNumber=' + other });
  assert.ok(calls.includes(P.SUSPENSIONS_URL(other)));
  assert.ok(!calls.includes(P.SUSPENSIONS_URL(ACC)), 'the line\'s account was asked instead of the pinned one');
});

await check('a failed suspensions read is said inside the section, never in read_errors', async () => {
  const { snapshot } = await run({ [P.SUSPENSIONS_URL(ACC)]: new Error('HTTP 503') });
  assert.deepEqual(snapshot.suspensions, { categories: null, read_error: 'http_503' });
  assert.deepEqual(snapshot.read_errors, [], 'an older LEVANT validates read_errors sources and would refuse the sync');
});

await check('a reason in words, or a malformed document, makes the read unreadable, never "no hold"', async () => {
  for (const content of [{ activeSuspensionCategories: [1, 'past due'] }, { activeSuspensionCategories: 'billing' }, {}]) {
    const { snapshot } = await run({ [P.SUSPENSIONS_URL(ACC)]: { content } });
    assert.deepEqual(snapshot.suspensions, { categories: null, read_error: 'unreadable' }, JSON.stringify(content));
  }
});

await check('with no account to name, nothing is asked', async () => {
  const { snapshot, calls } = await run({}, new Error('HTTP 500'));
  assert.ok(!calls.some((u) => u.includes('active-suspension-categories')), 'a suspension read without an account');
  assert.deepEqual(snapshot.suspensions, { categories: null, read_error: 'account_unknown' });
});

await check('the alias evidence reader reports a total failure only', async () => {
  const r = reader({ '/api/auth-rp/auth/user': new Error('HTTP 500') });
  const partial = await P.collectAliasEvidence(r.get);
  assert.equal(partial.failed, false);
  const none = await P.collectAliasEvidence(reader({
    '/api/auth-rp/auth/user': new Error('HTTP 500'),
    '/api/auth/auth/user': new Error('HTTP 500'),
  }).get);
  assert.equal(none.failed, true);
});

// ---- which line: the account's own list (observed on the live site 2026-10-02) ----

const listEntry = (sl, overrides = {}) => ({
  serviceLineNumber: sl,
  accountReferenceId: ACC,
  userTerminals: [{ dishSerialNumber: 'M1HT' + sl.slice(-6).replace(/-/g, '0') + 'AB', serialNumber: 'KIT' + sl.slice(-4), userTerminalId: 'ut-' + sl.slice(-4), active: true }],
  subscription: { productDescription: 'Roam - Unlimited', active: true, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false },
  ...overrides,
});
const linesPage = (entries, isLastPage = true) => ({ content: { totalCount: entries.length, pageIndex: 0, limit: 10, isLastPage, results: entries } });
const linesReader = (pages) => {
  const calls = [];
  const get = async (url) => {
    calls.push(url);
    const match = /^\/api\/webagg\/v2\/accounts\/service-lines\?page=(\d+)&limit=10$/.exec(url);
    if (!match) throw new Error('HTTP 404');
    const page = pages[Number(match[1])];
    if (page instanceof Error) throw page;
    if (!page) throw new Error('HTTP 404');
    return page;
  };
  return { get, calls };
};

await check('the account\'s lines are read from Starlink\'s own list, as GETs, page by page', async () => {
  const r = linesReader([linesPage([listEntry('SL-1000001-11'), listEntry('SL-1000002-22')], false), linesPage([listEntry('SL-1000003-33')], true)]);
  const list = await P.listServiceLines(r.get);
  assert.equal(list.ok, true);
  assert.equal(list.complete, true);
  assert.deepEqual(list.lines.map((l) => l.service_line_id), ['SL-1000001-11', 'SL-1000002-22', 'SL-1000003-33']);
  assert.deepEqual(r.calls, ['/api/webagg/v2/accounts/service-lines?page=0&limit=10', '/api/webagg/v2/accounts/service-lines?page=1&limit=10']);
  const first = list.lines[0];
  assert.equal(first.account_reference_id, ACC);
  assert.equal(first.product_description, 'Roam - Unlimited');
  assert.equal(first.subscription.active, true);
  // serialNumber is the KIT; the dish serial is dishSerialNumber.
  assert.ok(first.dish_serial_number.startsWith('M1HT'));
});

await check('a malformed or foreign-shaped entry is dropped, a duplicate counted once', async () => {
  const r = linesReader([linesPage([listEntry('SL-1000001-11'), listEntry('SL-1000001-11'), { serviceLineNumber: '<b>x</b>' }, null, { serviceLineNumber: 42 }])]);
  const list = await P.listServiceLines(r.get);
  assert.deepEqual(list.lines.map((l) => l.service_line_id), ['SL-1000001-11']);
});

await check('a failed list read is a failure with a code, never an empty account', async () => {
  const failed = await P.listServiceLines(linesReader([new Error('HTTP 503')]).get);
  assert.deepEqual(failed, { ok: false, reason: 'http_503' });
  const unreadable = await P.listServiceLines(linesReader([{ content: { results: 'x' } }]).get);
  assert.equal(unreadable.ok, false);
  assert.equal(P.chooseServiceLine({ list: failed }).state, 'unreadable');
});

await check('a provider that never says it is done stops at the ceiling and is not "complete"', async () => {
  const pages = Array.from({ length: 12 }, (_, i) => linesPage([listEntry('SL-20000' + String(i).padStart(2, '0') + '-11')], false));
  const r = linesReader(pages);
  const list = await P.listServiceLines(r.get);
  assert.equal(list.ok, true);
  assert.equal(list.complete, false);
  assert.equal(r.calls.length, 10);
});

await check('one line is that line; several are a question — never row zero', async () => {
  const one = { ok: true, complete: true, lines: [{ service_line_id: 'SL-1000001-11', account_reference_id: ACC }] };
  assert.deepEqual([P.chooseServiceLine({ list: one }).state, P.chooseServiceLine({ list: one }).serviceLineId], ['single', 'SL-1000001-11']);

  const two = { ok: true, complete: true, lines: [{ service_line_id: 'SL-1000001-11', account_reference_id: ACC }, { service_line_id: 'SL-1000002-22', account_reference_id: ACC }] };
  const unpicked = P.chooseServiceLine({ list: two });
  assert.equal(unpicked.state, 'choose');
  assert.equal(unpicked.serviceLineId, null, 'several lines resolved to one without a pick');
  assert.equal(unpicked.account, ACC);

  const picked = P.chooseServiceLine({ list: two, chosen: 'SL-1000002-22' });
  assert.deepEqual([picked.state, picked.serviceLineId], ['chosen', 'SL-1000002-22']);
  // A pick that is not one of THIS account's lines is no pick.
  assert.equal(P.chooseServiceLine({ list: two, chosen: 'SL-9999999-99' }).state, 'choose');

  // A single line on a list that never finished is not proven single.
  assert.equal(P.chooseServiceLine({ list: { ok: true, complete: false, lines: one.lines } }).state, 'choose');
});

await check('the address bar names the line when it names one; an account with none says so', async () => {
  const two = { ok: true, complete: true, lines: [{ service_line_id: 'SL-1000001-11', account_reference_id: ACC }, { service_line_id: 'SL-1000002-22', account_reference_id: ACC }] };
  const url = P.chooseServiceLine({ list: two, urlServiceLine: 'SL-1000002-22' });
  assert.deepEqual([url.state, url.serviceLineId], ['url', 'SL-1000002-22']);
  assert.equal(P.chooseServiceLine({ list: { ok: true, complete: true, lines: [] } }).state, 'none');
  assert.equal(P.chooseServiceLine({ list: { ok: true, complete: false, lines: [] } }).state, 'unreadable');
});

await check('lines naming another account than the address bar are refused', async () => {
  const other = { ok: true, complete: true, lines: [{ service_line_id: 'SL-1000001-11', account_reference_id: 'ACC-9999999-99999-99' }] };
  const answer = P.chooseServiceLine({ list: other, urlAccount: ACC });
  assert.equal(answer.state, 'mismatch');
  assert.equal(answer.serviceLineId, null);
  // The control: the same list for its own account is that line.
  assert.equal(P.chooseServiceLine({ list: other, urlAccount: 'ACC-9999999-99999-99' }).state, 'single');
});

// ---- a Priority line's data pool (0.16.0), shaped like M2049 (2026-10-31) --

const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';
const BLOCK_500 = 'cy-consumer-local-priority-500gb-data-block';
const priorityLine = () => serviceLine({ subscription: {
  productId: 'cy-consumer-local-priority-terminal-access-fee', productDescription: 'اشتراك الأولوية المحلية',
  active: true, isSuspended: false, isPaused: false, isStandby: false, isStandbyPending: false,
  dataPoolId: POOL, delayedDataPoolId: null, consumeFromPool: true,
} });
const poolDocument = (content = {}) => ({ content: {
  dataPoolId: POOL, accountNumber: ACC, productId: 'cy-consumer-local-priority-terminal-access-fee',
  dataProductType: 'Land', usageLimit: 411290322581, automaticTopUpEnabled: false, unallocatedData: 0,
  reservedDataBlocks: [{ reservedDataBlockId: '1222071254452469817', dataPoolId: POOL, topUpProductId: BLOCK_500, dataUnitType: 'Bytes', dataPerTopUp: 500000000000, reservedUnits: 1 }],
  dataBlocks: [{
    dataBlockId: '1222071253857566777', dataPoolId: POOL, dataBlockType: 'RecurringPerBillingCycle', dataUnitType: 'Bytes',
    startDate: '2026-10-26T12:15:48.867767+00:00', expirationDate: '2026-11-21T00:00:00+00:00', archivedDate: null,
    isPrepaid: true, topUpProductId: BLOCK_500, topUpCount: 1, dataPerTopUp: 411290322581, totalDataAmount: 411290322581,
  }],
  ...content,
} });

await check('a Priority line\'s pool is read with its own GET and sent raw, bytes as integers', async () => {
  const { snapshot, calls } = await run({ [P.DATA_POOL_URL(POOL)]: poolDocument() }, priorityLine());
  assert.ok(calls.includes(P.DATA_POOL_URL(POOL)));
  assert.equal(snapshot.service_line.subscription.data_pool_id, POOL);
  assert.equal(snapshot.service_line.subscription.consume_from_pool, true);
  assert.deepEqual(snapshot.data_pool, {
    data_pool_id: POOL, base_product_id: 'cy-consumer-local-priority-terminal-access-fee', data_product_type: 'Land',
    usage_limit_bytes: 411290322581, automatic_top_up: false,
    recurring: [{ product_id: BLOCK_500, units: 1, unit_bytes: 500000000000 }],
    current_cycle: [{ product_id: BLOCK_500, count: 1, bytes: 411290322581, type: 'RecurringPerBillingCycle',
      starts_at: '2026-10-26T12:15:48.867767+00:00', expires_at: '2026-11-21T00:00:00+00:00' }],
  });
  // Never the account number, a block id or a price the document carries.
  assert.ok(!JSON.stringify(snapshot.data_pool).includes('1222071253857566777'));
  assert.deepEqual(snapshot.read_errors, []);
});

await check('a line without a pool asks nothing more and says it has none', async () => {
  const { snapshot, calls } = await run();
  assert.ok(!calls.some((c) => c.includes('data-pool')));
  assert.equal(snapshot.service_line.subscription.data_pool_id, null);
  assert.equal(snapshot.data_pool, null, 'explicit no-pool observation is not an omitted read');
});

await check('a failed pool read is said inside the section, never in read_errors', async () => {
  const { snapshot } = await run({ [P.DATA_POOL_URL(POOL)]: new Error('HTTP 503') }, priorityLine());
  assert.deepEqual(snapshot.data_pool, { data_pool_id: POOL, read_error: 'http_503' });
  assert.deepEqual(snapshot.read_errors, [], 'an older LEVANT validates read_errors sources');
});

await check('a pool document about another pool, or with a malformed block, is not read', async () => {
  const other = await run({ [P.DATA_POOL_URL(POOL)]: poolDocument({ dataPoolId: 'DP-DF-00000000' }) }, priorityLine());
  assert.deepEqual(other.snapshot.data_pool, { data_pool_id: POOL, read_error: 'data_pool_mismatch' });
  const broken = await run({ [P.DATA_POOL_URL(POOL)]: poolDocument({ reservedDataBlocks: [{ topUpProductId: BLOCK_500, reservedUnits: 'one' }] }) }, priorityLine());
  assert.equal(broken.snapshot.data_pool.read_error, 'unreadable');
  assert.ok(!('recurring' in broken.snapshot.data_pool));
  assert.equal(broken.snapshot.data_pool.current_cycle.length, 1, 'unrelated cycle facts survive');
  // An archived block is history, not this cycle.
  const archived = poolDocument();
  archived.content.dataBlocks.push({ ...archived.content.dataBlocks[0], archivedDate: '2026-10-26T12:15:48Z', topUpProductId: 'cy-consumer-local-priority-50gb-data-block' });
  const read = await run({ [P.DATA_POOL_URL(POOL)]: archived }, priorityLine());
  assert.equal(read.snapshot.data_pool.current_cycle.length, 1);
});

await check('a pool id that is not one is not "no pool": the question is not asked', async () => {
  const line = priorityLine();
  line.content.subscription.dataPoolId = 'https://evil.example/pool';
  const { snapshot, calls } = await run({}, line);
  assert.ok(!('data_pool_id' in snapshot.service_line.subscription));
  assert.ok(!calls.some((c) => c.includes('data-pool')));
});

await check('missing and malformed collections never become authoritative empty lists', () => {
  for (const key of ['reservedDataBlocks', 'dataBlocks']) {
    for (const bad of [undefined, null, 'bad', [null], [[]]]) {
      const payload = poolDocument({ [key]: bad });
      if (bad === undefined) delete payload.content[key];
      const parsed = P.dataPoolFrom(payload, POOL);
      assert.equal(parsed.read_error, 'unreadable');
      assert.equal(parsed[key === 'reservedDataBlocks' ? 'recurring' : 'current_cycle'], undefined);
      assert.equal(parsed.base_product_id, 'cy-consumer-local-priority-terminal-access-fee');
    }
  }
  const empty = P.dataPoolFrom(poolDocument({ reservedDataBlocks: [], dataBlocks: [] }), POOL);
  assert.deepEqual(empty.recurring, []);
  assert.deepEqual(empty.current_cycle, []);
  assert.equal(empty.read_error, undefined);
});
await check('unknown byte units preserve SKU and quantity but never invent bytes', () => {
  for (const unit of [undefined, null, 'GB', 'Unknown']) {
    const payload = poolDocument();
    payload.content.reservedDataBlocks[0].dataUnitType = unit;
    payload.content.dataBlocks[0].dataUnitType = unit;
    const parsed = P.dataPoolFrom(payload, POOL);
    assert.equal(parsed.recurring[0].unit_bytes, null);
    assert.equal(parsed.recurring[0].product_id, BLOCK_500);
    assert.equal(parsed.current_cycle[0].bytes, null);
  }
});

await check('unknown raw current and delayed IDs never become explicit absence', async () => {
  for (const [rawKey, normalized] of [['dataPoolId', 'data_pool_id'], ['delayedDataPoolId', 'delayed_data_pool_id'], ['delayedProductId', 'delayed_product_id']]) {
    for (const value of [undefined, {}, [], 42, false, ' ', 'bad id!', 'https://evil.example/id']) {
      const line = serviceLine();
      if (value === undefined) delete line.content.subscription[rawKey];
      else line.content.subscription[rawKey] = value;
      const { snapshot } = await run({}, line);
      assert.ok(!(normalized in snapshot.service_line.subscription), `${rawKey} must remain unknown`);
      if (rawKey === 'dataPoolId') assert.ok(!('data_pool' in snapshot), 'unknown pool cannot authorize fixed SKU binding');
    }
  }
});
await check('literal null and empty IDs prove absence, valid future IDs remain pending', async () => {
  for (const value of [null, '']) {
    const line = serviceLine();
    Object.assign(line.content.subscription, { dataPoolId: value, delayedDataPoolId: value, delayedProductId: value });
    const { snapshot } = await run({}, line);
    assert.equal(snapshot.service_line.subscription.data_pool_id, null);
    assert.equal(snapshot.service_line.subscription.delayed_data_pool_id, null);
    assert.equal(snapshot.service_line.subscription.delayed_product_id, null);
    assert.ok('data_pool' in snapshot);
    assert.equal(snapshot.data_pool, null);
  }
  const line = serviceLine();
  Object.assign(line.content.subscription, { delayedDataPoolId: 'DP-FUTURE', delayedProductId: line.content.subscription.productId });
  const { snapshot } = await run({}, line);
  assert.equal(snapshot.service_line.subscription.delayed_data_pool_id, 'DP-FUTURE');
  assert.equal(snapshot.service_line.subscription.delayed_product_id, line.content.subscription.productId, 'same product future change remains pending');
});

// cycleOf (2026-11-10): the current cycle by dataBlockType, the one client rule.
await check('cycleOf keeps what renews, what was bought once and the reservation apart', () => {
  const B50 = 'cy-consumer-local-priority-50gb-data-block';
  const block = (type, extra = {}) => ({ product_id: B50, count: 1, bytes: 50e9, type, expires_at: '2026-12-05T00:00:00Z', ...extra });
  const reserved2 = [{ product_id: B50, units: 2, unit_bytes: 50e9 }, { product_id: 'cy-consumer-local-priority-500gb-data-block', units: 0, unit_bytes: 500e9 }];
  const observed = P.cycleOf([block('RecurringPerBillingCycle'), block('OneTimePurchase', { expires_at: '2026-12-06T00:00:00Z' })], reserved2, '2026-11-11T10:00:00Z');
  assert.deepEqual([observed.recurring_bytes, observed.one_time_bytes, observed.total_bytes], [50e9, 50e9, 100e9]);
  assert.equal(observed.change_pending, true);
  assert.equal(observed.recurring_ends_at, '2026-12-05T00:00:00Z', 'the start of the next configuration is when what RENEWS ends, not a one-off');
  // An unread reservation, an unknown block, or nothing renewing: no verdict.
  const AT = '2026-11-11T10:00:00Z';
  assert.equal(P.cycleOf([block('RecurringPerBillingCycle')], null, AT).change_pending, null);
  assert.equal(P.cycleOf([block('RecurringPerBillingCycle'), block(null)], reserved2, AT).undecidable, P.CYCLE.TYPE_UNKNOWN);
  assert.equal(P.cycleOf([], reserved2, AT).undecidable, P.CYCLE.EMPTY);
  // No read time, or a block nobody dated: which blocks are this cycle's cannot be said.
  for (const at of [undefined, null, '', 'soon']) {
    const c = P.cycleOf([block('RecurringPerBillingCycle')], [{ product_id: B50, units: 1, unit_bytes: 50e9 }], at);
    assert.deepEqual([c.undecidable, c.change_pending], [P.CYCLE.TIME_UNKNOWN, null], String(at));
  }
  const undated = P.cycleOf([block('RecurringPerBillingCycle', { expires_at: null })], [{ product_id: B50, units: 1, unit_bytes: 50e9 }], AT);
  assert.deepEqual([undated.undecidable, undated.total_bytes, undated.change_pending], [P.CYCLE.UNDATED, null, null]);
  // Control: dated, typed, timed — decided.
  const steady = P.cycleOf([block('RecurringPerBillingCycle')], [{ product_id: B50, units: 1, unit_bytes: 50e9 }], AT);
  assert.deepEqual([steady.undecidable, steady.change_pending], [null, false]);
  // An expired, unarchived block is no part of this cycle.
  const stale = P.cycleOf([block('RecurringPerBillingCycle', { expires_at: '2026-11-05T00:00:00Z' }), block('RecurringPerBillingCycle')],
    [{ product_id: B50, units: 1, unit_bytes: 50e9 }], '2026-11-11T10:00:00Z');
  assert.deepEqual([stale.recurring_units[B50], stale.change_pending], [1, false]);
  assert.equal(P.cycleOf('not a list', reserved2, AT).readable, false);
});

await check('scheduled end evidence preserves unread versus explicitly absent and UTC', async () => {
  for (const [raw, expected] of [[undefined, undefined], ['bad', undefined], ['2026-02-30T00:00:00Z', undefined], ['2026-12-18', undefined], [null, null], ['2026-12-18T03:00:00+03:00', '2026-12-18T00:00:00.000Z']]) {
    const line = serviceLine();
    if (raw !== undefined) line.content.subscription.endDate = raw;
    line.content.subscription.canResumeService = true;
    const { snapshot } = await run({}, line);
    assert.equal(Object.hasOwn(snapshot.service_line.subscription, 'end_date'), expected !== undefined);
    assert.equal(snapshot.service_line.subscription.end_date, expected);
    assert.equal(snapshot.service_line.subscription.can_resume_service, true);
  }
});

await check('resumability is optional typed evidence and never inferred', async () => {
  for (const raw of [undefined, 'true', 1, true, false, null]) {
    const line = serviceLine();
    if (raw !== undefined) line.content.subscription.canResumeService = raw;
    const { snapshot } = await run({}, line);
    const valid = typeof raw === 'boolean' || raw === null;
    assert.equal(Object.hasOwn(snapshot.service_line.subscription, 'can_resume_service'), valid);
    if (valid) assert.equal(snapshot.service_line.subscription.can_resume_service, raw);
    assert.equal(Object.hasOwn(snapshot.service_line.subscription, 'end_date'), false);
  }
});

// Sanitized subscription shape supplied from authorized 1047 capture. This
// proves transport of this observed shape, not a policy for all subscriptions.
await check('scoped resume and re-cancel shape preserves explicit null versus unread', async () => {
  for (const [fields, expected] of [
    [{ endDate: null, canResumeService: false }, null],
    [{ canResumeService: false }, undefined],
    [{ endDate: '2026-12-12T00:00:00+00:00', canResumeService: true }, '2026-12-12T00:00:00.000Z'],
  ]) {
    const line = serviceLine();
    Object.assign(line.content.subscription, { active: true, isPaused: false, isSuspended: false, isStandby: false, isStandbyPending: false }, fields);
    const { snapshot } = await run({}, line);
    const sub = snapshot.service_line.subscription;
    assert.equal(Object.hasOwn(sub, 'end_date'), expected !== undefined);
    assert.equal(sub.end_date, expected);
    assert.equal(sub.can_resume_service, fields.canResumeService);
    assert.deepEqual([sub.active, sub.is_paused, sub.is_suspended, sub.is_standby], [true, false, false, false]);
  }
});

if (failures.length > 0) {
  console.error(`\n${failures.length} provider-snapshot case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
