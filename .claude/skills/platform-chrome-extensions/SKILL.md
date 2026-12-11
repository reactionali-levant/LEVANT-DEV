---
description: Use this skill when touching either Chrome extension — `extension/` (the mail / code helper, key `starlink-mail-helper`) or `extensions/levant-report-helper/` (the account-page report helper). Covers `manifest.json` (MV3, host_permissions, content_security_policy, the pinned `key` field on the mail helper), background service workers, content scripts, popup / options pages, message dispatch and origin allow-listing, the build command `php artisan platform:build-extension-release` and its config in `config/extensions_packaging.php`, the packaging deny-list, the pairing exchange flow, and the sideload distribution model. Also use when adding a third extension to the catalog. Do NOT use for: backend endpoints the extension calls (use `platform-laravel-backend`); the HTTP contract / error codes (use `.claude/rules/api-contract.md`); pairing service implementation, token-ability gating, or Sanctum bearer specifics (use `platform-trust-sensitive`); the SPA-side Hub display of extensions (use `platform-react-spa`).
---

# platform-chrome-extensions

## Scope

Both bundled extensions, their packaging command, the registry row that surfaces each on the Hub, and the discipline around shipping them. Sideload only — the Web Store path was attempted and dropped.

## Two extensions

| Key | Source | Output ZIP | Manifest `key` pinned? |
|---|---|---|---|
| `starlink-mail-helper` (default) | `extension/` | `storage/app/private/extensions/starlink-mail-helper.zip` | YES — never regenerate |
| `levant-report-helper` | `extensions/levant-report-helper/` | `storage/app/private/extensions/levant-report-helper.zip` | NO — local-only ID, doesn't matter |

Recipes (allowed files, allowed dirs, source path, output path) live in `config/extensions_packaging.php`. Adding a new extension is config + a new directory; no command code change needed.

## MV3 invariants

- `manifest_version: 3` — never downgrade.
- Service worker only (`background.service_worker`), no persistent background page.
- Narrow `host_permissions` — never `<all_urls>`. Reach for `optional_host_permissions` if the user grants the backend host at runtime via the Options page.
- `content_security_policy.extension_pages: "script-src 'self'; object-src 'self'; base-uri 'self'"`. No remote scripts.
- No `default_locale` field unless `_locales/<lang>/messages.json` exists (Chrome refuses to load otherwise — even with strings inlined into the manifest).

## Pinned `manifest.key` (mail helper only)

The mail helper's `key` field is the public RSA-2048 SubjectPublicKeyInfo. This pins the extension ID to `fhkdgaoppgkccolanmbiifjhfehneihb` for every install.

**Never regenerate.** Doing so:
- breaks every paired token (paired tokens are bound to the extension origin)
- forces every employee to re-pair
- invalidates `ALLOWED_ORIGINS` in production `.env`

The matching private PEM lives **outside** the repo. The `.claude/settings.json` hook hard-blocks writes to `*.pem` so an accidental copy can't ship. The build command's deny-list refuses `*.pem` in case one ever does land in the source tree.

## Distribution

**Sideload only.** Employees:
1. Open the Hub at `/extensions`.
2. Click Install → downloads the ZIP.
3. Unzip locally.
4. `chrome://extensions/` → Developer mode → Load unpacked → select the unzipped folder.

The Web Store path was attempted and **rolled back** — captcha-bound auth flows make server-side automation brittle. Don't reintroduce the `webstore` build target.

## Build command

```bash
php artisan platform:build-extension-release [--key=<key>] [--out=<path>] [--force]
```

- Default key is the configured `extensions_packaging.default` (`starlink-mail-helper`).
- `--out` overrides the output path (used by tests).
- `--force` skips the "overwrite?" prompt.

The command:
1. Reads the recipe for the requested key.
2. Walks `allowed_files` and (recursively) `allowed_dirs`.
3. Runs each candidate path through the global deny-list. Anything matching `.env`, `*.pem`, `*.key`, `*.p12`, `*.pfx`, `node_modules`, `.git`, `auth.json`, `secret`, `password`, `/dist/`, `/build/`, `*.log`, `*.swp`, `.DS_Store` is refused.
4. Writes to a `.tmp` next to the target, then atomically renames. Failure leaves no partial ZIP behind.

## Pairing flow (mail helper)

