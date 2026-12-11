import { api, friendlyMessage, ProfileUser, Module, NextStep, UserRole } from './client';
import { ar } from '../i18n/ar';

export type LoginResult = { user: ProfileUser; next: NextStep };

export async function loginRequest(email: string, password: string): Promise<LoginResult> {
    const { data } = await api.post('/api/platform/login', { email, password });
    return { user: data.user, next: data.next };
}

export async function logoutRequest(): Promise<void> {
    await api.post('/api/platform/logout');
}

export async function fetchMe(): Promise<{ user: ProfileUser; next: NextStep } | null> {
    try {
        const { data } = await api.get('/api/platform/me');
        if (!data.user) return null;
        return { user: data.user, next: (data.next as NextStep) ?? 'dashboard' };
    } catch (err) {
        const e = err as { response?: { status?: number } };
        if (e?.response?.status === 401) return null;
        throw err;
    }
}

export async function fetchModules(): Promise<Module[]> {
    const { data } = await api.get('/api/platform/modules');
    return data.modules ?? [];
}

export type InvitePreview = { name: string; email: string };

export async function fetchInvite(token: string): Promise<InvitePreview> {
    const { data } = await api.get('/api/platform/invite', { params: { t: token } });
    return data.invite;
}

export async function acceptInvite(
    token: string,
    password: string,
    passwordConfirmation: string,
): Promise<{ user: ProfileUser; next: NextStep }> {
    const { data } = await api.post('/api/platform/invite/accept', {
        token,
        password,
        password_confirmation: passwordConfirmation,
    });
    return { user: data.user, next: data.next };
}

// -- 2FA --------------------------------------------------------------------

export type SetupStart = { secret: string; otpauth: string };

export async function start2FASetup(): Promise<SetupStart> {
    const { data } = await api.get('/api/platform/2fa/setup');
    return data;
}

export async function confirm2FASetup(code: string): Promise<string[]> {
    const { data } = await api.post('/api/platform/2fa/setup', { code });
    return data.recovery_codes ?? [];
}

export async function challenge2FA(
    type: 'totp' | 'recovery',
    code: string,
): Promise<{ ok: boolean; recoveryRemaining?: number }> {
    const { data } = await api.post('/api/platform/2fa/challenge', { type, code });
    return { ok: !!data.ok, recoveryRemaining: data.recovery_codes_remaining };
}

export async function regenerateRecoveryCodes(): Promise<string[]> {
    const { data } = await api.post('/api/platform/2fa/regenerate-recovery');
    return data.recovery_codes ?? [];
}

// -- Pairing & tokens --------------------------------------------------------

export type PairingStart = { code: string; expires_at: string; expires_in_secs: number };

export async function startPairing(label?: string): Promise<PairingStart> {
    const { data } = await api.post('/api/platform/pairing', { label });
    return data;
}

export type ExtensionToken = {
    id: number;
    name: string;
    abilities: string[];
    last_used_at: string | null;
    expires_at: string | null;
    created_at: string | null;
    is_legacy: boolean;
    is_expired: boolean;
};

export type TokensListing = {
    tokens: ExtensionToken[];
    limit: number;
};

export async function listExtensionTokens(): Promise<TokensListing> {
    const { data } = await api.get('/api/platform/extension-tokens');
    return { tokens: data.tokens ?? [], limit: data.limit ?? 5 };
}

export async function revokeExtensionToken(id: number): Promise<void> {
    await api.delete(`/api/platform/extension-tokens/${id}`);
}

// -- Admin -------------------------------------------------------------------

export type AdminUser = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    role: UserRole;
    is_disabled: boolean;
    last_login_at: string | null;
    created_at: string | null;
    has_two_factor: boolean;
    telegram_chat_id: string | null;
    telegram_linked_at: string | null;
};

export type Paginated<T> = {
    items: T[];
    page: number;
    per_page: number;
    total: number;
    last_page: number;
};

export async function adminListUsers(q = '', page = 1): Promise<Paginated<AdminUser>> {
    const { data } = await api.get('/api/platform/admin/users', { params: { q, page } });
    return {
        items: data.users ?? [],
        page: data.meta?.page ?? 1,
        per_page: data.meta?.per_page ?? 50,
        total: data.meta?.total ?? 0,
        last_page: data.meta?.last_page ?? 1,
    };
}

