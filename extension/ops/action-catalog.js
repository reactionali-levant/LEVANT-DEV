/*
 * Every user-triggered action of this extension, described once.
 *
 * The menu, the keyboard shortcuts, the LEVANT overlay and the options page
 * all read THIS list — the label, where the action belongs, what it may write,
 * and its default shortcut. What an action DOES is not here: the one
 * implementation is registered by the content script that owns it
 * (`ops/ops.js`, `content.js`) against the id below, and every surface invokes
 * it through `OPS_ACTION_REGISTRY`. A surface never carries a second copy of an
 * operation, and a button is never pressed for anybody: a shortcut and an
 * overlay button call the registry exactly as the menu does.
 *
 * ## Fields
 *
 *  - `scope`     where it is valid: `account` (the Starlink account page it is
 *                about), `login` (the signed-in Starlink login as a whole),
 *                `auth` (the sign-in and verification pages), `ui` (LEVANT's
 *                own panel).
 *  - `risk`      `read`, `levant` (writes LEVANT only), `write` (writes
 *                Starlink), `destructive` (stops a customer's service).
 *  - `overlay`   offered in the LEVANT panel. Only `account` actions: a
 *                login-wide export beside account operations would read as
 *                though it acted on the account on screen.
 *  - `shortcut`  `null` when a shortcut makes no sense; otherwise the default
 *                combination, or `''` for eligible-but-unassigned.
 *  - `exclusive` actions in one group never run at the same time, whichever
 *                surface started them — two billing writes, or a pause during
 *                an Execute All, are exactly what one menu could not do.
 *
 * Automated plan changes are not an employee action. Employees use the
 * provider's native controls; observation and LEVANT sync remain independent.
 * Removing the id also retires any old user-assigned shortcut on settings read.
 *
 * Pure data, no DOM, no chrome.* — loaded by the content scripts and by the
 * options page, and executed under Node by `tests/Support/ops-action-registry.mjs`.
 */
(() => {
  const ACCOUNT_OPS = 'account-ops';

  const CATALOG = Object.freeze([
    {
      id: 'ops.executeAll',
      labelKey: 'act_execute_all',
      descriptionKey: 'act_execute_all_desc',
      scope: 'account',
      risk: 'write',
      overlay: true,
      shortcut: 'Alt+Shift+KeyX',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.syncLevant',
      labelKey: 'ops_sync_button',
      descriptionKey: 'act_sync_desc',
      scope: 'account',
      risk: 'levant',
      overlay: true,
      shortcut: 'Alt+Shift+KeyS',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.pause',
      labelKey: 'act_pause',
      descriptionKey: 'act_pause_desc',
      scope: 'account',
      risk: 'destructive',
      overlay: true,
      shortcut: 'Alt+Shift+KeyP',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.reactivate',
      labelKey: 'ops_reactivate_button',
      descriptionKey: 'act_reactivate_desc',
      scope: 'account',
      risk: 'destructive',
      overlay: true,
      shortcut: 'Alt+Shift+KeyV',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.dataSharing',
      labelKey: 'act_data_sharing',
      descriptionKey: 'act_data_sharing_desc',
      scope: 'account',
      risk: 'write',
      overlay: true,
      shortcut: 'Alt+Shift+KeyD',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.billingContact',
      labelKey: 'act_billing_contact',
      descriptionKey: 'act_billing_contact_desc',
      scope: 'account',
      risk: 'write',
      overlay: true,
      shortcut: 'Alt+Shift+KeyC',
      exclusive: ACCOUNT_OPS,
    },
    {
      id: 'ops.copyReport',
      labelKey: 'act_copy_report',
      descriptionKey: 'act_copy_report_desc',
      scope: 'account',
      risk: 'read',
      overlay: true,
      shortcut: 'Alt+Shift+KeyR',
      exclusive: null,
    },
    {
      // «تقرير الجرد»: one read-only pass over the signed-in account — its
      // service lines, devices, plans, billing period, roam restrictions,
      // verification obligations and recent support tickets — assembled into
      // one bounded JSON for Hermes. Reads only; it never writes Starlink,
      // syncs LEVANT, marks a ticket read or logs out. No default shortcut —
      // eligible, left for a person to assign.
      id: 'ops.inventoryReport',
      labelKey: 'act_inventory_report',
      descriptionKey: 'act_inventory_report_desc',
      scope: 'account',
      risk: 'read',
      overlay: true,
      shortcut: '',
      exclusive: null,
    },
    {
      // «تشخيص الحساب» (0.14.0): one read-only pass that judges whether the
      // signed-in account's service is working, and if not why — travel
      // restrictions (enforced vs approaching), account suspensions, a
      // device the network is disabling (M1951's alert 95), registration
      // state and device health — as one JSON for Hermes, every condition
      // kept with its evidence. Reads only. No default shortcut.
      id: 'ops.diagnostics',
      labelKey: 'act_diagnostics',
      descriptionKey: 'act_diagnostics_desc',
      scope: 'account',
      risk: 'read',
      overlay: true,
      shortcut: '',
      exclusive: null,
    },
    {
      // «تحليل الاستهلاك»: reads the selected line's billing-cycle usage
      // (already read for the screen), shows the verdict in «التفاصيل» and
      // copies a report. No default shortcut — eligible, left to a person.
      id: 'ops.usageAnalysis',
      labelKey: 'act_usage_analysis',
      descriptionKey: 'act_usage_analysis_desc',
      scope: 'account',
      risk: 'read',
      overlay: true,
      shortcut: '',
      exclusive: null,
    },
    {
      id: 'ops.exportAccounts',
      labelKey: 'act_export_accounts',
      descriptionKey: 'act_export_accounts_desc',
      scope: 'login',
      risk: 'read',
      overlay: false,
      shortcut: '',
      exclusive: null,
    },
    {
      id: 'starlink.logout',
      labelKey: 'act_logout',
      descriptionKey: 'act_logout_desc',
      scope: 'login',
      risk: 'write',
      overlay: false,
      shortcut: null,
      exclusive: null,
    },
    {
      id: 'levant.toggleOverlay',
      labelKey: 'act_toggle_overlay',
      descriptionKey: 'act_toggle_overlay_desc',
      scope: 'ui',
      risk: 'read',
      overlay: false,
      shortcut: 'Alt+Shift+KeyL',
      exclusive: null,
    },
    {
      id: 'auth.fetchCode',
      labelKey: 'get_code_idle',
      descriptionKey: 'act_fetch_code_desc',
      scope: 'auth',
      risk: 'read',
      overlay: false,
      shortcut: 'Alt+Shift+KeyG',
      exclusive: null,
    },
    {
      id: 'auth.resetPassword',
      labelKey: 'reset_password_idle',
      descriptionKey: 'act_reset_password_desc',
      scope: 'auth',
      risk: 'read',
      overlay: false,
      shortcut: '',
      exclusive: null,
    },
  ].map((entry) => Object.freeze(entry)));

  const BY_ID = Object.freeze(Object.fromEntries(CATALOG.map((entry) => [entry.id, entry])));

  /** The entry for an id, or null — never a guess for an unknown one. */
  const get = (id) => (typeof id === 'string' && Object.prototype.hasOwnProperty.call(BY_ID, id) ? BY_ID[id] : null);

  /** Actions a keyboard shortcut may invoke, assigned by default or not. */
  const shortcutEligible = () => CATALOG.filter((entry) => entry.shortcut !== null);

  globalThis.OPS_ACTION_CATALOG = {
    ACCOUNT_OPS,
    entries: CATALOG,
    get,
    shortcutEligible,
  };
})();
