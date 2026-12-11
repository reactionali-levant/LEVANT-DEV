import { ReactNode, useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { ar } from '../i18n/ar';
import { Avatar } from './Avatar';
import { Icon, IconName } from './Icon';
import { activeNavigationKey, groupedNavigation, type NavigationItem, type Workspace } from '../api/workspaceContract';
import type { ProfileUser } from '../api/client';

/**
 * Right-side vertical navigation (RTL). Teal background, white text, gold
 * active accent, user info pinned at the bottom.
 *
 * The entries come from the server's workspace contract. This component
 * decides how they look and nothing about who may see them — the previous
 * version branched on `user.is_admin`, which was right while there were two
 * kinds of user and quietly stopped being right when there were five.
 *
 * Until the workspace is known the nav renders nothing rather than guessing.
 * A menu that appears and then loses half its links reads as a permission bug.
 *
 * Exactly one entry is active: the most specific one the page sits under
 * (`activeNavigationKey`), so /admin/users/123 still highlights «المستخدمون»
 * and a child page never lights its parent too.
 */
/**
 * The heading for a section, or null when it has no label.
 *
 * Returning null rather than the raw id matters: an unlabelled section should
 * read as a plain group of links, never as `nav_section_something` printed at a
 * user. That is exactly how `nav_senders` reached production.
 */
function sectionLabel(section: string): string | null {
    const key = 'nav_section_' + section;
    const value = (ar as unknown as Record<string, string | undefined>)[key];

    return value ?? null;
}

export function Sidebar({
    user,
    workspace,
    onLogout,
}: {
    user: ProfileUser | null;
    workspace: Workspace | null;
    onLogout: () => void;
}) {
    const { pathname } = useLocation();
    const activeKey = activeNavigationKey(pathname, workspace?.navigation ?? []);

    /**
     * Whether the menu is open on a narrow screen.
     *
     * Below 880px the layout drops to one column and the sidebar used to render
     * in full above the page — so every navigation put eighteen links between
     * the user and the content they had just asked for. On a phone that is most
     * of a screen of scrolling before the page begins.
     *
     * A disclosure rather than a drawer, deliberately. A drawer needs a focus
     * trap, a scroll lock and an escape key to be usable, and each of those is
     * a thing that can be got wrong; a collapsing block needs none of them and
     * solves the same problem. It stays a disclosure until something actually
     * calls for an overlay.
     *
     * Irrelevant above 880px, where the sidebar is a permanent column and the
     * toggle is not rendered at all.
     */
    const [open, setOpen] = useState(false);

    // Close after a route change. Leaving it open would put the menu back
    // between the reader and the page they just chose, which is the defect this
    // exists to remove.
    useEffect(() => { setOpen(false); }, [pathname]);

    const groups = groupedNavigation(workspace);
    const home = workspace?.home ?? '/profile/security';
    const notice = workspace?.notice
        ? (ar as unknown as Record<string, string>)['workspace_notice_' + workspace.notice]
        : null;

    return (
        <aside className="sidebar" data-open={open ? 'true' : 'false'} aria-label={ar.brand}>
            <div className="sidebar__head">
                <Link to={home} className="sidebar__brand">
                    <img className="sidebar__brand-mark" src="/brand/icon.svg" alt="" width={28} height={28} />
                    <span>{ar.brand}</span>
                </Link>

                {/*
                  * Shown only below 880px, by CSS. `aria-expanded` and
                  * `aria-controls` are what make this usable without sight —
                  * a button that silently changes what is on the page is worse
                  * than no button.
                  */}
                <button
                    type="button"
                    className="sidebar__toggle"
                    aria-expanded={open}
                    aria-controls="sidebar-nav"
                    aria-label={open ? ar.nav_close : ar.nav_open}
                    onClick={() => setOpen((value) => !value)}
                >
                    <span aria-hidden="true">{open ? '\u2715' : '\u2630'}</span>
                </button>
            </div>

            <nav className="sidebar__nav" id="sidebar-nav" aria-label={ar.nav_aria_primary}>
                {workspace === null && <span className="sidebar__item">{ar.loading}</span>}

                {groups.map((group) => (
                    <div key={group.section ?? 'main'}>
                        {/* Looked up by section id rather than compared against
                            one hard-coded value. The old form rendered a header
                            only for 'admin', so every other section would have
                            appeared as an unlabelled run of links. */}
                        {group.section !== null && sectionLabel(group.section) !== null && (
                            <div className="sidebar__section-label">{sectionLabel(group.section)}</div>
                        )}
                        {group.items.map((item) => (
                            <SbItem
                                key={item.key}
                                to={item.href}
                                label={labelFor(item)}
                                icon={iconFor(item.key)}
                                active={item.key === activeKey}
                            />
                        ))}
                    </div>
                ))}

                {/* Always reachable, whatever the workspace turned out to be. */}
                <button type="button" className="sidebar__item" onClick={onLogout}>
                    <span className="sidebar__icon"><Icon name="logout" /></span>
                    <span>{ar.nav_logout}</span>
                </button>
            </nav>

            {notice && <p className="sidebar__notice">{notice}</p>}

            {user && (
                <div className="sidebar__user">
                    <Avatar name={user.name} email={user.email} />
                    <div className="sidebar__user-meta">
                        <span className="name">{user.name || user.email}</span>
                        <span className="role">{roleLabel(user)}</span>
                    </div>
                </div>
            )}
        </aside>
    );
}

/**
 * The server sends an i18n key, not text, so the Arabic strings stay in one
 * place. An unknown key falls back to itself rather than rendering blank —
 * visible and obviously wrong beats invisible and quietly wrong.
 */
function labelFor(item: NavigationItem): string {
    return (ar as unknown as Record<string, string>)[item.label] ?? item.label;
}

/** Presentation only. A role decides nothing on this side. */
function roleLabel(user: ProfileUser): string {
    const labels: Record<string, string> = {
        admin: ar.role_admin,
        employee: ar.role_employee,
        billing: ar.role_billing,
        classification_supervisor: ar.role_classification_supervisor,
        sender: ar.role_sender,
    };
    return labels[user.role] ?? ar.role_employee;
}

/**
 * Which glyph a navigation key gets.
 *
 * The drawings used to live in this file as private functions, so the sidebar
 * was the only screen in the application that could show an icon and every
 * other one reached for an emoji instead. They now come from `Icon`; this is
 * only the mapping, which is genuinely sidebar business.
 */
function iconFor(key: string): ReactNode {
    const NAMES: Record<string, IconName> = {
        dashboard: 'home',
        extensions: 'puzzle',
        extensions_admin: 'puzzle',
        accounts: 'database',
        excel_lab: 'sheet',
        excel_lab_admin: 'sheet',
        devices: 'link',
        security: 'shield',
        users: 'users',
        access: 'shield',
        senders: 'users',
        supervisor_identities: 'users',
        analytics: 'chart',
        hierarchy: 'tree',
        plan_catalog: 'database',
        help: 'help',
    };

    return <Icon name={NAMES[key] ?? 'log'} />;
}

function SbItem({ to, label, icon, active }: { to: string; label: string; icon: ReactNode; active: boolean }) {
    return (
        <Link to={to} className={`sidebar__item${active ? ' sidebar__item--active' : ''}`}>
            <span className="sidebar__icon">{icon}</span>
            <span>{label}</span>
        </Link>
    );
}

