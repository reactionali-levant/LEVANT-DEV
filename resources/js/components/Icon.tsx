/**
 * The icon set.
 *
 * These twelve glyphs already existed — as private functions inside
 * `Sidebar.tsx`, reachable from nowhere else. So every other screen that
 * wanted an icon reached for an emoji instead: 🧰 on the dashboard hero, 🧩 🗂️
 * 📱 🔒 📘 down the quick actions. Emoji are drawn by the operating system, so
 * the same interface is a different interface on Windows, Android and iOS, and
 * none of the three matches a navy-and-teal identity. They were not a style
 * choice; they were what was available.
 *
 * Nothing here is new artwork. It is the sidebar's own set, moved somewhere
 * the rest of the application can reach, plus the few glyphs the pages that
 * were using emoji actually needed.
 *
 * Stroke, `currentColor`, 24-unit box. Colour and size come from the caller,
 * which is what lets one glyph sit in a teal chip on the dashboard and a white
 * sidebar row without a second copy.
 */
import type { SVGProps } from 'react';

const stroke = {
    fill: 'none' as const,
    stroke: 'currentColor',
    strokeWidth: 1.6,
    strokeLinecap: 'round' as const,
    strokeLinejoin: 'round' as const,
};

export type IconName =
    | 'home' | 'sheet' | 'database' | 'puzzle' | 'link' | 'shield'
    | 'users' | 'chart' | 'tree' | 'log' | 'help' | 'logout'
    | 'toolbox' | 'inbox' | 'search' | 'upload' | 'plus' | 'check'
    | 'alert' | 'clock' | 'filter' | 'chevron' | 'play' | 'external'
    | 'calendar' | 'coins' | 'image' | 'hourglass' | 'hash';

