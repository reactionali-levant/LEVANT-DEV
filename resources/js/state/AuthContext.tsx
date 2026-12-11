import { createContext, useContext, useEffect, useState, ReactNode, useCallback } from 'react';
import { fetchMe } from '../api/auth';
import { fetchWorkspace } from '../api/workspace';
import type { Workspace } from '../api/workspaceContract';
import { NextStep, ProfileUser } from '../api/client';

type AuthState = {
    user: ProfileUser | null;
    next: NextStep | null;
    /**
     * What this person's platform looks like, decided by the server.
     *
     * Null until it is known — which is not the same as "empty". The shell
     * waits rather than rendering a menu it would have to correct a moment
     * later: a flash of admin links is a worse bug than a slow render.
     */
    workspace: Workspace | null;
    loading: boolean;
    refresh: () => Promise<void>;
    setUser: (u: ProfileUser | null) => void;
    setNext: (n: NextStep | null) => void;
};

const AuthContext = createContext<AuthState | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
    const [user, setUser] = useState<ProfileUser | null>(null);
    const [next, setNext] = useState<NextStep | null>(null);
    const [workspace, setWorkspace] = useState<Workspace | null>(null);
    const [loading, setLoading] = useState(true);

    const refresh = useCallback(async () => {
        setLoading(true);
        try {
            const r = await fetchMe();
            setUser(r?.user ?? null);
            setNext(r?.next ?? null);

            // The workspace endpoint needs a fully verified session, so it is
            // only worth asking once /me says the auth flow is finished.
            // Anything earlier would 401 and teach us nothing.
            if (r?.user && r.next === 'dashboard') {
                setWorkspace(await fetchWorkspace());
            } else {
                setWorkspace(null);
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void refresh();
    }, [refresh]);

    return (
        <AuthContext.Provider
            value={{ user, next, workspace, loading, refresh, setUser, setNext }}
        >
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth(): AuthState {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used inside <AuthProvider>');
    return ctx;
}
