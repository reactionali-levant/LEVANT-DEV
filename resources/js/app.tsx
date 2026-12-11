import { lazy, StrictMode, Suspense } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { AuthProvider } from './state/AuthContext';
import { RequireAuth } from './components/RequireAuth';
import { LoginPage } from './pages/LoginPage';
import { InviteAcceptPage } from './pages/InviteAcceptPage';
import { TwoFactorSetupPage } from './pages/TwoFactorSetupPage';
import { TwoFactorChallengePage } from './pages/TwoFactorChallengePage';
import { PairingPage } from './pages/PairingPage';
import { TokensPage } from './pages/TokensPage';
import { AdminUsersPage } from './pages/AdminUsersPage';
import { AdminAccessPage } from './pages/AdminAccessPage';
import { AdminAuditPage } from './pages/AdminAuditPage';
import { AdminSystemLogsPage } from './pages/AdminSystemLogsPage';
import { ProviderBillingPage } from './pages/ProviderBillingPage';
import { AdminExtensionsPage } from './pages/AdminExtensionsPage';
import { AdminCommercialPlansPage } from './pages/AdminCommercialPlansPage';
import { AdminAnalyticsPage } from './pages/AdminAnalyticsPage';
import { AdminCodeRequestsPage } from './pages/AdminCodeRequestsPage';
import { AdminIntakePage } from './pages/AdminIntakePage';
import { AdminIntakeGroupsPage } from './pages/AdminIntakeGroupsPage';
import { AdminIntakeOperatorsPage } from './pages/AdminIntakeOperatorsPage';
import { AdminIntakeSubmissionsPage } from './pages/AdminIntakeSubmissionsPage';
import { AdminIntakeOperationsPage } from './pages/AdminIntakeOperationsPage';
import { AdminIntakeActivationsPage } from './pages/AdminIntakeActivationsPage';
import { AdminIntakeActivationDetailPage } from './pages/AdminIntakeActivationDetailPage';
import { AdminIntakeAnnouncementsPage } from './pages/AdminIntakeAnnouncementsPage';
import { AdminIntakeBotSettingsPage } from './pages/AdminIntakeBotSettingsPage';
import { AdminStarlinkAccountsPage } from './pages/AdminStarlinkAccountsPage';
import { AdminUserDetailPage } from './pages/AdminUserDetailPage';
import { StarlinkAccountsPage } from './pages/StarlinkAccountsPage';
import { MasterDataListPage } from './pages/masterData/MasterDataListPage';
import { LegacyIntakePartyRedirect } from './pages/masterData/LegacyIntakePartyRedirect';
import { MasterDataDetailPage } from './pages/masterData/MasterDataDetailPage';
import { AdminTelegramLookupUsersPage } from './pages/AdminTelegramLookupUsersPage';
import { AdminStarlinkOperationsPage } from './pages/AdminStarlinkOperationsPage';
import { AdminTelegramLookupAuditPage } from './pages/AdminTelegramLookupAuditPage';
import { ExtensionsHubPage } from './pages/ExtensionsHubPage';
import { HelpPage } from './pages/HelpPage';
import { ProfileSecurityPage } from './pages/ProfileSecurityPage';
import { RequireAdmin } from './components/RequireAdmin';
import { RequireWorkspaceEntry } from './components/RequireWorkspaceEntry';
import { SendersPage } from './pages/SendersPage';
import { RequestCenterPage } from './pages/RequestCenterPage';
import { ActivationDataEntryPage } from './pages/ActivationDataEntryPage';
import { MyEntityPage } from './pages/MyEntityPage';
import { NewRequestPage } from './pages/NewRequestPage';
import { AdminSupervisorIdentitiesPage } from './pages/AdminSupervisorIdentitiesPage';
import ExcelLabPage from './pages/excelLab/ExcelLabPage';
import AdminExcelLabJobsPage from './pages/excelLab/AdminExcelLabJobsPage';
import MyExcelLabJobsPage from './pages/excelLab/MyExcelLabJobsPage';
import WorkbookInspectorPage from './pages/excelLab/WorkbookInspectorPage';
import BulkPriceUpdatePage from './pages/excelLab/BulkPriceUpdatePage';
import InventoryUpdatePage from './pages/excelLab/InventoryUpdatePage';

