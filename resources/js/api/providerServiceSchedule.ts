/** Provider timing is separate from canonical service and financial status. */
export interface ProviderServiceSchedule {
    state: 'scheduled' | 'due_unverified' | 'cancelled' | 'fulfilled';
    kind: 'provider_service_end';
    effective_at: string | null;
    observed_at: string | null;
    confirmed_at?: string | null;
}

/** No client clock promotes scheduled to stopped (or even due). */
export function pendingServiceSchedule(value: unknown): { state: 'scheduled' | 'due_unverified'; date: string | null } | null {
    if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
    const schedule = value as Partial<ProviderServiceSchedule>;
    if (schedule.kind !== 'provider_service_end'
        || (schedule.state !== 'scheduled' && schedule.state !== 'due_unverified')) return null;
    const raw = schedule.effective_at;
    const timestamp = typeof raw === 'string'
        && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/.test(raw)
        ? Date.parse(raw) : NaN;
    return {
        state: schedule.state,
        date: Number.isFinite(timestamp) ? new Date(timestamp).toISOString().slice(0, 19).replace('T', ' ') + ' UTC' : null,
    };
}
