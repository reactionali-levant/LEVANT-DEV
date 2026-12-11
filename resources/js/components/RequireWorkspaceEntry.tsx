import { ReactNode } from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from '../state/AuthContext';
import { hasNavigationKey } from '../api/workspaceContract';
import { ar } from '../i18n/ar';

/**
 * Gate on a navigation key the server sent, not on a role string.
 *
 * `user.role === 'classification_supervisor'` was the tempting version and the
 * wrong one: it decides access from something the client happens to know rather
 * than from what the server says this person may do, so it drifts the moment a
 * permission changes.
 *
 * This is still only a courtesy. It keeps somebody off a page that would answer
 * 403 anyway; every route behind it is authorised again server-side, and a user
 * who edited their way past this router would get nothing back.
 *
 * While the workspace is loading it renders a wait rather than a redirect — a
 * bounce to the dashboard on every refresh would be its own bug.
 */
export function RequireWorkspaceEntry({
    entry,
    children,
}: {
    entry: string;
    children: ReactNode;
}) {
    const { user, workspace, loading } = useAuth();

    if (loading) {
        return (
            <div className="auth-shell">
                <p className="footer-note">{ar.loading}</p>
            </div>
        );
    }
    if (!user) {
        return <Navigate to="/login" replace />;
    }
    // No workspace, or one without this entry, means the server did not offer
    // the page. Home is wherever the server said this person starts.
    if (!hasNavigationKey(workspace, entry)) {
        return <Navigate to={workspace?.home ?? '/profile/security'} replace />;
    }

    return <>{children}</>;
}
