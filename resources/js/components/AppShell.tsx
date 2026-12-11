import { ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../state/AuthContext';
import { logoutRequest } from '../api/auth';
import { Sidebar } from './Sidebar';

/**
 * Authenticated shell: right-side teal sidebar + main content. The
 * sidebar handles brand, nav, and user info; pages render their own
 * page-header. Logout drops to /login regardless of API outcome —
 * a stale cookie is harmless and the user clearly wanted out.
 *
 * `focus` is a page's own full-screen mode (the Accounts table): no sidebar
 * at all — not hidden, so it leaves the tab order too — and the content
 * column loses its reading width. The page owns the way back.
 */
export function AppShell({ children, focus = false }: { children: ReactNode; focus?: boolean }) {
    const { user, workspace, setUser } = useAuth();
    const navigate = useNavigate();

    async function onLogout() {
        try { await logoutRequest(); } catch { /* ignore */ }
        setUser(null);
        navigate('/login', { replace: true });
    }

    return (
        <div className={`app-shell${focus ? ' app-shell--focus' : ''}`}>
            {!focus && <Sidebar user={user} workspace={workspace} onLogout={onLogout} />}
            <main className="app-main">{children}</main>
        </div>
    );
}
