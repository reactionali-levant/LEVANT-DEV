import { useId } from 'react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { arabicDate } from '../../lib/arabicDate';
import { TOKENS } from './chartTheme';
import { BAR_CURSOR, CHART_MARGIN, GRID, LINE_CURSOR, MOTION, TIME_AXIS, defaultCount, gradientId, valueAxis } from './chartParts';
import { ChartTooltip, type LegendItem } from './ChartTooltip';

type Props = {
    /** One row per day: `{ date, [series.key]: number }`. */
    rows: Array<Record<string, number | string>>;
    series: LegendItem[];
    /** Layer the series into one mountain whose ridge is the day's total. */
    stacked?: boolean;
    formatValue?: (value: number) => string;
    allowDecimals?: boolean;
};

/**
 * A day-by-day series as smooth, softly filled areas.
 *
 * `monotone` curves pass through every point and never overshoot — a day with
 * three stops is drawn at three, never at 3.4 or below zero on the way down —
 * so the smoothing is presentation and not a change to the numbers. Points are
 * drawn only on short periods, where each one is worth seeing; on a month or a
 * quarter they become noise, and the crosshair finds the day instead.
 *
 * A single day cannot draw an area, so it falls back to one column.
 */
export function TrendAreaChart({ rows, series, stacked = false, formatValue = defaultCount, allowDecimals = false }: Props) {
    const base = useId();
    const showDots = rows.length <= 10;
    const tooltip = (
        <Tooltip
            cursor={rows.length === 1 ? BAR_CURSOR : LINE_CURSOR}
            content={(props) => (
                <ChartTooltip
                    {...props}
                    formatLabel={arabicDate}
                    formatValue={formatValue}
                    hideZero={series.length > 2}
                    showTotal={stacked && series.length > 1}
                />
            )}
        />
    );

    if (rows.length === 1) {
        return (
            <ResponsiveContainer width="100%" height="100%">
                <BarChart data={rows} margin={CHART_MARGIN} barCategoryGap="38%">
                    <CartesianGrid {...GRID} />
                    <XAxis {...TIME_AXIS} />
                    <YAxis {...valueAxis(formatValue, allowDecimals)} />
                    {tooltip}
                    {series.map((item, index) => (
                        <Bar
                            key={item.key}
                            dataKey={item.key}
                            name={item.label}
                            stackId={stacked ? 'day' : undefined}
                            fill={item.color}
                            stroke={TOKENS.card}
                            strokeWidth={1}
                            maxBarSize={48}
                            radius={!stacked || index === series.length - 1 ? [6, 6, 0, 0] : 0}
                            {...MOTION}
                        />
                    ))}
                </BarChart>
            </ResponsiveContainer>
        );
    }

    return (
        <ResponsiveContainer width="100%" height="100%">
            <AreaChart data={rows} margin={CHART_MARGIN}>
                <defs>
                    {series.map((item) => (
                        <linearGradient key={item.key} id={gradientId(base, item.key)} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={item.color} stopOpacity={stacked ? 0.34 : 0.26} />
                            <stop offset="100%" stopColor={item.color} stopOpacity={stacked ? 0.08 : 0.02} />
                        </linearGradient>
                    ))}
                </defs>
                <CartesianGrid {...GRID} />
                <XAxis {...TIME_AXIS} />
                <YAxis {...valueAxis(formatValue, allowDecimals)} />
                {tooltip}
                {series.map((item) => (
                    <Area
                        key={item.key}
                        type="monotone"
                        dataKey={item.key}
                        name={item.label}
                        stackId={stacked ? 'total' : undefined}
                        stroke={item.color}
                        strokeWidth={2}
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        fill={`url(#${gradientId(base, item.key)})`}
                        dot={showDots ? { r: 3, fill: item.color, stroke: TOKENS.card, strokeWidth: 2 } : false}
                        activeDot={{ r: 4.5, fill: item.color, stroke: TOKENS.card, strokeWidth: 2 }}
                        {...MOTION}
                    />
                ))}
            </AreaChart>
        </ResponsiveContainer>
    );
}
