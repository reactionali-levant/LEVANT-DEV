import { arabicPluralForm, durationParts, type AnalyticsPeriod, type AnalyticsScope, type Count, type OperationType, type StatusBucket, type StatusSlice } from '../../api/dashboardAnalyticsContract';
import { activationPackageLabel } from '../../api/activationPackage';
import { arabicDate, dayAndMonth } from '../../lib/arabicDate';
import { ar } from '../../i18n/ar';

/** A count as it reads: thousands grouped, Western digits, and "—" for unknown. */
export function formatCount(value: Count): string {
    return value === null ? '—' : value.toLocaleString('en-US');
}

/** «5 عمليات», «عملية واحدة» — or «—» when the count is unknown. */
export function operationsCount(value: Count): string {
    return value === null ? formatCount(value) : ar.dashboard_operations_count(formatCount(value), arabicPluralForm(value));
}

/** «4 أجهزة مختلفة», «جهاز واحد» — or «—» when the count is unknown. */
export function distinctDevices(value: Count): string {
    return value === null ? formatCount(value) : ar.dashboard_distinct_devices(formatCount(value), arabicPluralForm(value));
}

export function formatPercent(value: Count): string {
    return value === null ? '—' : ar.dashboard_percent(value.toLocaleString('en-US', { maximumFractionDigits: 1 }));
}

/**
 * `5.4 ساعة`, `3 أيام`, `12 يومًا`. Whole numbers take the Arabic counted
 * form; a fraction reads with the singular unit, as it is spoken.
 */
export function formatDuration(hours: Count): string {
    const parts = durationParts(hours);
    if (parts === null) return '—';
    const value = parts.value.toLocaleString('en-US', { maximumFractionDigits: 1 });
    const form = !Number.isInteger(parts.value) ? 'one'
        : parts.value >= 3 && parts.value <= 10 ? 'few'
            : parts.value === 2 ? 'two' : parts.value > 10 ? 'many' : 'one';

    return parts.unit === 'hours' ? ar.dashboard_hours(value, form) : ar.dashboard_days(value, form);
}

/**
 * A supplier amount as it reads on the dashboard: `$61,230`, `$115.50`.
 *
 * String surgery on the server's decimal, never a float, so the figure cannot
 * be rounded on its way to the screen. A zero fraction is dropped, as it is on
 * the ledger page; any other fraction is kept exactly.
 */
export function formatUsd(stored: string | null): string {
    if (stored === null) return '—';
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(stored);
    if (match === null) return stored;
    const whole = match[1].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const fraction = match[2] !== undefined && /[1-9]/.test(match[2]) ? `.${match[2].padEnd(2, '0')}` : '';

    return `$${whole}${fraction}`;
}

/** An axis tick: `7 أكتوبر`. */
export function formatDay(iso: string): string {
    return dayAndMonth(iso);
}

export function operationLabel(type: OperationType): string {
    return ar[`dashboard_op_${type}`];
}

/** The request type itself, as the rest of the platform names it. */
export function requestTypeLabel(type: string): string {
    const key = `approvals_command_${type}` as keyof typeof ar;
    const label = ar[key];

    return typeof label === 'string' ? label : type;
}

export function statusLabel(bucket: Pick<StatusBucket, 'status' | 'kind'> | StatusSlice): string {
    switch (bucket.kind) {
        case 'legacy':
            return ar.dashboard_status_legacy(bucket.status ?? '');
        case 'unset':
            return ar.dashboard_status_unset;
        case 'other':
            return ar.dashboard_status_other;
        case 'rest':
            return ar.dashboard_status_rest;
        default:
            return bucket.status ?? ar.dashboard_value_unknown;
    }
}

export function deviceTypeLabel(key: string): string {
    if (key === 'standard') return ar.dashboard_device_standard;
    if (key === 'mini') return ar.dashboard_device_mini;

    return ar.dashboard_value_unknown;
}

export function packageLabel(key: string): string {
    return key === '100gb' || key === 'unlimited' ? activationPackageLabel(key) : ar.dashboard_value_unknown;
}

/** Whose numbers these are, in one line — the dashboard's and the drill-down's. */
export function scopeLine(scope: AnalyticsScope): string {
    const names = scope.classifications.map((c) => c.name);
    switch (scope.kind) {
        case 'global': return ar.dashboard_scope_global;
        case 'classification': return ar.dashboard_scope_classification(names[0] ?? '');
        case 'classifications': return ar.dashboard_scope_classifications(names.join('، '));
        case 'own': return ar.dashboard_scope_own;
        case 'accounts': return ar.dashboard_scope_accounts;
        case 'activations': return ar.dashboard_scope_activations;
        case 'finance': return ar.dashboard_scope_finance;
        default: return '';
    }
}

/** The period's boundaries, in the timezone the server computed them in. */
export function periodLine(period: AnalyticsPeriod): string {
    return ar.dashboard_range(
        arabicDate(period.start.slice(0, 10)),
        arabicDate(period.end.slice(0, 10)),
        period.timezone,
    );
}

/**
 * An instant as `13 سبتمبر 2026، 14:05`, read in the SERVER's timezone — the
 * one the period is in — never the browser's, so a completion shown near
 * midnight sits on the same day the period filed it under.
 */
export function instantIn(iso: string | null, timeZone: string): string {
    if (iso === null) return '—';
    try {
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', {
                timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
            }).formatToParts(new Date(iso)).map((part) => [part.type, part.value]),
        );

        return `${arabicDate(`${parts.year}-${parts.month}-${parts.day}`)}، ${parts.hour}:${parts.minute}`;
    } catch {
        return iso;
    }
}
