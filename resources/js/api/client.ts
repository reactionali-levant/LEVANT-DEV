/**
 * Tiny axios wrapper. The dashboard authenticates via Sanctum cookies, so
 * every request must include credentials and the XSRF-TOKEN header.
 *
 * Before any non-GET API call, the SPA must once hit /sanctum/csrf-cookie
 * to receive the XSRF-TOKEN cookie. We auto-do that on first POST.
 */

import axios, { AxiosInstance } from 'axios';

import { describeError } from './errors';

let csrfReady = false;

export const api: AxiosInstance = axios.create({
    baseURL: '/',
    withCredentials: true,
    withXSRFToken: true,
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

async function ensureCsrf() {
    if (csrfReady) return;
    await axios.get('/sanctum/csrf-cookie', { withCredentials: true });
    csrfReady = true;
}

api.interceptors.request.use(async (config) => {
    const method = (config.method ?? 'get').toLowerCase();
    if (method !== 'get' && method !== 'head') {
        await ensureCsrf();
    }
    return config;
});

/**
 * Every role the server can report on a user.
 *
 * `classification_supervisor` and `sender` are scoped roles: their account
 * visibility comes from a single hierarchy assignment resolved server-side, and
 * they receive a restricted account projection. Nothing on the client decides
 * either — this type exists so a `/me` payload is described accurately.
 */
export type UserRole =
    | 'admin' | 'employee' | 'billing' | 'finance' | 'classification_supervisor' | 'sender'
    // An administrator-created role. Its key is data from `platform_roles`,
    // so the six shipped keys stay named for the code that means one of them.
    | (string & {});

/*
 * Which roles the user screens may ASSIGN is no longer a constant here: it is
 * the active, non-intake roles the server lists, filtered by
 * `assignableRoleOptions()` in accessContract.ts. A sender or supervisor still
 * arrives through its own workflow, with the one assignment that defines it.
 */

export type ProfileUser = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    role: UserRole;
};

export type Module = {
    key: string;
    name: string;
    url: string;
};

export type NextStep = 'setup_2fa' | 'challenge_2fa' | 'dashboard';

/**
 * The sentence to show for a failed request.
 *
 * Kept as a re-export rather than rewritten in place: 134 call sites across 49
 * files already ask this question, and they were all getting the same generic
 * answer because this function looked for a `message` field the API does not
 * send. Improving the answer here improves every one of them without touching
 * any of them.
 *
 * The work is in `describeError` — see errors.ts for why a code beats a status
 * and why an unrecognised code is never echoed.
 */
export function friendlyMessage(err: unknown, fallback: string): string {
    return describeError(err, fallback);
}

/**
 * The HTTP status behind a failed request, or null when it never reached the
 * server (a network drop, an abort, a client-side contract error).
 *
 * Callers use this to tell an answer from a fault: 403 and 404 are answers and
 * get their own wording, everything else is retryable.
 */
export function errorStatus(err: unknown): number | null {
    const status = (err as { response?: { status?: number } })?.response?.status;
    return typeof status === 'number' ? status : null;
}

/**
 * The machine-readable `code` this API returns alongside a refusal, when there
 * is one. Never the exception text — that is not for the UI.
 */
export function errorCode(err: unknown): string | null {
    const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
    return typeof code === 'string' && code.length > 0 ? code : null;
}

/**
 * True when an axios error is a 401 — the cookie session was rejected by the
 * server (expired, dropped, or never accepted). Callers should stop any
 * polling loops and prompt the user to re-authenticate, never retry blindly.
 */
export function isAuthError(err: unknown): boolean {
    return errorStatus(err) === 401;
}

/**
 * True when a sensitive admin write was refused because the 2FA freshness
 * window (2fa.fresh:15) lapsed. Callers should redirect the user through
 * /two-factor to re-verify, not show a generic error.
 */
export function isFresh2faError(err: unknown): boolean {
    const e = err as { response?: { status?: number; data?: { code?: string } } };
    return e?.response?.status === 403 && e?.response?.data?.code === '2fa_fresh_required';
}