export async function adminDisableUser(id: number): Promise<AdminUser> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/disable`);
    return data.user;
}

export async function adminEnableUser(id: number): Promise<AdminUser> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/enable`);
    return data.user;
}

export async function adminListUserTokens(id: number): Promise<{ tokens: ExtensionToken[]; limit: number }> {
    const { data } = await api.get(`/api/platform/admin/users/${id}/extension-tokens`);
    return { tokens: data.tokens ?? [], limit: data.limit ?? 5 };
}

export async function adminRevokeToken(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/extension-tokens/${id}`);
}

export type AuditEvent = {
    id: number;
    occurred_at: string | null;
    actor: { id: number; name: string; email: string } | null;
    actor_ip: string | null;
    module: string;
    action: string;
    result: string;
    target_type: string | null;
    target_id: string | null;
    metadata: Record<string, unknown> | null;
};

export type HelpLink = { title: string; url: string };

export type ExtensionCard = {
    key: string;
    name: string;
    description: string;
    status: 'active' | 'coming_soon';
    pairing_url: string | null;
    tokens_url: string | null;
    has_download: boolean;
    install_instructions: string | null;
    help_links: HelpLink[];
};

export async function listExtensions(): Promise<ExtensionCard[]> {
    const { data } = await api.get('/api/platform/extensions');
    return data.extensions ?? [];
}

export function extensionDownloadUrl(key: string): string {
    return `/api/platform/extensions/${encodeURIComponent(key)}/download`;
}

export type AdminExtension = {
    id: number;
    key: string;
    name: string;
    description: string | null;
    status: 'active' | 'coming_soon' | 'disabled';
    install_instructions: string | null;
    help_links: HelpLink[];
    pairing_url: string | null;
    tokens_url: string | null;
    download_path: string | null;
    sort_order: number;
    has_download: boolean;
    created_at: string | null;
    updated_at: string | null;
};

export type AdminExtensionInput = Omit<AdminExtension, 'id' | 'has_download' | 'created_at' | 'updated_at'>;

export async function adminListExtensions(): Promise<{ extensions: AdminExtension[]; statuses: string[] }> {
    const { data } = await api.get('/api/platform/admin/extensions');
    return { extensions: data.extensions ?? [], statuses: data.statuses ?? ['active', 'coming_soon', 'disabled'] };
}

export async function adminCreateExtension(input: AdminExtensionInput): Promise<AdminExtension> {
    const { data } = await api.post('/api/platform/admin/extensions', input);
    return data.extension;
}

export async function adminUpdateExtension(id: number, input: AdminExtensionInput): Promise<AdminExtension> {
    const { data } = await api.put(`/api/platform/admin/extensions/${id}`, input);
    return data.extension;
}

export async function adminDeleteExtension(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/extensions/${id}`);
}

// -- Platform help links (page-level) ---------------------------------------

export type PlatformHelpLink = {
    id: number;
    title: string;
    url: string;
    sort_order: number;
};

export type AdminPlatformHelpLink = PlatformHelpLink & {
    created_at: string | null;
    updated_at: string | null;
};

export type PlatformHelpLinkInput = {
    title: string;
    url: string;
    sort_order?: number;
};

export async function listPlatformHelpLinks(): Promise<PlatformHelpLink[]> {
    const { data } = await api.get('/api/platform/help-links');
    return (data.data ?? []) as PlatformHelpLink[];
}

export async function adminListPlatformHelpLinks(): Promise<AdminPlatformHelpLink[]> {
    const { data } = await api.get('/api/platform/admin/help-links');
    return (data.data ?? []) as AdminPlatformHelpLink[];
}

export async function adminCreatePlatformHelpLink(input: PlatformHelpLinkInput): Promise<AdminPlatformHelpLink> {
    const { data } = await api.post('/api/platform/admin/help-links', input);
    return data.data as AdminPlatformHelpLink;
}

