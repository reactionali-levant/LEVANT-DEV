import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { AXIS, TOKENS } from './chartTheme';
import { BAR_CURSOR, MOTION, defaultCount } from './chartParts';
import { ChartTooltip, type LegendItem } from './ChartTooltip';

export interface CategoryRow {
    key: string;
    label: string;
    values: Record<string, number>;
}

type Props = {
    rows: CategoryRow[];
    /** One series is one colour for every bar; two or more are labelled by the card's legend. */
    series: LegendItem[];
    formatValue?: (value: number) => string;
};

/**
 * Horizontal bars for comparing named categories.
 *
 * Horizontal because the categories are Arabic phrases ("إعادات التفعيل"),
 * which fit beside a bar and never fit under a column. The labels stand on the
 * right and the bars grow leftwards from them, as the page reads.
 *
 * A single series runs along a soft track, so a short bar still reads as a
 * share of the longest, and its value travels with its name — "ميني · 480" —
 * instead of sitting at a bar end the reversed axis would mirror onto the
 * label. The value axis is then redundant and is not drawn.
 */
export function CategoryBarChart({ rows, series, formatValue = defaultCount }: Props) {
    const single = series.length === 1;
    const data = rows.map((row) => ({
        label: single ? `${row.label} · ${formatValue(row.values[series[0].key] ?? 0)}` : row.label,
        ...row.values,
    }));

    return (
        <ResponsiveContainer width="100%" height="100%">
            <BarChart
                data={data}
                layout="vertical"
                margin={{ top: 4, right: 4, left: single ? 4 : 8, bottom: single ? 4 : 0 }}
                barGap={3}
                barCategoryGap={single ? '30%' : '24%'}
            >
                {!single && <CartesianGrid horizontal={false} stroke={AXIS.grid} strokeOpacity={0.85} />}
                <XAxis
                    type="number"
                    reversed
                    hide={single}
                    allowDecimals={false}
                    tick={AXIS.tick}
                    tickLine={false}
                    axisLine={false}
                    tickFormatter={(v: number) => formatValue(v)}
                />
                <YAxis
                    type="category"
                    dataKey="label"
                    orientation="right"
                    width={single ? 176 : 128}
                    tick={{ fill: TOKENS.inkSoft, fontSize: 12.5 }}
                    tickLine={false}
                    axisLine={false}
                />
                <Tooltip
                    cursor={BAR_CURSOR}
                    content={(props) => <ChartTooltip {...props} formatLabel={(l) => l} formatValue={formatValue} />}
                />
                {series.map((item) => (
                    <Bar
                        key={item.key}
                        dataKey={item.key}
                        name={item.label}
                        fill={item.color}
                        maxBarSize={single ? 18 : 12}
                        radius={6}
                        background={single ? { fill: TOKENS.bg, radius: 6 } : undefined}
                        {...MOTION}
                    />
                ))}
            </BarChart>
        </ResponsiveContainer>
    );
}
