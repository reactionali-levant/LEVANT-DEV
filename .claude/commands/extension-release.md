---
description: Build, verify, and ship a Chrome extension ZIP after a change to extension code
---

# Extension Release

Run after merging a change that touched `extension/` or `extensions/<key>/`. The Hub serves whatever ZIP is on disk; if you don't rebuild, employees will keep installing the old version.

## Step 1: Identify which extension(s) changed

```bash
git log <last-deployed>..HEAD --name-only -- extension/ extensions/
```

| Path | Recipe key |
|---|---|
| `extension/*` | `starlink-mail-helper` (default) |
| `extensions/levant-report-helper/*` | `levant-report-helper` |

## Step 2: Bump the manifest version

The version on the `chrome://extensions/` card is the user's tell that they got the new code. Bump it on every shipped change:

- `extension/manifest.json` → `version` field
- `extensions/levant-report-helper/manifest.json` → `version` field

Conventions: 0.x.y for backwards-compatible UI tweaks; bump minor (0.X.0) for changes to flow / messaging / new buttons.

## Step 3: Build the ZIP(s)

```bash
# Mail helper
php artisan platform:build-extension-release --force

# Report helper
php artisan platform:build-extension-release --key=levant-report-helper --force
```

The command:
- Walks the recipe's allow-list of files / dirs
- Refuses anything matching the deny-list (`.env`, `.pem`, `.key`, `node_modules`, `.git`, `auth.json`, `secret`, `password`, `/dist/`, `/build/`, `.log`, `.swp`, `.DS_Store`)
- Writes to a `.tmp` and atomically renames into place

## Step 4: Verify the manifest in the ZIP

```bash
unzip -p storage/app/private/extensions/starlink-mail-helper.zip manifest.json | grep version
unzip -p storage/app/private/extensions/levant-report-helper.zip manifest.json | grep version
```

Should match what you bumped in Step 2.

## Step 5: Spot-check what's in the ZIP

```bash
unzip -l storage/app/private/extensions/starlink-mail-helper.zip
```

Check:
- All required files present (manifest, background, content, popup, options, etc.)
- No `*.pem` (would be a critical leak)
- No `.env`, `*.log`, `*.swp`, `auth.json`
- No `_locales/` if the manifest doesn't declare `default_locale`

## Step 6: Tell the user

Server steps for this release:

```bash
git pull origin main

# REQUIRED before the build if config/extensions_packaging.php changed
# (e.g. a new recipe was added). The build command reads recipes via
# config('extensions_packaging.*'), which is served from the cached
# config — running build first will fail with "Unknown --key=..." even
# though the file on disk is updated.
php artisan config:cache

php artisan migrate --force                                                      # if a migration shipped (e.g. new browser_extensions row)
php artisan platform:build-extension-release --force                              # mail helper, if changed
php artisan platform:build-extension-release --key=levant-report-helper --force  # report helper, if changed
php artisan platform:build-extension-release --key=<new-key> --force              # any new recipe added in this release

sudo systemctl reload php8.3-fpm                                                 # opcache refresh
```

Employee steps (paste into the announcement):

> النسخة الجديدة من الإضافة جاهزة على لوحة الأدوات.
> ١. افتحوا صفحة الإضافات على المنصّة وأعيدوا تنزيل الحزمة.
> ٢. فُكّوا الضغط على نفس المجلد (أو مجلد جديد).
> ٣. افتحوا `chrome://extensions/` واضغطوا 🔄 على بطاقة الإضافة.
> ٤. اضغطوا Ctrl+Shift+R على صفحة Starlink لإعادة تحميل سكربت المحتوى.
> رقم النسخة على البطاقة لازم يكون: 0.X.Y

## Critical rules

- **Never regenerate `manifest.key`** for the mail helper. Regenerating breaks every paired employee.
- **Never include `*.pem` in the ZIP**. The deny-list refuses it; the `.claude/settings.json` hook also refuses writes to `*.pem` files.
- **Never use the Web Store path.** It was attempted and rolled back. Sideload only.

## Output

```
## Extension Release

### Changed
- [path] (recipe: <key>)

### Manifest version
- [old] → [new]

### Build
- [✓] ZIP rebuilt at [path]
- [✓] Manifest version verified inside the ZIP
- [✓] No secrets in the ZIP

### Server step
[php artisan command(s)]

### Employee message
[Paste the Arabic announcement above with the new version number]
```
