---
description: Use this skill when adding or modifying design tokens, component-level visual decisions, or shared CSS classes in `resources/css/app.css` — palette additions, shadow / radius / spacing conventions, button variants, card variants, sidebar item shapes, badge variants, table styles, the auth-card shape, the hero-card shape, the empty / loading / error visual conventions. Covers the "calm warm-paper" aesthetic the platform commits to (warm-paper bg, deep teal primary, gold accent, ink text, soft cream cards). Do NOT use for: page composition / layout decisions (use `platform-react-spa`); RTL-specific concerns (use `platform-rtl-arabic`); admin-only visualisations like the analytics chart implementation (use `platform-react-spa`); tokens used inside Chrome extensions (use `platform-chrome-extensions` — extensions have their own scoped styles).
---

# platform-ui-design-system

## Scope

The platform's visual language. One stylesheet (`resources/css/app.css`) carries every token and shared class. Components compose those — they don't ship their own colours or shadows.

## Tokens (`:root`)

```css
--bg:          #F7F2E8;   /* warm paper */
--card:        #FFFFFF;
--card-soft:   #FAF6EC;   /* cream */
--line:        #E5DCC9;   /* very light beige */
--line-strong: #D6C9AC;
--ink:         #102327;   /* dark navy */
--ink-soft:    #4B5E60;
--ink-mute:    #8A8073;

--teal:        #0F4F4D;   /* primary */
--teal-deep:   #0B3D3B;
--teal-soft:   #1A716E;
--teal-tint:   rgba(15, 79, 77, 0.08);

--gold:        #B78D3A;   /* accent */
--gold-soft:   #D4B273;

--danger:      #A43232;
--danger-bg:   #FDECEA;
--warn:        #B35900;
--warn-bg:     #FFF4E5;
--success:     #1A7F37;
--success-bg:  #E7F5EC;

--shadow-sm:   …;
--shadow:      …;
--shadow-lg:   …;

--radius-sm:   10px;
--radius:      14px;
--radius-lg:   18px;

--sidebar-w:   240px;
```

## Aesthetic principles (always)

- **Calm beats loud.** Generous spacing. Soft shadows. No neon, no high-saturation primary colour.
- **Warm paper, not cool grey.** Background `#F7F2E8`, never `#F5F5F5` or pure white.
- **Teal carries identity.** Sidebar, primary buttons, hero accents.
- **Gold is the accent for moments.** Active sidebar item, special highlights — not for body buttons.
- **Cards have soft borders.** `1px solid var(--line)` plus `--shadow-sm`. No heavy black borders.
- **Radius 14–20px.** Pill-shaped tags use 999px.
- **Ink text on warm paper.** `--ink` for body, `--ink-soft` for descriptions.

## Shared component classes

### Layout shell
- `.app-shell` — grid with the sidebar on the right, main content on the left (RTL: physically right, logically start)
- `.sidebar`, `.sidebar__brand`, `.sidebar__nav`, `.sidebar__item`, `.sidebar__item--active`, `.sidebar__icon`, `.sidebar__user`
- `.app-main`, `.app-topbar`, `.app-topbar__greeting`

### Page header
- `.page-header`, `.page-header h1`, `.page-header .sub`, `.page-actions`, `.gold-rule` (dashed beige separator under the header)

### Cards
- `.card`, `.section-card`, `.card--soft`, `.hero` (with `.hero__top`, `.hero__icon`, `.hero__title`, `.hero__status`, `.hero__actions`)

### Buttons
- `.btn` — primary teal
- `.btn-secondary` — white with line border
- `.btn-accent` — gold
- `.btn-danger`, `.btn-danger-outline`, `.btn-ghost`, `.btn-sm`, `.btn-block`
- `.link-btn` — text-link button

### Forms
- `.field label`, `.field input`, `.field select`, `.field textarea`
- `.field .hint`, `.field .err`

### Pills / badges
- `.badge`, `.badge-ok`, `.badge-warn`, `.badge-error`, `.badge-soft`

### Tables
- `.admin-table-wrap`, `.admin-table-wrap--scroll` (horizontal scroll on narrow widths)
- `.admin-table` with conventional `th`/`td` styling

