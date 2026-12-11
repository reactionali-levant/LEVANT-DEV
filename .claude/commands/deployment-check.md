---
description: Pre-deployment sanity check + the exact server steps to run for the change at hand
---

# Deployment Check

Run before telling the user the server-side commands. Outputs the minimal, ordered command list for THIS change — not a generic checklist.

## Step 1: Identify what changed since the last deploy

```bash
git log <last-deployed-sha>..HEAD --stat
```

Or, if unsure, look at the most recent N commits and ask the user which point was last deployed.

## Step 2: Determine the necessary actions

For each kind of change, the required server step:

| Change | Server step |
|---|---|
| `composer.lock` changed | `composer install --no-dev --optimize-autoloader` |
| `package-lock.json` changed | `npm ci` |
| `resources/css/*` or `resources/js/*` or `resources/views/*.blade.php` changed | `npm run build` |
| New migration file in `database/migrations/` | `php artisan migrate --force` |
| Routes changed (`routes/*.php`, `app/Modules/*/routes/*.php`) | `php artisan route:cache` |
| Config changed (`config/*.php`) | `php artisan config:cache` |
| Blade views changed | `php artisan view:cache` |
| `extension/*` changed | `php artisan platform:build-extension-release --force` |
| `extensions/levant-report-helper/*` changed | `php artisan platform:build-extension-release --key=levant-report-helper --force` |
| Any backend code change (controllers, services, etc.) | `sudo systemctl reload php8.3-fpm` (so OPcache picks up new code) |

`config/extensions_packaging.php` change → both ZIPs may need rebuilding depending on which key changed.

## Step 3: Health checks after deploy

- `curl -fsS https://<host>/healthz` returns OK
- `curl -s -o /dev/null -w '%{http_code}\n' https://<host>/api/platform/me` returns 401 (no session)
- One known endpoint exercised end-to-end with a real session if the change touched its path

## Step 4: Trust-sensitive smoke (only if touched)

If the change touched any item in CLAUDE.md § 4:
- [ ] Login still works
- [ ] 2FA challenge still gates protected pages
- [ ] Admin RBAC still gates the admin section
- [ ] Pairing exchange still mints a token (if extension auth touched)
- [ ] `audit_events` is populating on a state change (peek the table after a smoke action)
- [ ] Telegram bot still resolves a known chat ID (if bot path touched)

## Step 5: Rollback plan (only if migration ran)

State explicitly:
- Which migration to roll back (`php artisan migrate:rollback --step=1`)
- Whether the rollback is destructive (loses data) or reversible
- The previous commit SHA to revert to

## Output (this is what to give the user)

```bash
cd /var/www/sl-helper

# 1. Pull
git pull origin main

# 2. PHP deps (only if composer.lock changed)
composer install --no-dev --optimize-autoloader

# 3. JS build (only if resources/* changed)
npm ci && npm run build

# 4. Migrations (only if a new migration shipped)
php artisan migrate --force

# 5. Refresh caches (route:cache after any route change, config:cache after any config change)
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 6. Rebuild extension ZIP(s) — only if extension/ or extensions/ changed
php artisan platform:build-extension-release --force
php artisan platform:build-extension-release --key=levant-report-helper --force

# 7. Reload PHP-FPM so OPcache picks up new code
sudo systemctl reload php8.3-fpm
```

Drop the steps that don't apply to THIS change. The user wants the minimal correct sequence, not a generic catch-all.

## Rule

A failed health check after deploy is not a "we'll fix it later" — it's a rollback trigger. Trust regressions and prod incidents are not negotiable.
