---
description: React + Vite SPA conventions (Arabic-first, RTL)
globs: ["resources/js/**/*", "resources/css/**/*", "vite.config.*"]
---

# React + Vite (SPA) conventions

## Stack
- React 18.3, Vite 5.4, TypeScript 5.6 strict, react-router-dom 6.27, axios.
- No additional state-management library — `AuthContext` for the auth user, local state otherwise.
- No CSS-in-JS. Plain CSS in `resources/css/app.css` with design tokens (`:root` custom properties).

## Always-on
- `<html dir="rtl" lang="ar">` is set globally. The SPA is Arabic-first.
- All copy comes from `resources/js/i18n/ar.ts`. No inline Arabic strings in components (one place to update).
- Logical edges in CSS: `margin-inline-start`, `padding-inline-end`, `start`/`end` (not `left`/`right`).

## Layout
- `AppShell.tsx` wraps every authenticated page (sidebar + main content).
- `Sidebar.tsx` carries primary nav. Admin links are conditional on `user?.is_admin`.
- Page-level shell: `.page-header` (title + sub) → `.gold-rule` separator → content cards.

## Routing
- All routes live in `resources/js/app.tsx`.
- Auth-gated pages wrap children in `<RequireAuth>` (or `<RequireAuth><RequireAdmin>` for admin-only).
- The catch-all `<Route path="/{any?}" element={<AppShellController/>}>` lives server-side; client-side, the SPA uses `<Routes>` with explicit paths.

## API client
- All HTTP goes through `resources/js/api/client.ts` — base URL, CSRF cookie, error normalisation.
- API functions in `resources/js/api/auth.ts` (could be split when it grows past ~500 lines).
- Branch on `error.response.status` + `error.response.data.code`, never on `error.message`.
- Map known codes to Arabic via `friendlyMessage(err, ar.<key>)`.

## Components
- Function components only.
- Hooks at top, before any conditional return.
- Destructure props in the function signature.
- Imports order: React → third-party → absolute (`../api/...`) → relative → styles.
- File length ~300 lines as a soft target. Split when responsibilities split.

## Forms
- Client-side validate cosmetic things (length, required fields). Server-side is the gatekeeper.
- After a 422 response, show inline field errors mapped via the response's `errors` map.
- Map `403 + 2fa_fresh_required` to a redirect through `/two-factor` with the original `from` in `state`.

## Styling
- Use existing tokens: `--bg`, `--card`, `--ink`, `--ink-soft`, `--teal`, `--gold`, `--danger`, `--success`, `--warn`.
- Soft shadows (`--shadow-sm`, `--shadow`, `--shadow-lg`).
- Radii 14–20px (`--radius`, `--radius-lg`).
- Generous spacing — the platform is calm, not cluttered.
- New CSS classes go in `resources/css/app.css` near the related component class. Do not introduce a CSS framework.

## State management
- Per-page state via `useState`. Use `useEffect` for fetch-on-mount.
- Cross-cutting state: `AuthContext` (the authenticated user). Avoid adding a second context unless there's a concrete recurring problem.

## Loading / empty / error states
- Every async surface renders all four: idle, loading, empty, error. No infinite spinners.
- Error states show a friendly Arabic message; never the raw HTTP error.

## Testing
- The SPA is verified via `npm run build` (typescript + vite) and the user testing the app in the browser. No component tests today.
- TS errors block the build. Treat them like compile errors, not warnings.

## Anti-patterns
- Inline Arabic strings (use `ar`).
- Raw `fetch()` in a component (use `client.ts`).
- `useState` for derivable values (compute them).
- Mounting a context for one consumer.
- Hard-coded hex colours (use tokens).
- Adding a heavy dependency (Material UI, Tailwind) without a concrete problem the existing tokens can't solve.
