/**
 * Small inline-SVG line chart for 7-day series. No chart library — keeps
 * the bundle slim and the styling consistent with the rest of the
 * design system. RTL-friendly: data is plotted left → right (oldest →
 * newest), which is the conventional reading direction for time series
 * regardless of UI language.
 */
export function MiniChart({ data, height = 160 }: {
    data: Array<{ date: string; count: number }>;
    height?: number;
}) {
    if (!data || data.length === 0) {
        return <div className="empty" style={{ padding: '1.5rem 0' }}>—</div>;
    }

    const W = 600;            // viewBox width (responsive via CSS)
    const H = height;
    const padL = 36, padR = 12, padT = 14, padB = 24;
    const innerW = W - padL - padR;
    const innerH = H - padT - padB;

    const max = Math.max(1, ...data.map(d => d.count));
    const stepX = data.length > 1 ? innerW / (data.length - 1) : 0;

    const points = data.map((d, i) => {
        const x = padL + i * stepX;
        const y = padT + innerH - (d.count / max) * innerH;
        return { x, y, ...d };
    });

    const linePath = points.map((p, i) => `${i === 0 ? 'M' : 'L'}${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ');
    const areaPath = `${linePath} L${points[points.length - 1].x.toFixed(1)},${(padT + innerH).toFixed(1)} L${points[0].x.toFixed(1)},${(padT + innerH).toFixed(1)} Z`;

    // Two horizontal grid lines (mid + top).
    const gridYs = [padT, padT + innerH / 2];

    // Y-axis labels: max and 0.
    const labels = [
        { y: padT + 4,            v: String(max) },
        { y: padT + innerH,       v: '0' },
    ];

    return (
        <svg className="minichart" viewBox={`0 0 ${W} ${H}`} preserveAspectRatio="none" role="img">
            {gridYs.map((y, i) => (
                <line key={i} className="grid" x1={padL} x2={W - padR} y1={y} y2={y} />
            ))}
            <line className="axis" x1={padL} x2={W - padR} y1={padT + innerH} y2={padT + innerH} />

            <path className="area" d={areaPath} />
            <path className="line" d={linePath} />

            {points.map((p, i) => (
                <circle key={i} className="dot" cx={p.x} cy={p.y} r={3} />
            ))}

            {/* Y axis labels (start of viewBox in RTL = right edge visually) */}
            {labels.map((l, i) => (
                <text key={i} className="label" x={padL - 6} y={l.y} textAnchor="end">{l.v}</text>
            ))}

            {/* X axis: only first / mid / last to avoid clutter */}
            {[0, Math.floor(points.length / 2), points.length - 1].map((idx, i) => {
                const p = points[idx];
                const dayLabel = p.date.slice(5); // MM-DD
                return (
                    <text key={i} className="label" x={p.x} y={padT + innerH + 16} textAnchor="middle">{dayLabel}</text>
                );
            })}
        </svg>
    );
}