export async function adminUpdatePlatformHelpLink(id: number, input: PlatformHelpLinkInput): Promise<AdminPlatformHelpLink> {
    const { data } = await api.patch(`/api/platform/admin/help-links/${id}`, input);
    return data.data as AdminPlatformHelpLink;
}

export async function adminDeletePlatformHelpLink(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/help-links/${id}`);
}

// -- Analytics ---------------------------------------------------------------

export type AnalyticsSummary = {
    generated_at: string;
    codes: {
        today: number;
        last_7d: number;
        last_30d: number;
        success_30d: number;
        failed_30d: number;
        daily_7d: Array<{ date: string; count: number }>;
    };
    users_active_30d: number;
    sources_30d: Record<string, number>;
    top_users_30d: Array<{ user_id: number | null; name: string | null; email: string | null; count: number }>;
    top_emails_30d: Array<{ email: string; count: number }>;
    recent_failures: Array<{ occurred_at: string | null; status: string; source: string; email: string; user_id: number | null }>;
    recent_requests: Array<{
        occurred_at: string | null;
        user_id: number | null;
        user_name: string | null;
        user_email: string | null;
        email: string;
        status: string;
        source: string;
        success: boolean;
    }>;
    pairing: { started_30d: number; completed_30d: number; failed_30d: number };
    active_extension_tokens: number;
};

export async function adminAnalytics(): Promise<AnalyticsSummary> {
    const { data } = await api.get('/api/platform/admin/analytics');
    return data;
}

// -- Code-request log archive ------------------------------------------------

export type CodeRequestRow = {
    id: number;
    occurred_at: string | null;
    user_id: number | null;
    user_name: string | null;
    user_email: string | null;
    email: string;
    alias_input: string;
    status: string;
    source: string;
    source_identifier: string | null;
    success: boolean;
};

export type CodeRequestFilter = {
    q?: string;
    status?: string;
    source?: string;
    success?: '0' | '1';
    user_id?: number;
    since?: string;   // YYYY-MM-DD
    until?: string;   // YYYY-MM-DD
    page?: number;
};

export async function adminListCodeRequests(filter: CodeRequestFilter = {}): Promise<Paginated<CodeRequestRow>> {
    const { data } = await api.get('/api/platform/admin/code-requests', { params: filter });
    return {
        items: data.items ?? [],
        page: data.meta?.page ?? 1,
        per_page: data.meta?.per_page ?? 50,
        total: data.meta?.total ?? 0,
        last_page: data.meta?.last_page ?? 1,
    };
}

// -- Starlink per-user account access ----------------------------------------

export type StarlinkAccessType = 'exact' | 'wildcard' | 'domain';

export type StarlinkAccountAccess = {
    id: number;
    pattern: string;
    type: StarlinkAccessType;
    is_wildcard: boolean;
    created_at: string | null;
};

export type StarlinkAccountListing = {
    user: { id: number; name: string; email: string; is_admin: boolean };
    accounts: StarlinkAccountAccess[];
};

export async function adminListStarlinkAccounts(userId: number): Promise<StarlinkAccountListing> {
    const { data } = await api.get(`/api/platform/admin/starlink/users/${userId}/accounts`);
    return data;
}

export async function adminGrantStarlinkAccount(userId: number, pattern: string): Promise<StarlinkAccountAccess> {
    const { data } = await api.post(`/api/platform/admin/starlink/users/${userId}/accounts`, { pattern });
    return data.access;
}

export async function adminRevokeStarlinkAccount(userId: number, accessId: number): Promise<void> {
    await api.delete(`/api/platform/admin/starlink/users/${userId}/accounts/${accessId}`);
}

// -- User detail / lifecycle / profile --------------------------------------

export async function adminGetUser(id: number): Promise<AdminUser> {
    const { data } = await api.get(`/api/platform/admin/users/${id}`);
    return data.user;
}

export async function adminResetPassword(id: number): Promise<{ temporary_password: string; note: string }> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/reset-password`);
    return data;
}

export async function adminReset2FA(id: number): Promise<AdminUser> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/reset-2fa`);
    return data.user;
}

export async function adminLinkTelegram(id: number, telegramChatId: string): Promise<AdminUser> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/telegram`, {
        telegram_chat_id: telegramChatId,
    });
    return data.user;
}

