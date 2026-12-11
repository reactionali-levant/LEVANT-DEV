/**
 * The one place a redirect target is decided.
 *
 * ## The defect this exists to make impossible
 *
 * `RequireAuth` sends an unauthenticated visitor to `/login` carrying
 * `state.from = location`, and `LoginPage` navigates back to
 * `state.from.pathname` once the password is accepted. That pathname is
 * whatever was in the address bar, so it is attacker-supplied:
 *
 *     https://levent.example/\evil.example
 *       -> RequireAuth stores pathname `/\evil.example`
 *       -> login succeeds
 *       -> navigate('/\evil.example')
 *
 * A path beginning `//` or `/\` is reinterpreted as protocol-relative by URL
 * parsers and by some router versions, so the visitor lands on `evil.example`
 * in the second after typing their credentials — the worst available moment for
 * an open redirect, because the flow still looks like the one they trusted.
 *
 * React Router 6.30.6 carries the fix for the `//` spelling; the backslash one
 * (GHSA-wrjc-x8rr-h8h6) has no 6.x patch and its only upstream remedy is a v7
 * major. Validating here fixes both, holds whatever the router does next, and
 * costs nothing — a redirect target read out of a URL is untrusted input, and
 * untrusted input is validated at the boundary rather than delegated to a
 * library's parser.
 *
 * ## What counts as internal
 *
 * One leading slash, then a path. Not two slashes, not slash-backslash, no
 * backslash anywhere, no control characters. Anything else becomes the
 * fallback, silently: somebody who followed a hostile link should land
 * somewhere sensible rather than read an error about it.
 */

/** Long enough for any route this app has; short enough to bound the check. */
const MAX_LENGTH = 2048;

/**
 * Any C0/C1 control character, including newline.
 *
 * Refused because a newline in a redirect target is a header-splitting
 * primitive the moment the value is used anywhere but the client.
 *
 * The backslash is checked separately with `includes()` rather than folded
 * into this class: mixing an escaped literal backslash with a range in one
 * character class is exactly the kind of expression that reads correct and
 * parses as something else.
 */
// eslint-disable-next-line no-control-regex
const CONTROL_CHARACTERS = /[\u0000-\u001F\u007F-\u009F]/;

export function isSafeInternalPath(candidate: unknown): candidate is string {
    if (typeof candidate !== 'string') return false;
    if (candidate.length === 0 || candidate.length > MAX_LENGTH) return false;

    // Exactly one leading slash. `//evil` and `/\evil` read as
    // protocol-relative, and a value with no leading slash is a relative path
    // that resolves against whatever page happens to be current.
    if (candidate[0] !== '/') return false;
    if (candidate[1] === '/' || candidate[1] === '\\') return false;

    // A backslash ANYWHERE, not just at the front: parsers disagree about
    // where they normalise it, and "in the middle it is harmless" is the
    // assumption that keeps turning out to be wrong.
    if (candidate.includes('\\')) return false;

    return !CONTROL_CHARACTERS.test(candidate);
}

/**
 * A redirect target, or the fallback.
 *
 * The fallback is a required argument rather than a default, so every call site
 * states where a refused target sends the visitor instead.
 */
export function safeInternalPath(candidate: unknown, fallback: string): string {
    return isSafeInternalPath(candidate) ? candidate : fallback;
}