1. User on the SPA generates a pairing code (`POST /api/platform/pairing` — fresh-2FA gated). 5-minute TTL, hashed at rest, one-time use under DB row lock.
2. Extension Options page sends the code to `POST /api/platform/pairing/exchange` (the only public-from-extension endpoint, in `routes/api.php`). cors, no cookies.
3. Backend mints a Sanctum bearer token with the `module.starlink.code.request` ability. Per-user paired-token cap enforced (5).
4. Extension stores the token in `chrome.storage.local`.
5. Subsequent calls go to `/api/starlink/*` with `Authorization: Bearer <token>`.

## Authorization on the extension side

- Bearer token lives only in `chrome.storage.local` of the extension. Never in a content script. Never in the page DOM.
- Background SW validates message origin (`isAllowedTabUrl`) before running any handler. Allowed tab URL paths: `/auth/*`, `/account/*`.
- Network calls happen only from the background SW. Content scripts ask the SW to fetch.

## Content script discipline

- Run at `document_idle`. Never `document_start`.
- Inject UI via `createElement` + `textContent`. Never inject untrusted strings as innerHTML.
- Watch SPA route changes (history.pushState patches + 1s polling fallback). Mount/unmount UI accordingly.
- React-aware value setter for MUI inputs (`HTMLInputElement.prototype` `value` setter dispatcher pattern).
- Never auto-submit a form with side effects. Surface UI; user clicks Submit.
- Single-injection guard via a `window.__<key>Loaded` flag. Reloading the extension on a stale tab won't re-inject — Ctrl+Shift+R does.

## Versioning

Bump `manifest.json` `version` on every shipped change. The version on the Chrome card is the user's tell. Conventions: `0.x.y` for backwards-compatible UI tweaks; bump minor for flow / messaging / new buttons.

## Common tasks

### Adding a third extension
1. Create `extensions/<key>/` with `manifest.json`, content script, etc.
2. Add a recipe to `config/extensions_packaging.php`:
   ```php
   '<key>' => [
       'source' => 'extensions/<key>',
       'output' => 'app/private/extensions/<key>.zip',
       'allowed_files' => ['manifest.json', 'content.js', 'styles.css', ...],
       'allowed_dirs'  => ['icons'],
   ],
   ```
3. Add a row to `browser_extensions` (migration or admin UI) with the `download_path` matching the recipe's output.
4. Build: `php artisan platform:build-extension-release --key=<key> --force`.
5. Hub auto-detects the file; the install button streams it.

### Updating a manifest field
- Bump `version`.
- For host permission changes: update `host_permissions` AND the recipe's allowed paths AND the background SW's `isAllowedTabUrl` if a new path scheme is introduced.

### Updating a content script
- Edit, run `node -c <file>` to lint syntax.
- Bump manifest version.
- Build the ZIP locally to confirm it packages cleanly.

## Gotchas

- **Stale content script after extension reload.** Chrome doesn't re-inject content scripts when the extension reloads — only on next page navigation. Hard-reload the Starlink tab (Ctrl+Shift+R) after `chrome://extensions/` 🔄.
- **Service worker dormant.** First `chrome.runtime.sendMessage` after a long idle can silently fail to wake the SW. For UI-critical actions (opening a tab on click), prefer `window.open` from the content script itself — runs in user-gesture context, no SW round-trip.
- **`default_locale` without `_locales/`** → Chrome refuses to load. Either ship the catalog or omit the field.
- **Popup blockers.** `window.open` from outside a user-gesture click is blocked. Always inside the click handler, before any `await`.
- **MUI input + plain `input.value = …`** — React's onChange never fires, the form stays disabled. Use the `HTMLInputElement.prototype.value` setter to dispatch through React's tracking.
- **Stale storage after re-test.** `chrome.storage.session` survives across page reloads in the same browser session. Clear it manually if testing fresh-state flows.

## Related files

- `extension/manifest.json` + `extension/*` — mail helper source
- `extensions/levant-report-helper/manifest.json` + files — report helper source
- `config/extensions_packaging.php` — per-extension recipes
- `app/Platform/Console/BuildExtensionReleaseCommand.php` — the build command
- `app/Platform/Extensions/ExtensionRegistry.php` — Hub catalog read path
- `app/Platform/Web/ExtensionDownloadController.php` — Hub download endpoint
- `database/migrations/2026_05_02_000007_create_browser_extensions_table.php` — catalog schema
- `tests/Feature/Console/BuildExtensionReleaseTest.php` — packaging guarantees

## Out of scope (redirect)

- Backend endpoints the extension calls → `platform-laravel-backend`
- HTTP contract / error codes → `.claude/rules/api-contract.md`; each endpoint's contract and the code registry → `docs/contracts/`
- Pairing internals (code mint, token-ability gate, Sanctum specifics) → `platform-trust-sensitive`
- Hub display of extensions on the SPA → `platform-react-spa`
