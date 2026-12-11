/*
 * Which physical terminal this service line is, and what identifies it.
 *
 * Run by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * ## Why the account-list endpoint stopped being the identity source
 *
 * It reports `accountReferenceId` — `ACC-…` — and a Starlink device can be
 * TRANSFERRED. When it is, the provider issues a new ACC for the same physical
 * dish. An estate that identifies a device by ACC therefore loses track of it
 * at the exact moment the record matters, and the failure surfaces as
 * "no matching account", which reads like a permissions problem.
 *
 * The service line already carries the device: `dishSerialNumber`,
 * `serialNumber` (the KIT) and `userTerminalId` all survive a transfer. So the
 * extension now sends those, as EVIDENCE, and the server decides.
 *
 * ## The `userTerminals[0]` trap
 *
 * `buildServiceLineData` took row zero. On a line with one terminal that is
 * right by luck; on a line carrying a replaced terminal it names a device that
 * is no longer installed. These cases are the reason this module exists rather
 * than an inline expression.
 *
 * argv: <path to device-identity.js>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(process.argv[2]).href);

const D = globalThis.OPS_DEVICE_IDENTITY;
assert.ok(D, 'device-identity.js did not publish OPS_DEVICE_IDENTITY');

const failures = [];

function check(name, actual, expected) {
  try {
    assert.deepEqual(actual, expected);
    console.log(`  ok   ${name}`);
  } catch {
    failures.push(name);
    console.log(`  FAIL ${name}: got ${JSON.stringify(actual)}, want ${JSON.stringify(expected)}`);
  }
}

/*
 * The response the owner captured, trimmed to the fields that are read.
 * `serialNumber` is the KIT and `dishSerialNumber` is the device serial —
 * the provider's names are the opposite way round from LEVANT's, which is
 * exactly the swap this module exists to make once and in one place.
 */
const PRODUCTION = {
  content: {
    serviceLineNumber: 'SL-DF-15653811-88646-18',
    userTerminals: [
      {
        userTerminalId: '2130880c-80616403-d992e656',
        serialNumber: 'KIT406770602WWC',
        dishSerialNumber: '4PBA068083778CT',
        active: true,
      },
    ],
    accountReferenceId: 'ACC-DF-15668511-24635-49',
  },
};

// ---- 1. the mapping, which is the thing most likely to be got backwards ----

check(
  'the production payload yields all three identifiers, mapped to LEVANT columns',
  D.deviceIdentity(PRODUCTION),
  {
    ok: true,
    dishSerialNumber: '4PBA068083778CT',
    kitNumber: 'KIT406770602WWC',
    userTerminalId: '2130880c-80616403-d992e656',
    accountReferenceId: 'ACC-DF-15668511-24635-49',
  },
);

// The explicit statement of the swap. If someone "fixes" the mapping so that
// `serialNumber` becomes the serial, this is the test that says no.
const identity = D.deviceIdentity(PRODUCTION);
check(
  'the provider serialNumber is the KIT, not the device serial',
  { kit: identity.kitNumber, serial: identity.dishSerialNumber },
  { kit: 'KIT406770602WWC', serial: '4PBA068083778CT' },
);

// ---- 2. one terminal --------------------------------------------------------

check(
  'a single terminal is used even when it is not flagged active',
  D.deviceIdentity({
    content: {
      userTerminals: [{ userTerminalId: 'ut-1', serialNumber: 'KIT1', dishSerialNumber: '4PBA1', active: false }],
      accountReferenceId: 'ACC-1',
    },
  }),
  {
    ok: true,
    dishSerialNumber: '4PBA1',
    kitNumber: 'KIT1',
    userTerminalId: 'ut-1',
    accountReferenceId: 'ACC-1',
  },
);

// ---- 3. several terminals, exactly one active ------------------------------

check(
  'with several terminals the ACTIVE one is chosen, not the first',
  D.deviceIdentity({
    content: {
      userTerminals: [
        { userTerminalId: 'ut-old', serialNumber: 'KITOLD', dishSerialNumber: '4PBAOLD', active: false },
        { userTerminalId: 'ut-new', serialNumber: 'KITNEW', dishSerialNumber: '4PBANEW', active: true },
      ],
      accountReferenceId: 'ACC-2',
    },
  }),
  {
    ok: true,
    dishSerialNumber: '4PBANEW',
    kitNumber: 'KITNEW',
    userTerminalId: 'ut-new',
    accountReferenceId: 'ACC-2',
  },
);

// The same list in the other order, to prove position never decides.
check(
  'the active terminal is chosen wherever it sits in the list',
  D.deviceIdentity({
    content: {
      userTerminals: [
        { userTerminalId: 'ut-new', serialNumber: 'KITNEW', dishSerialNumber: '4PBANEW', active: true },
        { userTerminalId: 'ut-old', serialNumber: 'KITOLD', dishSerialNumber: '4PBAOLD', active: false },
      ],
      accountReferenceId: 'ACC-2',
    },
  }).userTerminalId,
  'ut-new',
);

// ---- 4. ambiguity is refused, never guessed --------------------------------

check(
  'two active terminals is ambiguous',
  D.deviceIdentity({
    content: {
      userTerminals: [
        { userTerminalId: 'ut-a', dishSerialNumber: '4PBAA', active: true },
        { userTerminalId: 'ut-b', dishSerialNumber: '4PBAB', active: true },
      ],
    },
  }),
  { ok: false, reason: D.REASON_TERMINALS_AMBIGUOUS },
);

check(
  'several terminals and none active is ambiguous, not row zero',
  D.deviceIdentity({
    content: {
      userTerminals: [
        { userTerminalId: 'ut-a', dishSerialNumber: '4PBAA', active: false },
        { userTerminalId: 'ut-b', dishSerialNumber: '4PBAB', active: false },
      ],
    },
  }),
  { ok: false, reason: D.REASON_TERMINALS_AMBIGUOUS },
);

