---
description: Chrome MV3 extension conventions for all three bundled extensions
globs: ["extension/**/*", "extensions/**/*", "config/extensions_packaging.php", "app/Platform/Console/BuildExtensionReleaseCommand.php"]
---

# Chrome extension conventions

## Four extensions in this repo

| Key | Source | Output ZIP | Status |
|---|---|---|---|
| `starlink-mail-helper` (default) | `extension/` | `storage/app/private/extensions/starlink-mail-helper.zip` | active |
| `levant-ops-report` | `extensions/levant-ops-report/` | `storage/app/private/extensions/levant-ops-report.zip` | disabled — retired into the unified extension; not a working rollback (see below) |
| `levant-report-helper` | `extensions/levant-report-helper/` | `storage/app/private/extensions/levant-report-helper.zip` | disabled; superseded twice over |
| `levant-supplier-billing` | `extensions/levant-supplier-billing/` | `storage/app/private/extensions/levant-supplier-billing.zip` | active — **supplier only, not in the Hub** |

`levant-report-helper` was superseded by `levant-ops-report` (which folded the
quick-report buttons and the ops report into one), and `levant-ops-report` was in
turn folded into the unified extension (`extension/`), which sends its report
through LEVANT. Both catalog rows are `disabled`. The folders are still in the
repository, but they are NOT a working rollback: the ops-report send was removed
with its leaked bot token, and its billing flow picks the mailbox in the browser
from a hard-coded block-list and POSTs it to Starlink, bypassing
`BillingAccountAllocator`. Flipping a catalog row back to `active` would
re-publish that flow. Deleting them is an open owner decision.

Each is packaged via the same command, parameterised by `--key`:

```bash
php artisan platform:build-extension-release --force                              # default = mail helper
php artisan platform:build-extension-release --key=levant-ops-report --force      # ops report (disabled; not a working rollback)
php artisan platform:build-extension-release --key=levant-report-helper --force   # report helper (disabled)
php artisan platform:build-extension-release --key=levant-supplier-billing --force # supplier billing capture
```

Recipes (allowed files, allowed dirs, source path, output path) live in `config/extensions_packaging.php`. Adding a new extension is config + a new directory; no command code change needed.

## MV3 invariants
- `manifest_version: 3` — never downgrade to MV2.
- Service worker only (`background.service_worker`), no persistent background page.
- Narrow `host_permissions` — never `<all_urls>`. Reach for `optional_host_permissions` if the user grants the backend host at runtime via the options page.
- `content_security_policy.extension_pages: "script-src 'self'; object-src 'self'; base-uri 'self'"`. No remote scripts.

## Pinned `manifest.key`
The mail helper's `key` field embeds the public RSA-2048 SubjectPublicKeyInfo. This pins the extension ID to `fhkdgaoppgkccolanmbiifjhfehneihb` for every employee install.

**Never regenerate.** Doing so changes the ID for every install, which:
- breaks every paired token (paired tokens are bound to the extension origin),
- forces every employee to re-pair,
- invalidates `ALLOWED_ORIGINS` config on the backend.

The matching private PEM lives **outside** the repo. If a contributor accidentally drops a `*.pem` into `extension/`, the build deny-list refuses to ship it AND the `.claude/settings.json` hook blocks writes to `*.pem` files entirely.

## Distribution model
**Sideload only.** Employees download a ZIP from the Hub, unzip, load via `chrome://extensions/` → Developer mode → "Load unpacked".

The Chrome Web Store path was attempted and dropped — captcha-bound auth flows make server-side automation brittle. The `webstore` build target was rolled back in favour of staying on sideload. Don't reintroduce it without a concrete reason.

## Build allow-list
Per-recipe `allowed_files` lists every file shipped. Anything not listed is excluded by default. Cross-cutting deny-list (always wins): `.env`, `.pem`, `.key`, `.p12`, `.pfx`, `node_modules`, `.git`, `auth.json`, `secret`, `password`, `/dist/`, `/build/`, `.log`, `.swp`, `.DS_Store`. See `app/Platform/Console/BuildExtensionReleaseCommand.php`.

## Authorization on the extension side
- The Sanctum bearer token lives only in `chrome.storage.local` of the extension. Never in a content script. Never in the page DOM.
- Background service worker validates message origin (`isAllowedTabUrl`) before running any handler.
- Network calls happen only from the background SW. Content scripts ask the SW to fetch.
- The token must carry the `module.starlink.code.request` ability to use the code endpoint. Token-ability gate is enforced server-side (`token.ability:module.starlink.code.request` middleware).

