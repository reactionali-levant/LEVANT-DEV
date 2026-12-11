---
description: Use this skill when writing or reviewing user-facing copy, page layout, or CSS for the SPA — anything that involves Arabic text, RTL direction, logical edges, font selection, or digit display. Covers the always-on `<html dir="rtl" lang="ar">` baseline, the strings catalog at `resources/js/i18n/ar.ts`, RTL-safe CSS rules (logical edges, mirrored icons, scrollbar position), font fallbacks (Tajawal, Cairo), digit policy (Arabic-Indic vs. Western), and the discipline of routing all copy through the catalog. Do NOT use for: SPA architecture / API client / routing / state (use `platform-react-spa`); design-token additions (use `platform-ui-design-system`); admin-side strings that change the API contract (use `.claude/rules/api-contract.md`); Chrome extension UI (use `platform-chrome-extensions` — extension UI is also Arabic but follows separate manifest and i18n discipline).
---

# platform-rtl-arabic

## Scope

The discipline that keeps the platform Arabic-first and RTL-correct. Applies to anything an employee sees: SPA pages, modals, toasts, error messages, table headers, button labels, the Hub.

## Always-on baseline

- `<html dir="rtl" lang="ar">` set globally in `resources/views/app.blade.php`.
- Body font: `Tajawal` for body, `Cairo` for headings (loaded via `app.blade.php`).
- Every user-facing string lives in `resources/js/i18n/ar.ts`. **Inline Arabic strings in components are an anti-pattern.**

## Strings catalog discipline

`resources/js/i18n/ar.ts` is a single flat object. Conventions:

- Keys are snake_case, namespaced by surface: `dash_*`, `admin_users_*`, `tg_*`, `cr_*`, `pse_*`, `nav_*`.
- Function-shaped entries when a string needs interpolation:
  ```ts
  dash_hero_welcome: (name: string) => `أهلاً ${name} 👋`,
  pager_page: (p: number, last: number) => `صفحة ${p} من ${last}`,
  ```
- Add new keys near related ones; keep the file scannable.
- Don't reuse a key in two unrelated places — if Arabic copy diverges later, you can't change one without changing the other.

## RTL-safe CSS

Use logical edges in `resources/css/app.css` and inline styles. NEVER `left` / `right` for layout:

| ❌ Don't | ✅ Do |
|---|---|
| `margin-left: 8px` | `margin-inline-start: 8px` |
| `padding-right: 12px` | `padding-inline-end: 12px` |
| `text-align: left` | `text-align: start` |
| `border-left: …` | `border-inline-start: …` |
| `flex-direction: row` (when child order matters) | `flex-direction: row` (it auto-mirrors under `dir="rtl"`) |

Position-related properties (`top`, `bottom`) stay physical. `right`/`left` for fixed/absolute positioning is sometimes necessary (e.g. `bottom-right` corner of the viewport for a floating button) — but for layout/spacing, always logical.

## Mirrored icons

Some icons are direction-aware (back arrow, chevron, send icon). Under `dir="rtl"`, browsers mirror SVG elements that use logical properties; for raw `<svg>` icons whose visual direction matters, apply:

```css
[dir="rtl"] .icon-back { transform: scaleX(-1); }
```

Today the project uses inline SVG icons in `Sidebar.tsx` and `MiniChart.tsx` — they're geometric and don't need mirroring. New direction-aware icons should be tested in RTL.

## Digit policy

Arabic-Indic vs. Western digits is an editorial choice, not a localisation rule. The platform uses **Western digits** (`0123456789`) consistently because:
- Codes are 6-digit verification codes — Western is what employees see in the email
- Counts in stat cards (today's requests, etc.) are clearer in Western for technical users
- The Telegram bot replies in Western digits

If a copy of an Arabic-language text source uses Arabic-Indic (e.g. `٢٠٢٦`), keep them as-is in that source — don't convert. Don't mix in the same string.

## Date / time formatting

`new Date().toLocaleString('ar')` produces an Arabic-locale-formatted timestamp. Acceptable for human display. For sortable / canonical timestamps in the API, ISO-8601 strings.

## Toasts and inline errors

- Friendly Arabic copy via `friendlyMessage(err, ar.<key>)` from `resources/js/api/client.ts`.
- Map known status codes / error codes to specific Arabic keys; everything else falls through to `ar.generic_error`.
- NEVER surface a raw English HTTP error to the user.

## Common tasks

### Adding a new page with Arabic copy
1. Strings → add keys to `i18n/ar.ts` near related ones.
2. CSS → use logical edges (`margin-inline-start`, etc.).
3. Wire up via `import { ar } from '../i18n/ar'`.
4. Verify RTL flow: read order, alignment, button order make sense for an Arabic reader.

### Renaming an existing string
- Update `i18n/ar.ts` AND every consumer in the same edit. The TypeScript compiler flags missing keys; let it.

### Adding a number that needs digit-aware formatting
- Default to `String(n)` — produces Western digits.
- For Arabic-Indic when needed: `n.toLocaleString('ar-EG')`. Use sparingly — see digit policy above.

### Direction-aware icon
- If the icon visually points (back/forward arrow), test under `dir="rtl"`.
- Mirror with `transform: scaleX(-1)` if it doesn't auto-mirror.

## Gotchas

- **Hard-coded `text-align: left`** in component-level CSS: silently breaks under RTL. Use `text-align: start`.
- **Mixing Arabic-Indic and Western digits** in the same string reads as broken. Pick one per string.
- **`flex-direction: row-reverse`** is usually wrong — let the browser handle it via `dir="rtl"`.
- **`<input type="number">` step buttons** appear on a different side under RTL. If you depend on their position visually, account for it.
- **String interpolation with template literals** keeps Arabic readable. `Hello ${name}` is fine; manual concatenation with leading/trailing spaces sometimes isn't.
- **Inline-styled emoji icons** flip correctly because they're treated as text; SVG icons don't unless mirrored explicitly.

## Related files

- `resources/views/app.blade.php` — `<html dir="rtl" lang="ar">` + font loads
- `resources/js/i18n/ar.ts` — every user-facing string
- `resources/css/app.css` — logical-edge CSS
- `resources/js/api/client.ts` — `friendlyMessage` mapping

## Out of scope (redirect)

- SPA architecture (routing, hooks, API client) → `platform-react-spa`
- Design tokens, component visual decisions → `platform-ui-design-system`
- API contract / error codes → `.claude/rules/api-contract.md`; each endpoint's contract and the code registry → `docs/contracts/`
- Chrome extension UI strings (also Arabic, separate i18n catalog) → `platform-chrome-extensions`