### Stats / metrics
- `.stats-grid` (auto-fit responsive grid), `.stat`, `.stat__label`, `.stat__value`, variants `.stat__value--ok` / `--error`
- `.metric-grid`, `.metric-card`, `.metric-label`, `.metric-value`

### Dashboard hero / quick actions
- `.hero` (described above), `.tools-grid`, `.tool-card`, `.quick-actions`, `.quick-action`, `.quick-action__icon`

### Extensions Hub
- `.step-flow`, `.step-flow__item`, `.step-flow__num`, `.step-flow__txt`, `.step-flow__caption`
- `.ext-grid`, `.ext-card`, `.ext-card__icon`, `.ext-card__title`, `.ext-desc`, `.ext-meta`, `.ext-meta__item`, `.ext-actions`
- `.ext-install`, `.ext-install-title`, `.ext-install-preamble`, `.ext-install-steps`, `.ext-install-warn`
- `.ext-help-links`, `.ext-help-links__title`, `.ext-help-links__list`, `.ext-help-link`, `.ext-help-link__icon`, `.ext-help-link__title`

### Auth shell
- `.auth-shell`, `.auth-card` — used on `/login`, `/setup-2fa`, `/two-factor`, `/invite`. The `.tile-bg` modifier paints a faint Damascene pattern as backdrop.

### Modal
- `.modal-overlay`, `.modal`, `.modal h3`, `.modal .row`

### Misc
- `.alert`, `.alert-error`, `.alert-warn`, `.alert-success`
- `.empty`, `.footer-note`
- `.kv` (definition-list grid), `.avatar`, `.avatar--lg`, `.avatar--teal`
- `.chips`, `.chip`, `.chip--active` — filter chips
- `.tabs`, `.tab`, `.tab--active`
- `.danger-zone`
- `.minichart` + child classes
- `.recovery-grid`, `.recovery-code`
- `.spinner`, `.skel`
- `.two-col` — generic two-column layout helper

## Common tasks

### Adding a new component
1. Compose with existing classes first. The platform's surfaces almost always express new screens by combining `.card` / `.stats-grid` / `.btn-*` / etc.
2. If you need a new shape: add a `.<area>__<part>` class in `app.css` near related classes.
3. Use tokens (`--teal`, `--ink`, etc.) — never hard-code hex.
4. Mirror Soft shadow conventions (`var(--shadow-sm)` for cards, `var(--shadow)` for hero, `var(--shadow-lg)` for modals).

### Adding a new colour token
- Justify it. Most needs are met by the existing palette.
- If genuinely new: add to `:root` in `app.css` with a comment explaining the use case.
- Don't add a "brand 2" or "brand 3" colour to feature a sub-product. The platform identity is the teal/gold pair.

### Tweaking spacing / radius
- Tokens exist for a reason. If a button feels too tight, adjust the `.btn` padding directly — don't add `padding: 0.5rem` inline.

## Anti-patterns

- Hard-coded hex colours in JSX style props or component-level CSS.
- A new CSS framework (Tailwind, Material UI) — the design system is plain CSS by choice; the existing tokens cover everything.
- Per-page `<style jsx>` blocks. CSS goes in `app.css`.
- Dark theme variants — out of scope. The platform is a single light theme.
- `box-shadow: 0 0 20px rgba(0,0,0,0.5)` — too heavy. Use `--shadow*` tokens.
- A new "primary" button variant. There are already four (`btn`, `btn-secondary`, `btn-accent`, `btn-danger`). Pick one.

## Related files

- `resources/css/app.css` — the entire stylesheet
- `resources/views/app.blade.php` — font loads (`Tajawal`, `Cairo`)

## Out of scope (redirect)

- Page composition decisions → `platform-react-spa`
- RTL specifics (logical edges, mirroring, fonts) → `platform-rtl-arabic`
- Analytics chart implementation → `platform-react-spa` + `MiniChart.tsx`
- Chrome extension styling → `platform-chrome-extensions` (extensions have their own scoped CSS)