export async function adminUnlinkTelegram(id: number): Promise<AdminUser> {
    const { data } = await api.delete(`/api/platform/admin/users/${id}/telegram`);
    return data.user;
}

export async function adminDeleteUser(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/users/${id}`);
}

/** One counted reason a deletion was refused. */
export type UserDeletionBlocker = { type: string; count: number };

/**
 * What deleting a user would do, as the server decides it: the live work that
 * refuses it, what goes with the account, and the Intake identities retired.
 * Counts only.
 */
export type UserDeletionImpact = {
    can_delete: boolean;
    blockers: UserDeletionBlocker[];
    removed: UserDeletionBlocker[];
    retired: UserDeletionBlocker[];
};

export async function adminUserDeletionImpact(id: number): Promise<UserDeletionImpact> {
    const { data } = await api.get(`/api/platform/admin/users/${id}/deletion-impact`);
    const impact = (data?.impact ?? {}) as Partial<UserDeletionImpact>;
    const list = (value: unknown): UserDeletionBlocker[] => (Array.isArray(value) ? (value as UserDeletionBlocker[]) : []);

    return {
        can_delete: impact.can_delete === true,
        blockers: list(impact.blockers),
        removed: list(impact.removed),
        retired: list(impact.retired),
    };
}

/**
 * Counted rows named in Arabic by key prefix — an unknown type is shown as its
 * own key rather than dropped, so nothing the server counted disappears.
 */
export function namedCounts(prefix: string, rows: UserDeletionBlocker[]): string {
    return rows
        .map((row) => {
            const label = (ar as unknown as Record<string, unknown>)[prefix + row.type];
            return `${typeof label === 'string' ? label : row.type} (${row.count})`;
        })
        .join('، ');
}

/**
 * The confirmation an administrator reads before deleting: what is removed and
 * which identities are retired, then the question.
 */
export function deletionConfirmText(impact: UserDeletionImpact): string {
    const lines: string[] = [];
    if (impact.removed.length > 0) lines.push(`${ar.delete_user_removes} ${namedCounts('delete_removes_', impact.removed)}`);
    if (impact.retired.length > 0) lines.push(`${ar.delete_user_retires} ${namedCounts('delete_retires_', impact.retired)}`);
    lines.push(ar.delete_user_confirm);

    return lines.join('\n');
}

/**
 * The blockers behind a 409 `user_delete_blocked`, or an empty list.
 *
 * The server writes the sentence; this only names the records behind it, so
 * the administrator knows which page to go to next instead of being told
 * «no» twice.
 */
export function userDeletionBlockers(err: unknown): UserDeletionBlocker[] {
    const blockers = (err as { response?: { data?: { blockers?: unknown } } })?.response?.data?.blockers;

    return Array.isArray(blockers) ? (blockers as UserDeletionBlocker[]) : [];
}

/**
 * The refusal sentence, plus the records that caused it.
 *
 * The server already writes a human message and `describeError` renders it.
 * What it cannot write is which page to go to next, so the counted blockers
 * are appended by name. An unrecognised type is shown as its own key rather
 * than dropped — a blocker nobody can see is how an administrator ends up
 * retrying a button that will never work.
 */
export function deletionBlockedMessage(err: unknown): string {
    const named = namedCounts('delete_blocked_', userDeletionBlockers(err));
    const sentence = friendlyMessage(err, ar.generic_error);

    return named === '' ? sentence : `${sentence} — ${named}`;
}

/** The same refusal, from the preview, before anything was pressed. */
export function deletionBlockedPreview(impact: UserDeletionImpact): string {
    return `${ar.delete_user_blocked_preview} — ${namedCounts('delete_blocked_', impact.blockers)}`;
}

export type AdminUserPatch = {
    name?: string;
    email?: string;
    role?: UserRole;
};

export async function adminUpdateUser(id: number, patch: AdminUserPatch): Promise<AdminUser> {
    const { data } = await api.patch(`/api/platform/admin/users/${id}`, patch);
    return data.user;
}

export async function adminRevokeAllTokens(id: number): Promise<number> {
    const { data } = await api.post(`/api/platform/admin/users/${id}/revoke-all-tokens`);
    return Number(data.revoked ?? 0);
}

export async function updateOwnProfile(name: string): Promise<{ id: number; name: string; email: string; is_admin: boolean }> {
    const { data } = await api.patch('/api/platform/profile', { name });
    return data.user;
}

export type AdminInvitePayload = {
    email: string;
    name?: string;
    role: UserRole;
    ttl_hours?: number;
    telegram_chat_id?: string;
};

export async function adminInviteUser(input: AdminInvitePayload):
    Promise<{ invite: { email: string; name: string; role: string; expires_at: string; url: string }; note: string }> {
    const { data } = await api.post('/api/platform/admin/users/invite', input);
    return data;
}

export type ProfileSecurity = {
    user: {
        id: number; name: string; email: string;
        is_admin: boolean;
        last_login_at: string | null;
        password_set_at: string | null;
    };
    two_factor: { enrolled: boolean; recovery_codes_remaining: number };
};

export async function fetchProfileSecurity(): Promise<ProfileSecurity> {
    const { data } = await api.get('/api/platform/profile/security');
    return data;
}

export async function changeOwnPassword(current: string, next: string, nextConfirm: string): Promise<void> {
    await api.post('/api/platform/profile/password', {
        current_password: current,
        new_password: next,
        new_password_confirmation: nextConfirm,
    });
}

export async function adminListAuditEvents(filters: {
    module?: string;
    action?: string;
    user?: number;
    q?: string;
    page?: number;
} = {}): Promise<Paginated<AuditEvent>> {
    const { data } = await api.get('/api/platform/admin/audit', { params: filters });
    return {
        items: data.events ?? [],
        page: data.meta?.page ?? 1,
        per_page: data.meta?.per_page ?? 50,
        total: data.meta?.total ?? 0,
        last_page: data.meta?.last_page ?? 1,
    };
}

/* ---------------------------------------------------------------------------
 * System Logs (admin, read-only)
 *
 * `fileId` is an opaque identifier the server minted — never a path or a
 * filename. The backend resolves it by enumerating the log directory, so there
 * is no value this client can send that reaches an arbitrary file.
 * ------------------------------------------------------------------------- */

export type SystemLogLevel = 'ERROR' | 'WARNING' | 'INFO' | 'DEBUG';

export interface SystemLogFile {
    id: string;
    name: string;
    date: string | null;
    size: number;
    modified_at: string;
}

export interface SystemLogEntry {
    timestamp: string;
    channel: string;
    level: SystemLogLevel | string;
    event: string | null;
    message: string;
    module: string;
    context: Record<string, unknown> | null;
    exception_class: string | null;
    stack_trace: string | null;
}

export interface SystemLogCatalog {
    files: SystemLogFile[];
    modules: string[];
    levels: SystemLogLevel[];
    max_per_page: number;
}

export interface SystemLogPage {
    file: SystemLogFile | null;
    entries: SystemLogEntry[];
    next_cursor: number | null;
    exhausted: boolean;
    scanned_bytes: number;
    counts: Record<string, number>;
}

export async function adminListSystemLogFiles(): Promise<SystemLogCatalog> {
    const { data } = await api.get('/api/platform/admin/system-logs/files');
    return {
        files: data.files ?? [],
        modules: data.modules ?? [],
        levels: data.levels ?? [],
        max_per_page: data.max_per_page ?? 100,
    };
}

export async function adminListSystemLogEntries(filters: {
    file?: string;
    level?: string;
    module?: string;
    q?: string;
    cursor?: number;
    per_page?: number;
} = {}): Promise<SystemLogPage> {
    const { data } = await api.get('/api/platform/admin/system-logs/entries', { params: filters });
    return {
        file: data.file ?? null,
        entries: data.entries ?? [],
        next_cursor: data.next_cursor ?? null,
        exhausted: data.exhausted ?? true,
        scanned_bytes: data.scanned_bytes ?? 0,
        counts: data.counts ?? {},
    };
}