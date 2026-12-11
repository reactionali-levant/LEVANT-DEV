import { ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

type Stage = 'authenticated' | 'verified';

/**
 * Gate. `stage='verified'` (default) requires a fully 2FA-passed session.
 * `stage='authenticated'` only requires a session — used by the 2FA setup
 * and challenge pages, since those are how the user reaches verified state.
 */
export function RequireAuth({ children, stage = 'verified' }: { children: ReactNode; stage?: Stage }) {
    const { user, next, loading } = useAuth();
    const location = useLocation();

    if (loading) {
        return <div className="auth-shell"><p className="footer-note">{ar.loading}</p></div>;
    }
    if (!user) {
        return <Navigate to="/login" state={{ from: location }} replace />;
    }

    if (stage === 'verified') {
        if (next === 'setup_2fa') {
            return <Navigate to="/setup-2fa" replace />;
        }
        if (next === 'challenge_2fa') {
            return <Navigate to="/two-factor" replace />;
        }
    }

    return <>{children}</>;
}
