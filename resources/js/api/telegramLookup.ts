import { api } from './client';

/**
 * Account-lookup bot administration.
 *
 * Every capability arrives as a server-computed boolean. The client is never
 * given a permission string to evaluate, and never sends one.
 */

export type LookupScopeSummary = {
    kind: 'all' | 'scoped' | 'none';
    names: string[];
};

export type LookupUser = {
    id: number;
    name: string;
    email: string;
    role: string;
    is_disabled: boolean;
    telegram_chat_id: string | null;
    telegram_linked_at: string | null;
    can_use_lookup: boolean;
    can_view_accounts: boolean;
    can_view_sensitive: boolean;
    scope: LookupScopeSummary;
    last_lookup_at: string | null;
};

export type LookupUserPage = {
    items: LookupUser[];
    meta: { page: number; per_page: number; total: number; last_page: number };
};

export type LookupUserFilters = {
    search?: string;
    only_linked?: boolean;
    page?: number;
};

export async function listLookupUsers(filters: LookupUserFilters = {}): Promise<LookupUserPage> {
    const { data } = await api.get('/api/telegram-account-lookup/admin/users', { params: filters });
    return data;
}

export async function linkLookupChat(userId: number, telegramChatId: string): Promise<LookupUser> {
    const { data } = await api.post(`/api/telegram-account-lookup/admin/users/${userId}/telegram`, {
        telegram_chat_id: telegramChatId,
    });
    return data.user;
}

export async function unlinkLookupChat(userId: number): Promise<LookupUser> {
    const { data } = await api.delete(`/api/telegram-account-lookup/admin/users/${userId}/telegram`);
    return data.user;
}

export type LookupAuditRow = {
    id: number;
    occurred_at: string;
    action: string;
    result: 'success' | 'denied' | 'error';
    user_id: number | null;
    user_name: string | null;
    search_type: string | null;
    result_count: number | null;
    duration_ms: number | null;
    account_number: string | null;
    failure_category: string | null;
    sensitive_included: boolean | null;
};

export type LookupAuditPage = {
    items: LookupAuditRow[];
    meta: { page: number; per_page: number; total: number; last_page: number };
    actions: string[];
};

export type LookupAuditFilters = {
    action?: string;
    result?: string;
    since?: string;
    until?: string;
    page?: number;
};

export async function listLookupAudit(filters: LookupAuditFilters = {}): Promise<LookupAuditPage> {
    const { data } = await api.get('/api/telegram-account-lookup/admin/audit', { params: filters });
    return data;
}
