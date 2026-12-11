import { AXIS, TOKENS } from './chartTheme';
import { formatDay } from './format';

/**
 * The presentation every dashboard chart shares, in one place, so a time axis
 * or a grid cannot look different from one card to the next.
 *
 * Right-to-left READING is expressed here rather than through CSS direction:
 * time axes are reversed so the latest day sits at the page's end, and value
 * axes stand on the right. (The SVG itself is laid out left-to-right — an
 * inherited `direction: rtl` mirrors `text-anchor` and puts labels on bars.)
 */

export const CHART_MARGIN = { top: 14, right: 6, left: 6, bottom: 2 } as const;

/** Horizontal hairlines only, one step off the surface — never dashed. */
export const GRID = { vertical: false, stroke: AXIS.grid, strokeOpacity: 0.85 } as const;

export const TIME_AXIS = {
    dataKey: 'date',
    reversed: true,
    tickFormatter: (value: string) => formatDay(value),
    tick: AXIS.tick,
    tickLine: false,
    axisLine: false,
    tickMargin: 10,
    minTickGap: 32,
    interval: 'preserveStartEnd' as const,
};

export function valueAxis(formatValue: (value: number) => string, allowDecimals = false) {
    return {
        orientation: 'right' as const,
        width: 52,
        tick: AXIS.tick,
        tickLine: false,
        axisLine: false,
        tickMargin: 6,
        tickCount: 5,
        allowDecimals,
        tickFormatter: (value: number) => formatValue(value),
    };
}

/** A soft vertical guide under the pointer for time series; a light wash for bars. */
export const LINE_CURSOR = { stroke: TOKENS.inkMute, strokeWidth: 1, strokeOpacity: 0.4 } as const;

export const BAR_CURSOR = { fill: TOKENS.line, fillOpacity: 0.35 } as const;

/**
 * Charts draw in once, briefly, and not at all for somebody who asked the
 * system for less motion.
 */
export const MOTION = {
    isAnimationActive: typeof window === 'undefined'
        || typeof window.matchMedia !== 'function'
        || !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    animationDuration: 550,
    animationEasing: 'ease-out' as const,
};

/** A DOM-safe id for `<linearGradient>`: React's `useId()` carries colons that break `url(#…)`. */
export function gradientId(base: string, key: string): string {
    return `${base.replace(/[^a-zA-Z0-9_-]/g, '')}-${key.replace(/[^a-zA-Z0-9_-]/g, '')}`;
}

export function defaultCount(value: number): string {
    return value.toLocaleString('en-US');
}