// ---- 5. missing and malformed ----------------------------------------------

check(
  'no terminals at all is a named refusal',
  D.deviceIdentity({ content: { userTerminals: [], accountReferenceId: 'ACC-3' } }),
  { ok: false, reason: D.REASON_TERMINALS_MISSING },
);

check(
  'a payload without userTerminals is a named refusal',
  D.deviceIdentity({ content: { accountReferenceId: 'ACC-3' } }),
  { ok: false, reason: D.REASON_TERMINALS_MISSING },
);

check(
  'a payload with no content is unreadable',
  D.deviceIdentity({ nope: true }),
  { ok: false, reason: D.REASON_UNREADABLE },
);

check(
  'a non-object payload is unreadable',
  D.deviceIdentity('SL-DF-15653811-88646-18'),
  { ok: false, reason: D.REASON_UNREADABLE },
);

check(
  'a terminal carrying none of the three identifiers is refused',
  D.deviceIdentity({
    content: { userTerminals: [{ active: true, someOtherField: 'x' }], accountReferenceId: 'ACC-4' },
  }),
  { ok: false, reason: D.REASON_IDENTIFIERS_MISSING },
);

// ---- 6. partial evidence is still evidence ---------------------------------

check(
  'a terminal with only a KIT still yields identity',
  D.deviceIdentity({
    content: { userTerminals: [{ serialNumber: 'KITONLY', active: true }] },
  }),
  {
    ok: true,
    dishSerialNumber: null,
    kitNumber: 'KITONLY',
    userTerminalId: null,
    accountReferenceId: null,
  },
);

check(
  'blank identifier strings are absence, not values',
  D.deviceIdentity({
    content: {
      userTerminals: [{ dishSerialNumber: '   ', serialNumber: '', userTerminalId: 'ut-9', active: true }],
    },
  }),
  {
    ok: true,
    dishSerialNumber: null,
    kitNumber: null,
    userTerminalId: 'ut-9',
    accountReferenceId: null,
  },
);

check(
  'surrounding whitespace is trimmed off an identifier',
  D.deviceIdentity({
    content: { userTerminals: [{ dishSerialNumber: '  4PBA068083778CT  ', active: true }] },
  }).dishSerialNumber,
  '4PBA068083778CT',
);

// ---- 7. ACC is carried, and is never identity ------------------------------

/*
 * The transfer case, at the parser: the payload's ACC is new and the device
 * identifiers are unchanged. The parser's job is only to report both — the
 * server decides — so what is asserted here is that ACC does not displace or
 * alter any of the three.
 */
check(
  'a changed ACC does not disturb the device identifiers',
  D.deviceIdentity({
    content: {
      userTerminals: [
        {
          userTerminalId: '2130880c-80616403-d992e656',
          serialNumber: 'KIT406770602WWC',
          dishSerialNumber: '4PBA068083778CT',
          active: true,
        },
      ],
      accountReferenceId: 'ACC-BRAND-NEW-0000-00',
    },
  }),
  {
    ok: true,
    dishSerialNumber: '4PBA068083778CT',
    kitNumber: 'KIT406770602WWC',
    userTerminalId: '2130880c-80616403-d992e656',
    accountReferenceId: 'ACC-BRAND-NEW-0000-00',
  },
);

// ---- 8. the service line comes from the page, never from storage -----------

check(
  'the service line is read out of the address bar',
  D.serviceLineFromUrl('https://www.starlink.com/account/service-line/SL-DF-15653811-88646-18/overview'),
  'SL-DF-15653811-88646-18',
);

check(
  'a query-string service line is read too',
  D.serviceLineFromUrl('https://www.starlink.com/account?sl=SL-AA-1-2-3'),
  'SL-AA-1-2-3',
);

check(
  'an address naming no service line yields null rather than a guess',
  D.serviceLineFromUrl('https://www.starlink.com/account/home'),
  null,
);

check('a non-string href yields null', D.serviceLineFromUrl(null), null);

// ---- 9. the reason codes are distinct VALUES -------------------------------

/*
 * Asserted as literals, by hand. Every case above compares against `D.REASON_*`,
 * which cannot fail: point two of those constants at one string and both sides
 * of the assertion move together, and the extension silently loses the ability
 * to tell "this line has no terminal" from "this line has several".
 */
check('the refusal codes are the documented literals', {
  unreadable: D.REASON_UNREADABLE,
  terminalsMissing: D.REASON_TERMINALS_MISSING,
  terminalsAmbiguous: D.REASON_TERMINALS_AMBIGUOUS,
  identifiersMissing: D.REASON_IDENTIFIERS_MISSING,
}, {
  unreadable: 'starlink_service_line_unreadable',
  terminalsMissing: 'starlink_terminals_missing',
  terminalsAmbiguous: 'starlink_terminals_ambiguous',
  identifiersMissing: 'starlink_device_identifiers_missing',
});

check(
  'no two refusal reasons share a value',
  new Set([
    D.REASON_UNREADABLE,
    D.REASON_TERMINALS_MISSING,
    D.REASON_TERMINALS_AMBIGUOUS,
    D.REASON_IDENTIFIERS_MISSING,
  ]).size,
  4,
);

// v3 named the device contract; v4 names the company-login billing rule that
// replaced it for billing and sync (the report still identifies the device).
check('the matcher generation names the company-login contract', D.MATCHER_GENERATION, 'company-login-v4');

if (failures.length > 0) {
  console.error(`\n${failures.length} device-identity case(s) failed`);
  process.exit(1);
}
console.log('\nall device-identity cases passed');