/** The paths, keyed by name. One box, one stroke width, no per-icon overrides. */
const PATHS: Record<IconName, JSX.Element> = {
    home: <><path d="M3 11 12 4l9 7" /><path d="M5 10v9h14v-9" /></>,
    sheet: <><rect x="4" y="3" width="16" height="18" rx="2" /><path d="M4 9h16M4 15h16M10 3v18M16 3v18" /></>,
    database: <><ellipse cx="12" cy="5" rx="7" ry="3" /><path d="M5 5v6c0 1.7 3.1 3 7 3s7-1.3 7-3V5" /><path d="M5 11v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6" /></>,
    puzzle: <path d="M10 4h4v3a2 2 0 0 0 4 0h2v4a2 2 0 0 0 0 4v4h-4a2 2 0 0 1-4 0H8v-4a2 2 0 0 0 0-4V4Z" />,
    link: <><path d="M10 14a4 4 0 0 1 0-5l3-3a4 4 0 0 1 6 6l-2 2" /><path d="M14 10a4 4 0 0 1 0 5l-3 3a4 4 0 0 1-6-6l2-2" /></>,
    shield: <path d="M12 3 4 6v6c0 4.5 3.5 8 8 9 4.5-1 8-4.5 8-9V6l-8-3Z" />,
    users: <><circle cx="9" cy="8" r="3.2" /><path d="M3.5 19c.7-3 3.2-4.5 5.5-4.5s4.8 1.5 5.5 4.5" /><circle cx="17" cy="9" r="2.5" /><path d="M15 19c.4-2 1.8-3 3-3" /></>,
    chart: <><path d="M4 19h16" /><path d="M6 17v-5" /><path d="M11 17V8" /><path d="M16 17v-7" /></>,
    tree: <><rect x="9" y="3" width="6" height="4" rx="1" /><rect x="3" y="17" width="6" height="4" rx="1" /><rect x="15" y="17" width="6" height="4" rx="1" /><path d="M12 7v5M6 17v-3h12v3" /></>,
    log: <><rect x="4" y="4" width="16" height="16" rx="2.5" /><path d="M8 9h8M8 13h8M8 17h5" /></>,
    help: <><circle cx="12" cy="12" r="9" /><path d="M9.5 9.5a2.5 2.5 0 0 1 5 0c0 1.5-2.5 2-2.5 4" /><circle cx="12" cy="17" r=".7" fill="currentColor" /></>,
    logout: <><path d="M14 5H5v14h9" /><path d="M11 12h10" /><path d="m18 9 3 3-3 3" /></>,

    // Added for the screens that were using emoji.
    toolbox: <><rect x="3" y="8" width="18" height="12" rx="2" /><path d="M9 8V6a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2" /><path d="M3 13h18" /></>,
    inbox: <><path d="M4 13h4l1.5 3h5L16 13h4" /><path d="M5.5 5h13l1.5 8v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-4l1.5-8Z" /></>,
    search: <><circle cx="11" cy="11" r="6.5" /><path d="m16 16 4.5 4.5" /></>,
    upload: <><path d="M12 16V4" /><path d="m7.5 8.5 4.5-4.5 4.5 4.5" /><path d="M4 16v2.5A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5V16" /></>,
    plus: <path d="M12 5v14M5 12h14" />,
    check: <path d="m5 12.5 4.5 4.5L19 7" />,
    alert: <><path d="M12 4.5 21 19H3l9-14.5Z" /><path d="M12 10v4" /><circle cx="12" cy="16.7" r=".7" fill="currentColor" /></>,
    clock: <><circle cx="12" cy="12" r="8.5" /><path d="M12 7v5.3l3.2 2" /></>,
    filter: <path d="M4 6h16l-6 7v5l-4 2v-7L4 6Z" />,
    chevron: <path d="m9 5 7 7-7 7" />,
    play: <><circle cx="12" cy="12" r="9" /><path d="M10 8.5 16 12l-6 3.5V8.5Z" /></>,
    external: <><path d="M14 4h6v6" /><path d="M20 4 11 13" /><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5" /></>,

    // Added for the Provider Billing dashboard: a day strip, four summary
    // tiles and an evidence block each needed a glyph the set did not have,
    // and the alternative was another round of emoji.
    calendar: <><rect x="3.5" y="5" width="17" height="15" rx="2" /><path d="M3.5 10h17" /><path d="M8 3v4M16 3v4" /></>,
    coins: <><ellipse cx="12" cy="7" rx="7.5" ry="3" /><path d="M4.5 7v4c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3V7" /><path d="M4.5 11v5c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3v-5" /></>,
    image: <><rect x="3.5" y="5" width="17" height="14" rx="2" /><circle cx="9" cy="10" r="1.6" /><path d="m4.5 17 4.5-4.2 3.4 3 3-2.6 4.1 3.8" /></>,
    hourglass: <><path d="M7 3h10M7 21h10" /><path d="M7 3v3.5c0 2 2.2 3.6 5 5.5 2.8-1.9 5-3.5 5-5.5V3" /><path d="M7 21v-3.5c0-2 2.2-3.6 5-5.5 2.8 1.9 5 3.5 5 5.5V21" /></>,
    hash: <><path d="M9 4 7.5 20M16.5 4 15 20" /><path d="M4.5 9h15M4 15h15" /></>,
};

type Props = Omit<SVGProps<SVGSVGElement>, 'name'> & {
    name: IconName;
    /** Rendered size in px. The stroke stays 1.6 at every size on purpose —
     *  scaling it would make small icons look thin and large ones look drawn
     *  with a different pen. */
    size?: number;
};

export function Icon({ name, size = 18, ...rest }: Props) {
    return (
        <svg
            viewBox="0 0 24 24"
            width={size}
            height={size}
            // Decorative unless the caller says otherwise: every icon in this
            // application sits next to its own label, and a screen reader
            // announcing both reads the same word twice.
            aria-hidden={rest['aria-label'] === undefined ? true : undefined}
            focusable="false"
            {...stroke}
            {...rest}
        >
            {PATHS[name]}
        </svg>
    );
}
