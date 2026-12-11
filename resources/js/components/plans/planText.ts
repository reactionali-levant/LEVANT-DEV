import { arabicDate } from '../../lib/arabicDate';
import { ar } from '../../i18n/ar';

/** A catalog key built at runtime (a status, a direction, a reason), never shown raw. */
export function text(key: string, fallback?: string): string {
    return (ar as unknown as Record<string, string>)[key] ?? fallback ?? key;
}

/**
 * A left-to-right figure (`50 GB`) for a plain-text Arabic string, isolated so
 * the number and its unit stay in order — unisolated, `حزمة 50 GB` renders as
 * «حزمة GB 50». Where JSX is available, `<bdi dir="ltr">` does the same.
 */
export function ltr(value: string): string {
    return `⁦${value}⁩`;
}

/** `ar` templates use `:name` placeholders. */
export function fill(template: string, values: Record<string, string | number>): string {
    return Object.entries(values).reduce((out, [name, value]) => out.split(`:${name}`).join(String(value)), template);
}

/**
 * A stored instant as the day it fell on HERE, in the app's month names and
 * Western digits — the same day `toLocaleDateString` gave before, without the
 * browser deciding the digits.
 */
export function localDay(iso: string | null): string {
    if (iso === null) return '—';
    const at = new Date(iso);
    if (Number.isNaN(at.getTime())) return '—';
    const pad = (n: number) => String(n).padStart(2, '0');

    return arabicDate(`${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}`);
}

/** `monthly` in words; any other cycle code is shown as the code it is. */
export function cycleLabel(cycle: string): string {
    return cycle === 'monthly' ? ar.plan_cycle_monthly : cycle;
}

/** Why a configuration is not for sale, in words — never the raw code. */
export function unavailable(reason: string): string {
    const why = (ar as unknown as Record<string, string>)[`plan_unavailable_${reason}`];

    return why ? `${ar.plan_blocks_unavailable}: ${why}` : ar.plan_blocks_unavailable;
}
