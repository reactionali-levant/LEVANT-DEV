import { ReactNode } from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

/**
 * Stricter than RequireAuth: also enforces is_admin. Non-admins are
 * bounced to the dashboard, never shown an error — admin pages should
 * simply not exist for them.
 */
export function RequireAdmin({ children }: { children: ReactNode }) {
    const { user, loading } = useAuth();

    if (loading) {
        return <div className="auth-shell"><p className="footer-note">{ar.loading}</p></div>;
    }
    if (!user) {
        return <Navigate to="/login" replace />;
    }
    if (!user.is_admin) {
        return <Navigate to="/dashboard" replace />;
    }
    return <>{children}</>;
}
