/**
 * Initials avatar — derives one-or-two letters from a name (or, as a
 * fallback, an email local-part). RTL-safe; we don't try to render
 * Arabic glyphs into a circle smaller than the line-height. Style and
 * size are CSS-driven (.avatar / .avatar--lg).
 */
export function Avatar({ name, email, size, className }: {
    name?: string | null;
    email?: string | null;
    size?: 'sm' | 'lg';
    className?: string;
}) {
    const initials = computeInitials(name, email);
    const cls = ['avatar', size === 'lg' ? 'avatar--lg' : '', className ?? ''].filter(Boolean).join(' ');
    return <span className={cls} aria-hidden="true">{initials}</span>;
}

function computeInitials(name?: string | null, email?: string | null): string {
    const source = (name && name.trim()) || (email ? email.split('@')[0] : '') || '?';
    const parts = source.trim().split(/\s+/).filter(Boolean);
    if (parts.length >= 2) {
        return (firstChar(parts[0]) + firstChar(parts[1])).toUpperCase();
    }
    const onlyOne = parts[0] ?? source;
    return firstChar(onlyOne).toUpperCase();
}

/** Take the first grapheme — handles surrogate pairs and most Arabic
 *  combining marks well enough for an avatar. */
function firstChar(s: string): string {
    if (!s) return '?';
    const it = (s as unknown as { [Symbol.iterator]?: () => Iterator<string> })[Symbol.iterator];
    if (it) {
        const first = (s[Symbol.iterator]() as Iterator<string>).next();
        if (!first.done && first.value) return first.value;
    }
    return s.charAt(0) || '?';
}
