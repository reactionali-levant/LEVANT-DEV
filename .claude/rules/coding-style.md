---
description: Coding style for PHP and TypeScript
globs: ["**/*.ts", "**/*.tsx", "**/*.js", "**/*.jsx", "**/*.php"]
---

# Coding style

## General (every language)
- Prefer immutability. Don't mutate function parameters.
- One thing per file. The file name matches the export.
- No dead code. No commented-out blocks. Delete instead of commenting.
- No silent catches. If you catch, you handle the failure or you re-throw with context.
- Comments explain **why**, not what. Don't restate the code in English.
- Default to writing **no** comments. Add one only when the WHY is non-obvious — a hidden constraint, an invariant, a workaround for a specific bug.

## PHP
- `declare(strict_types=1);` at the top of every file.
- PSR-12 + Laravel idioms.
- Type-hint every parameter and return. No untyped methods.
- `final` on classes that aren't designed for inheritance.
- Constructor property promotion (`public function __construct(private readonly Foo $foo) {}`).
- Imperative naming for service methods (`grant`, `revoke`, `link`, `unlink`). Models stay nouns.
- Booleans named `is*`/`has*`/`can*` (e.g. `isAdmin`, `hasTwoFactorEnrolled`, `canAccessAccount`).

## TypeScript / React
- Strict mode on (`strict: true` in tsconfig).
- camelCase for variables/functions/hooks/props; PascalCase for components/types/interfaces; UPPER_SNAKE_CASE for module-level constants.
- Function components only. No class components except `ErrorBoundary`.
- Hooks at the top of the component, before any conditional returns.
- Destructure props in the function signature.
- `const` for everything not reassigned.
- Imports order: React → third-party → absolute → relative → styles.
- No `any` unless justified in a comment.
- Prefer explicit return types on exported functions.
- Errors mapped via `friendlyMessage(err, ar.<key>)` from `resources/js/api/client.ts`.
- Strings come from `resources/js/i18n/ar.ts`, not inline.

## Naming (cross-language)
- Functions: verbs (`acceptInvite`, `linkTelegram`, `revokeAllTokens`).
- Variables: nouns (`user`, `extension`, `accessId`).
- Boolean-yielding helpers: `is*` / `has*` / `can*`.
- No abbreviations except the universal ones (`id`, `url`, `api`, `imap`).

## File length
- Loose target: ~300 lines. If a controller, service, or component exceeds this, ask whether it should be split. Don't split for the sake of it — fewer focused files beat many fragments.

## Error handling
- Validate at boundaries (HTTP request, file IO, external API).
- Trust internal calls. Don't add defensive checks for impossible states.
- Throw / return errors with a machine-readable code, not just a message.
- Catch only what you can handle; let the rest bubble to the central handler.

## Comments
- TODO comments must include a name or ticket reference: `// TODO(alaes): handle missing photo`.
- Magic numbers get a name only if reused or non-obvious in context.
