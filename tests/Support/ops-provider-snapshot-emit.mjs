/*
 * Prints one snapshot built by the SHIPPED module, as JSON, for the PHP side
 * to post to the real endpoint.
 *
 * The client and the server each have tests; this is the check that they
 * agree. A field renamed on one side passes both suites and fails here.
 *
 * argv: <path to the extension directory> <operation uuid> [correlation uuid] [scenario]
 *
 * Scenario `billing-hold` (0.22.0): the line suspended and the account held by
 * Starlink's billing category 1 — M176's shape. Scenario `manual-hold`: the same
 * suspended line, held by Starlink's own staff (category 3) — no billing hold.
 */

import { pathToFileURL } from 'node:url';
import path from 'node:path';

const [dir, operationId, correlationArg, scenario] = process.argv.slice(2);
const correlationId = correlationArg && correlationArg !== '-' ? correlationArg : undefined;
const categories = { 'billing-hold': [1], 'manual-hold': [3] }[scenario] || null;
const held = categories !== null;
for (const file of ['ops/account-context.js', 'ops/device-identity.js', 'ops/provider-snapshot.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const ACC = 'ACC-DF-15668511-24635-49';
const responses = {
  '/api/auth-rp/auth/user': { email: 'ahmadsyria1300@shamstar.site' },
  '/api/auth/auth/user': { email: 'ahmadsyria1300@shamstar.site' },
  '/api/accounts/v3/accounts/contact': {
    content: [{ accountNumber: ACC, accountName: 'CUSTOMER NAME', billingDayOfMonth: 13, previousDueDate: '2026-09-13', nextDueDate: '2026-10-13' }],
  },
  '/api/webagg/v3/accounts/contacts?page=0&limit=100': { content: { results: [{ email: 'bg-13@shamstar.site', roles: [1004] }] } },
  [`/api/accounts/v1/accounts/${ACC}/active-suspension-categories`]: { content: { activeSuspensionCategories: categories || [] } },
};

const snapshot = await globalThis.OPS_PROVIDER_SNAPSHOT.collect({
  get: async (url) => responses[url],
  getServiceLine: async () => ({
    content: {
      accountReferenceId: ACC,
      userTerminals: [{ dishSerialNumber: '4PBA068083778CT', serialNumber: 'KIT406770602WWC', userTerminalId: '2130880c-80616403-d992e656', active: true }],
      subscription: { productId: 'cy-consumer-subscription-roam-100', productDescription: 'Roam - 100 GB', active: false, isSuspended: held, isPaused: false, isStandby: false, isStandbyPending: false },
    },
  }),
  href: 'https://www.starlink.com/account/home',
  serviceLineId: 'SL-6230001-80',
  operationId,
  extensionVersion: '0.8.0',
  observedAt: '2026-09-20T09:00:00.000Z',
  correlationId,
});

process.stdout.write(JSON.stringify(snapshot));