/*
 * The dashboard is the one page that draws charts, and the chart library is a
 * third of the bundle. Loaded on its own so the Request Center, the accounts
 * table and every other role's landing page do not download it.
 */
const DashboardPage = lazy(() => import('./pages/DashboardPage').then((module) => ({ default: module.DashboardPage })));
const OperationDrilldownPage = lazy(() => import('./pages/OperationDrilldownPage').then((module) => ({ default: module.OperationDrilldownPage })));

const root = document.getElementById('app');
if (!root) {
    throw new Error('#app element not found');
}

createRoot(root).render(
    <StrictMode>
        <AuthProvider>
            <BrowserRouter>
                <Routes>
                    <Route path="/login"  element={<LoginPage />} />
                    <Route path="/invite" element={<InviteAcceptPage />} />

                    {/* Authenticated but pre-2FA. */}
                    <Route
                        path="/setup-2fa"
                        element={
                            <RequireAuth stage="authenticated">
                                <TwoFactorSetupPage />
                            </RequireAuth>
                        }
                    />
                    <Route
                        path="/two-factor"
                        element={
                            <RequireAuth stage="authenticated">
                                <TwoFactorChallengePage />
                            </RequireAuth>
                        }
                    />

                    {/* Authenticated AND 2FA-verified. */}
                    <Route
                        path="/dashboard"
                        element={<RequireAuth><Suspense fallback={null}><DashboardPage /></Suspense></RequireAuth>}
                    />
                    {/* The rows behind one operation card. The server decides
                        whose rows they are; the URL names a type and a period. */}
                    <Route
                        path="/dashboard/operations/:type"
                        element={<RequireAuth><Suspense fallback={null}><OperationDrilldownPage /></Suspense></RequireAuth>}
                    />
                    <Route
                        path="/pair"
                        element={<RequireAuth><PairingPage /></RequireAuth>}
                    />
                    <Route
                        path="/tokens"
                        element={<RequireAuth><TokensPage /></RequireAuth>}
                    />

                    {/* Extensions Hub. /tools/starlink is kept as an alias so
                        existing dashboard tiles, links, and bookmarks keep
                        working. /extensions is the canonical path. */}
                    <Route
                        path="/extensions"
                        element={<RequireAuth><ExtensionsHubPage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/starlink"
                        element={<RequireAuth><ExtensionsHubPage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/accounts"
                        element={<RequireAuth><StarlinkAccountsPage /></RequireAuth>}
                    />
                    {/* Not RequireAdmin: `provider-billing.view` is EXPLICIT_ONLY,
                        so the holder is a named finance person who may be an
                        employee. The three endpoints behind the page check the
                        permission themselves — this route is reachability, not
                        authorization. */}
                    <Route
                        path="/tools/provider-billing"
                        element={<RequireAuth><ProviderBillingPage /></RequireAuth>}
                    />

                    {/* Admin only — RequireAdmin layers on top of full auth + 2FA. */}
                    <Route
                        path="/admin/users"
                        element={<RequireAuth><RequireAdmin><AdminUsersPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/access"
                        element={<RequireAuth><RequireAdmin><AdminAccessPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/audit"
                        element={<RequireAuth><RequireAdmin><AdminAuditPage /></RequireAdmin></RequireAuth>}
                    />
                    {/* Gated on the workspace entry, not on RequireAdmin: the
                        read permission may be given to one named person, and
                        the endpoint decides again either way. */}
                    <Route
                        path="/admin/starlink-operations"
                        element={<RequireAuth><RequireWorkspaceEntry entry="starlink_operations_log"><AdminStarlinkOperationsPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/admin/system-logs"
                        element={<RequireAuth><RequireAdmin><AdminSystemLogsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/extensions"
                        element={<RequireAuth><RequireAdmin><AdminExtensionsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/plans"
                        element={<RequireAuth><RequireWorkspaceEntry entry="plan_catalog"><AdminCommercialPlansPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/admin/analytics"
                        element={<RequireAuth><RequireAdmin><AdminAnalyticsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/code-requests"
                        element={<RequireAuth><RequireAdmin><AdminCodeRequestsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake"
                        element={<RequireAuth><RequireAdmin><AdminIntakePage /></RequireAdmin></RequireAuth>}
                    />
                    {/* The sender workspace. Not under /admin, because a
                        classification supervisor manages the senders in its own
                        branch and is not an administrator. Guarded on the
                        navigation entry the server sent rather than a role
                        string — the API refuses either way. */}
                    <Route
                        path="/senders"
                        element={<RequireAuth><RequireWorkspaceEntry entry="senders"><SendersPage /></RequireWorkspaceEntry></RequireAuth>}
                    />

                    {/* Supervisor workspace. The same Master Data components as
                        the admin area: the API scopes the rows and computes the
                        capabilities, so a second hierarchy domain would only be
                        a second place for the rules to drift. */}
                    <Route
                        path="/requests"
                        element={<RequireAuth><RequireWorkspaceEntry entry="requests"><RequestCenterPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    {/* Compatibility. Phase 3 shipped /approvals as the
                        supervisor's own page; it is one mode of the Request
                        Center now, so the old link keeps working rather than
                        404ing or drifting into a second implementation.
                        Remove with the rest of the compatibility surface in
                        Phase 11. */}
                    <Route path="/approvals" element={<Navigate to="/requests" replace />} />
                    {/* «استكمال بيانات التفعيل». Guarded by the navigation entry
                        the server computed, like every other route here — the
                        entry exists only for somebody holding the permission,
                        and the endpoint refuses everybody else anyway. */}
                    <Route
                        path="/activation-data-entry"
                        element={(
                            <RequireAuth>
                                <RequireWorkspaceEntry entry="activation_data_entry">
                                    <ActivationDataEntryPage />
                                </RequireWorkspaceEntry>
                            </RequireAuth>
                        )}
                    />
                    {/* The sender's own two pages. Guarded by the navigation
                        entry the server computed, exactly like every other
                        route here — a sender who may not file has no
                        `new_request` entry, so /requests/new is not reachable
                        even by typing it. The API refuses it too. */}
                    <Route
                        path="/requests/new"
                        element={<RequireAuth><RequireWorkspaceEntry entry="new_request"><NewRequestPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/my-entity"
                        element={<RequireAuth><RequireWorkspaceEntry entry="my_entity"><MyEntityPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    {/*
                      * The hierarchy has three levels and only two were routed.
                      * `MasterDataListPage` has always supported classifications —
                      * its own comment says it serves all three — and the API
                      * exposes them, but nothing pointed at them, so the level
                      * that every account hangs off was unreachable from the
                      * interface. Accounts could create classifications by
                      * import and nobody could then look at one.
                      */}
                    <Route
                        path="/hierarchy"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataListPage level="classifications" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/hierarchy/classifications/:id"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataDetailPage level="classifications" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/hierarchy/entities"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataListPage level="entities" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/hierarchy/entities/:id"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataDetailPage level="entities" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/hierarchy/distribution-places"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataListPage level="distribution-places" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    <Route
                        path="/hierarchy/distribution-places/:id"
                        element={<RequireAuth><RequireWorkspaceEntry entry="hierarchy"><MasterDataDetailPage level="distribution-places" /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    {/* Delegable by permission, so gated on the entry the server
                        offers rather than on the admin flag — the `/admin` in
                        the path is history. Every endpoint behind it decides
                        again. */}
                    <Route
                        path="/admin/intake/supervisor-identities"
                        element={<RequireAuth><RequireWorkspaceEntry entry="supervisor_identities"><AdminSupervisorIdentitiesPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    {/* Account hierarchy master data. Lives under the intake
                        admin area because that is where operators manage the
                        business structure, but the records are the same ones
                        the Accounts page and importer use. */}
                    <Route path="/admin/intake/classifications"
                        element={<RequireAuth><RequireAdmin><MasterDataListPage level="classifications" /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/intake/classifications/:id"
                        element={<RequireAuth><RequireAdmin><MasterDataDetailPage level="classifications" /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/intake/entities"
                        element={<RequireAuth><RequireAdmin><MasterDataListPage level="entities" /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/intake/entities/:id"
                        element={<RequireAuth><RequireAdmin><MasterDataDetailPage level="entities" /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/intake/distribution-places"
                        element={<RequireAuth><RequireAdmin><MasterDataListPage level="distribution-places" /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/intake/distribution-places/:id"
                        element={<RequireAuth><RequireAdmin><MasterDataDetailPage level="distribution-places" /></RequireAdmin></RequireAuth>} />

                    {/* Account-lookup bot administration. A separate bot from
                        Starlink Intake, so it gets its own area rather than a
                        tab inside the intake one. */}
                    <Route path="/admin/telegram-lookup/users"
                        element={<RequireAuth><RequireAdmin><AdminTelegramLookupUsersPage /></RequireAdmin></RequireAuth>} />
                    <Route path="/admin/telegram-lookup/audit"
                        element={<RequireAuth><RequireAdmin><AdminTelegramLookupAuditPage /></RequireAdmin></RequireAuth>} />

                    <Route
                        path="/admin/intake/groups"
                        element={<RequireAuth><RequireAdmin><AdminIntakeGroupsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/operators"
                        element={<RequireAuth><RequireWorkspaceEntry entry="intake_operators"><AdminIntakeOperatorsPage /></RequireWorkspaceEntry></RequireAuth>}
                    />
                    {/* The intake party is no longer a business entity of its
                        own — the classification owns its group, senders,
                        supervisors and operators. Old bookmarks keep working by
                        landing on the one page that exists now. */}
                    <Route
                        path="/admin/intake/parties"
                        element={<Navigate to="/admin/intake/classifications" replace />}
                    />
                    {/* The detail URL resolves to the classification that party
                        maps to, so a stale bookmark still opens the record it
                        named. Only an unmappable id falls back to the list. */}
                    <Route
                        path="/admin/intake/parties/:id"
                        element={<RequireAuth><RequireAdmin><LegacyIntakePartyRedirect /></RequireAdmin></RequireAuth>}
                    />
                    {/* Retired 2026-10-16: «المرسلون» (/senders) is the one Sender
                        page. The old one wrote Senders with no Platform User
                        beside it; a bookmark lands on the page that replaced it. */}
                    <Route
                        path="/admin/intake/senders"
                        element={<Navigate to="/senders" replace />}
                    />
                    <Route
                        path="/admin/intake/submissions"
                        element={<RequireAuth><RequireAdmin><AdminIntakeSubmissionsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/operations"
                        element={<RequireAuth><RequireAdmin><AdminIntakeOperationsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/activations"
                        element={<RequireAuth><RequireAdmin><AdminIntakeActivationsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/activations/:id"
                        element={<RequireAuth><RequireAdmin><AdminIntakeActivationDetailPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/announcements"
                        element={<RequireAuth><RequireAdmin><AdminIntakeAnnouncementsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/intake/bot-settings"
                        element={<RequireAuth><RequireAdmin><AdminIntakeBotSettingsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/users/:userId/starlink-accounts"
                        element={<RequireAuth><RequireAdmin><AdminStarlinkAccountsPage /></RequireAdmin></RequireAuth>}
                    />
                    <Route
                        path="/admin/users/:userId"
                        element={<RequireAuth><RequireAdmin><AdminUserDetailPage /></RequireAdmin></RequireAuth>}
                    />

                    {/* Self-service. */}
                    <Route
                        path="/help"
                        element={<RequireAuth><HelpPage /></RequireAuth>}
                    />
                    <Route
                        path="/profile/security"
                        element={<RequireAuth><ProfileSecurityPage /></RequireAuth>}
                    />

                    {/* Excel Lab — /tools/excel-lab is the tool hub; each tool
                        lives at its own /tools/excel-lab/<tool> path. */}
                    <Route
                        path="/tools/excel-lab"
                        element={<RequireAuth><ExcelLabPage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/excel-lab/inventory-update"
                        element={<RequireAuth><InventoryUpdatePage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/excel-lab/bulk-price-update"
                        element={<RequireAuth><BulkPriceUpdatePage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/excel-lab/inspect"
                        element={<RequireAuth><WorkbookInspectorPage /></RequireAuth>}
                    />
                    <Route
                        path="/tools/excel-lab/history"
                        element={<RequireAuth><MyExcelLabJobsPage /></RequireAuth>}
                    />
                    <Route
                        path="/admin/excel-lab/jobs"
                        element={<RequireAuth><RequireAdmin><AdminExcelLabJobsPage /></RequireAdmin></RequireAuth>}
                    />

                    <Route path="/" element={<Navigate to="/dashboard" replace />} />
                    <Route path="*" element={<Navigate to="/dashboard" replace />} />
                </Routes>
            </BrowserRouter>
        </AuthProvider>
    </StrictMode>,
);
