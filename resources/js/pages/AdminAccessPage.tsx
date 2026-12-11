import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { fetchPermissionCatalog, fetchRoles } from '../api/access';
import type { AccessRole, CatalogGroup } from '../api/accessContract';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { AccessCatalogPanel } from '../components/access/AccessCatalogPanel';
import { AccessRolesPanel } from '../components/access/AccessRolesPanel';
import { AccessUsersPanel } from '../components/access/AccessUsersPanel';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

type Tab = 'roles' | 'users' | 'catalog';

/**
 * «إدارة الأدوار والصلاحيات».
 *
 * Three questions, one page: what may each role do (الأدوار), what may this
 * person do and on which accounts (المستخدمون), and what does each permission
 * mean (دليل الصلاحيات). Any administrator may read it; the server decides who
 * may change it, and the page only hides what would be refused.
 */
export function AdminAccessPage() {
    const { user: me } = useAuth();
    const [params, setParams] = useSearchParams();
    const initialUser = Number(params.get('user'));
    const [tab, setTab] = useState<Tab>(Number.isInteger(initialUser) && initialUser > 0 ? 'users' : 'roles');
    const [catalog, setCatalog] = useState<CatalogGroup[]>([]);
    const [roles, setRoles] = useState<AccessRole[]>([]);
    const [canManage, setCanManage] = useState(false);
    const [loaded, setLoaded] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const reloadRoles = useCallback(async () => {
        const next = await fetchRoles();
        setRoles(next.roles);
        setCanManage(next.canManage);
    }, []);

    useEffect(() => {
        let alive = true;
        Promise.all([fetchPermissionCatalog(), fetchRoles()])
            .then(([groups, next]) => {
                if (!alive) return;
                setCatalog(groups);
                setRoles(next.roles);
                setCanManage(next.canManage);
                setLoaded(true);
            })
            .catch((err) => { if (alive) setError(friendlyMessage(err, ar.acc_load_error)); });
        return () => { alive = false; };
    }, []);

    function select(next: Tab): void {
        setTab(next);
        if (next !== 'users') setParams({}, { replace: true });
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.acc_title}</h1>
                    <p className="sub">{ar.acc_sub}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {!loaded && !error && <p className="empty">{ar.loading}</p>}

            {loaded && (
                <>
                    {!canManage && <div className="alert alert-warn">{ar.acc_read_only}</div>}
                    <div className="tabs" role="tablist">
                        {([
                            ['roles', ar.acc_tab_roles],
                            ['users', ar.acc_tab_users],
                            ['catalog', ar.acc_tab_catalog],
                        ] as Array<[Tab, string]>).map(([key, label]) => (
                            <button key={key} type="button" role="tab" aria-selected={tab === key}
                                    className={`tab${tab === key ? ' tab--active' : ''}`}
                                    onClick={() => select(key)}>{label}</button>
                        ))}
                    </div>

                    {tab === 'roles' && (
                        <AccessRolesPanel catalog={catalog} roles={roles} canManage={canManage} onChanged={reloadRoles} />
                    )}
                    {tab === 'users' && (
                        <AccessUsersPanel
                            catalog={catalog}
                            roles={roles}
                            meId={me?.id}
                            initialUserId={Number.isInteger(initialUser) && initialUser > 0 ? initialUser : null}
                        />
                    )}
                    {tab === 'catalog' && <AccessCatalogPanel catalog={catalog} />}
                </>
            )}
        </AppShell>
    );
}
