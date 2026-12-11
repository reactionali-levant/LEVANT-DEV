import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { shareOf, statusSlices, type StatusBucket, type StatusSlice } from '../../api/dashboardAnalyticsContract';
import { statusCellColors } from '../../api/serviceStatusColors';
import { ar } from '../../i18n/ar';
import { STATUS_FALLBACKS } from './chartTheme';
import { MOTION } from './chartParts';
import { ChartTooltip } from './ChartTooltip';
import { formatCount, formatPercent, statusLabel } from './format';

/**
 * A slice's colour: the owner's status colour from the accounts table when
 * the status has one, else a muted neutral taken in a fixed order.
 */
function sliceColors(slices: StatusSlice[]): string[] {
    let fallback = 0;

    return slices.map((slice) => {
        const own = slice.kind === 'canonical' ? statusCellColors(slice.status).statusCell : undefined;

        return own ?? STATUS_FALLBACKS[Math.min(fallback++, STATUS_FALLBACKS.length - 1)];
    });
}

/**
 * What the estate looks like right now, as a part-to-whole.
 *
 * At most five segments: past that the smallest fold into «أخرى», because a
 * donut stops being readable long before it runs out of colours. The legend
 * beside it — and the table view — list every bucket, zero or not. The ring
 * and its legend sit side by side when the card is wide enough and stack when
 * it is not.
 */
export function StatusDonut({ buckets, total }: { buckets: StatusBucket[]; total: number }) {
    const slices = statusSlices(buckets);
    const colors = sliceColors(slices);
    const data = slices.map((slice) => ({ name: statusLabel(slice), value: slice.count }));

    return (
        <div className="dash-donut">
            <div className="dash-donut__plot">
                <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                        <Pie
                            data={data}
                            dataKey="value"
                            nameKey="name"
                            innerRadius="70%"
                            outerRadius="96%"
                            paddingAngle={data.length > 1 ? 2 : 0}
                            cornerRadius={5}
                            stroke="none"
                            startAngle={90}
                            endAngle={-270}
                            {...MOTION}
                        >
                            {data.map((slice, index) => <Cell key={slice.name} fill={colors[index]} />)}
                        </Pie>
                        <Tooltip content={(props) => <ChartTooltip {...props} formatLabel={() => ''} formatValue={(v) => `${formatCount(v)} · ${formatPercent(shareOf(v, total))}`} />} />
                    </PieChart>
                </ResponsiveContainer>
                <div className="dash-donut__center" aria-hidden="true">
                    <strong>{formatCount(total)}</strong>
                    <span>{ar.dashboard_devices_unit}</span>
                </div>
            </div>
            <ul className="dash-donut__legend">
                {slices.map((slice, index) => (
                    <li key={slice.key}>
                        <span className="dash-legend__swatch" style={{ background: colors[index] }} aria-hidden="true" />
                        <span className="dash-donut__name">{statusLabel(slice)}</span>
                        <strong>{formatCount(slice.count)}</strong>
                        <span className="dash-donut__share">{formatPercent(shareOf(slice.count, total))}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