## Pairing flow
1. User on the dashboard generates a code (5-min hashed pairing code).
2. Extension Options page exchanges the code at `POST /api/platform/pairing/exchange` (cors, no cookies).
3. Backend mints a Sanctum bearer token with the module ability and per-user device cap.
4. Extension stores the token in `chrome.storage.local`.

Codes are one-time-use under a DB row lock. The exchange endpoint is rate-limited and audit-logged on every miss with sanitised IP/UA.

## Content script discipline
- Run at `document_idle`. Never `document_start`.
- Inject UI via `createElement` + `textContent`. Do not inject untrusted strings as innerHTML.
- Watch for SPA route changes (history.pushState patches + 1s polling fallback). Mount/unmount UI accordingly.
- Auto-fill via React-aware setter when interacting with MUI inputs (`HTMLInputElement.prototype.value` setter dispatcher pattern).
- Never auto-submit a form that has side effects. The user clicks Submit; we just prep.

## Versioning
- Bump `manifest.json` version on every shipped change. The version on the Chrome extensions card is the user's tell that they got the new code.
- Semver-flavoured: 0.4.x for backwards-compatible UI tweaks, bump minor for feature flow changes.

## No secrets in a sideloaded client

The ops-report extension shipped a Telegram bot token as a literal in
`content.js`. That file is not a server file — employees unzip the package and
load the unpacked folder themselves, so every installer had the credential in
plain text on disk.

A sideloaded extension can hold a token that is **minted for one person and
revocable per person** — that is what the mail helper's pairing flow produces.
It cannot hold a shared secret, because there is no such thing as a shared
secret in a folder fifty people opened.

If an extension needs to reach a third party that requires a credential, the
credential stays on our server and the extension calls us instead.

Secret-scan the built ZIP before shipping a new revision.

**The exception is over, and there is no other.** `levant-ops-report` carried a
Telegram bot token from 2026-08-26 as an explicitly accepted temporary decision,
pending the server-side integration. That integration landed — the unified
extension sends its report through `POST /api/starlink/operations/report` and
LEVANT holds the credential — so as of 2026-09-07 the token is gone from both
`extensions/levant-ops-report/` and `extensions/levant-report-helper/`, and the
catalog row is disabled so the Hub points employees at the unified build.

**The build now REFUSES a package containing a credential.** The deny-list was
filename-based, which is exactly why a token inside an ordinary `content.js`
shipped for months; `ExtensionSecretScanner` reads content and
`platform:build-extension-release` exits non-zero on a hit. Do not add a
suppression — keep the credential on the server and have the extension call
LEVANT.

**Deleting the constant did not revoke it.** The value is in this repository's
history and on every machine that installed the package, so it stays
compromised until it is revoked in BotFather — an open item in
`docs/project/OPERATIONS.md` § 11.

## The one extension employees never see

`levant-supplier-billing` goes to the **Starlink supplier**, not to staff. It is
packaged by the same command and deliberately **not listed in the Hub catalog**:
the Hub is the employee distribution channel, and an external party has no
business browsing the internal tool catalogue to reach one download. It is sent
to them directly.

Three things follow from the audience, and none of them are optional:

- **No pinned `manifest.key`.** The opposite of the mail helper's rule, for the
  opposite reason: nothing is bound to a stable extension ID here, so
  regenerating costs a re-install and nothing else.
- **No secret, of any kind.** Its whole authority is a pairing token minted for
  one named person and revocable per person. `SupplierExtensionPackageTest`
  scans every shipped file for a bot token, a bearer literal, a Sanctum token
  and an assigned credential, and fails the build on any of them.
- **Its token carries one ability.** `module.starlink.provider_billing`, a THIRD
  ability rather than a widening of `module.starlink.operations` — which would
  have handed a supplier the billing allocator and the operations report relay.

It also reads the provider's selected account by observing the host page's own
`accountNumber=` requests from a `world: "MAIN"` content script. That is exact:
the page has already decided and the extension copies the answer. It does **not**
use `?limit=1` + `results[0]`, and it does **not** regex-scan localStorage,
sessionStorage and cookies the way `levant-ops-report` still does — on a login
holding seventy-four accounts, a guess is wrong seventy-three times out of
seventy-four, and this one writes money.

## Anti-patterns to refuse
- `<all_urls>` host permissions.
- Persistent background page.
- Bundling `.pem` files.
- Network calls from content scripts.
- Token in page DOM / page localStorage.
- Auto-submitting forms.
- Regenerating `manifest.key`.
- A bot token, API key or any shared secret in extension source.
- Adding an extension by editing `BuildExtensionReleaseCommand` instead of `config/extensions_packaging.php`.
