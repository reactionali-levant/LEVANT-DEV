---
description: Use this skill when touching the React + Vite SPA — pages in `resources/js/pages/`, components in `resources/js/components/`, the API client in `resources/js/api/`, the auth context in `resources/js/state/`, the Arabic strings catalog in `resources/js/i18n/ar.ts`, the design tokens in `resources/css/app.css`, the router setup in `resources/js/app.tsx`, or the SPA shell view `resources/views/app.blade.php`. Also use when adding a new admin page, a new sidebar entry, a new dialog, or wiring a new API call from the SPA. Do NOT use for: HTTP contract / error codes (use `.claude/rules/api-contract.md`); RTL specifics — logical edges, font fallbacks, `dir="rtl"` (use `platform-rtl-arabic`); design-system token additions (use `platform-ui-design-system`); trust-sensitive flows behind the SPA — auth, 2FA, RBAC, pairing, Telegram-link (use `platform-trust-sensitive`); backend endpoints the SPA calls (use `platform-laravel-backend`); Chrome extension code (use `platform-chrome-extensions`).
---

# platform-react-spa

## Scope

Everything in `resources/js/*`, `resources/css/app.css`, and `resources/views/app.blade.php`. The SPA is the only authenticated surface for employees on the desktop — every admin page, the Hub, the security/profile page, the help page.

## Stack

- React 18.3, Vite 5.4, TypeScript 5.6 strict
- `react-router-dom` 6.27 for routing
- `axios` for HTTP, configured once in `resources/js/api/client.ts`
- No additional state library — `AuthContext` for the auth user, local `useState` otherwise
- Plain CSS in `resources/css/app.css` with CSS custom properties as design tokens
- Arabic-first; `<html dir="rtl" lang="ar">` set globally

## Key conventions

### File layout
```
resources/js/
├── app.tsx                  # router root + providers
├── api/
│   ├── client.ts            # axios instance, CSRF, error normalisation
│   └── auth.ts              # all API call functions
├── state/
│   └── AuthContext.tsx      # the authenticated user
├── i18n/
│   └── ar.ts                # every user-facing string
├── components/
│   ├── AppShell.tsx         # sidebar + main content wrapper
│   ├── Sidebar.tsx
│   ├── Avatar.tsx
│   ├── MiniChart.tsx
│   ├── RequireAuth.tsx
│   └── RequireAdmin.tsx
└── pages/
    ├── DashboardPage.tsx
    ├── ExtensionsHubPage.tsx
    ├── AdminUsersPage.tsx
    ├── AdminUserDetailPage.tsx
    ├── AdminAnalyticsPage.tsx
    ├── AdminCodeRequestsPage.tsx
    ├── AdminAuditPage.tsx
    ├── AdminExtensionsPage.tsx
    ├── AdminStarlinkAccountsPage.tsx
    ├── HelpPage.tsx
    ├── PairingPage.tsx
    ├── ProfileSecurityPage.tsx
    ├── TokensPage.tsx
    ├── TwoFactorChallengePage.tsx
    ├── TwoFactorSetupPage.tsx
    ├── InviteAcceptPage.tsx
    └── LoginPage.tsx
```

### Routing
- All routes live in `resources/js/app.tsx`.
- Auth-gated pages wrap children in `<RequireAuth>` (or `<RequireAuth><RequireAdmin>` for admin-only).
- Server-side, the catch-all `Route::get('/{any?}', AppShellController::class)` returns the SPA shell for any non-API path.
- Vite hashes asset filenames; the SPA shell view picks them up via the `@vite` directive in `resources/views/app.blade.php`.

### API client
- All HTTP through `resources/js/api/client.ts`. It handles base URL, CSRF cookie fetch (Sanctum stateful), and error normalisation.
- API call functions live in `resources/js/api/auth.ts`. They're plain `async function`s returning typed results.
- Branch on `error.response?.status` + `error.response?.data?.code`, never on `error.message`.
- For unhandled errors, surface via `friendlyMessage(err, ar.<fallback_key>)`.

### Auth flow
1. `LoginPage` posts credentials → backend issues a session cookie → SPA redirects.
2. `RequireAuth` reads `useAuth().user`. Null → redirect to `/login` with `{ from: location }`.
3. After 2FA challenge, the session is "verified". `RequireAuth` (default `stage="verified"`) requires this.
4. Sensitive write endpoints return `403 { code: '2fa_fresh_required' }` if the session isn't recently re-verified. Pages catch this and `navigate('/two-factor', { state: { from: <return-here> } })`.

### Strings + i18n
- Every user-facing string lives in `resources/js/i18n/ar.ts`. Inline Arabic strings in components are an anti-pattern — one place to update.
- Function-shaped entries when interpolation is needed: `dash_hero_welcome: (name: string) => 'أهلاً ' + name`.
- Add new keys near related ones; keep the file scannable.

### Pages
- Page-level shell: `<AppShell>` → `<div className="page-header">` → `<div className="gold-rule">` → content cards.
- Loading + empty + error states all rendered. No infinite spinners.
- Admin pages live under the admin section of the sidebar; the route lives at `/admin/*`.

### Forms
- Cosmetic validation client-side (length, required). Server is the gatekeeper.
- After 422, show inline field errors mapped via the response's `errors` map.
- 403 + `2fa_fresh_required` → redirect through `/two-factor` with `from` in `state`.

### Styling
- Tokens in `resources/css/app.css` (`:root`). Use them — don't hard-code hex.
- Logical RTL edges: `margin-inline-start`, `padding-inline-end`, `start`/`end`. No `left`/`right` (see `platform-rtl-arabic`).
- New CSS classes go in `app.css` near related sections. No CSS framework.

### Building
- `npm run build` runs `tsc -b && vite build`. Both must pass.
- TypeScript errors block the build. Treat them as compile errors, not warnings.

## Common tasks

### Adding a new admin page
1. Create `resources/js/pages/Admin<Name>Page.tsx`.
2. Add a route in `resources/js/app.tsx`: `<Route path="/admin/<key>" element={<RequireAuth><RequireAdmin><Admin<Name>Page /></RequireAdmin></RequireAuth>} />`.
3. Add a `<SbItem>` to `Sidebar.tsx` under the admin section. Use the right active-path matcher.
4. Add an i18n key for the sidebar label in `i18n/ar.ts`.
5. Add an API call function in `api/auth.ts` if the page calls a backend endpoint.

### Adding a new API call
1. New `async function` in `resources/js/api/auth.ts` with typed parameters and return type.
2. Use the shared `api` instance from `client.ts` (don't `axios.create()` ad-hoc).
3. Caller branches on `err.response?.data?.code` for known failure modes; everything else is a generic `friendlyMessage`.

### Adding a new dialog
- Build with the existing `.modal-overlay` + `.modal` classes from `app.css`.
- Use `createElement`/JSX directly. No portal abstraction unless we hit a stacking-context problem.
- Strings via `ar`. Loading + error states.

## Gotchas

- **`@vite` cache**: after `npm run build` on the server, the SPA's HTML shell references new hashed asset filenames. If a user's browser still loads the old shell (heavy proxy, service worker), they'll fetch the old JS. Hard-reload (Ctrl+Shift+R) clears it.
- **CSRF cookie order**: the `client.ts` interceptor fetches `/sanctum/csrf-cookie` before the first non-GET. Don't bypass this.
- **`AuthContext` and rapid navigation**: `setUser(null)` followed by `navigate('/login')` is the right shape on logout. Don't navigate first; protected pages will flicker.
- **Sidebar active state**: `isActive('/admin/users')` matches `/admin/users` and `/admin/users/123/...`. Make sure prefix matching doesn't accidentally cross-highlight unrelated routes (e.g. `/extensions` vs `/admin/extensions`).
- **TypeScript strict**: `tsconfig` has `noImplicitAny`. Don't add `any` to ship a build — type the actual shape.

## Related files

- `resources/js/api/client.ts` — base URL, CSRF, error normalisation, `friendlyMessage`
- `resources/js/api/auth.ts` — every API call function
- `resources/js/state/AuthContext.tsx` — the authenticated user
- `resources/js/components/AppShell.tsx` + `Sidebar.tsx` — shell layout
- `resources/js/components/RequireAuth.tsx` + `RequireAdmin.tsx` — route guards
- `resources/js/i18n/ar.ts` — every user-facing string
- `resources/css/app.css` — design tokens + component styles
- `resources/views/app.blade.php` — SPA shell HTML

## Out of scope (redirect)

- HTTP contract / error codes / API discipline → `.claude/rules/api-contract.md`; each endpoint's contract and the code registry → `docs/contracts/`
- RTL specifics → `platform-rtl-arabic`
- New design tokens / component-level visual decisions → `platform-ui-design-system`
- Trust-sensitive flows behind the SPA → `platform-trust-sensitive`
- Backend endpoints the SPA calls → `platform-laravel-backend`
- Chrome extension code → `platform-chrome-extensions`
