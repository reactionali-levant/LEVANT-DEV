import { ar } from '../../i18n/ar';

/** The part of Recharts' tooltip payload this readout reads. */
interface TooltipEntry {
    dataKey?: unknown;
    name?: unknown;
    value?: unknown;
    color?: string;
}

type Props = {
    active?: boolean;
    payload?: ReadonlyArray<TooltipEntry>;
    label?: string | number;
    formatLabel: (label: string) => string;
    formatValue: (value: number) => string;
    /** Drop zero rows — with six series a day with two stops should read as two stops, not five zeros. */
    hideZero?: boolean;
    /** Add the day's total, for layered series whose ridge IS the total. */
    showTotal?: boolean;
};

/**
 * The hover readout, built for a right-to-left page.
 *
 * Value first and strong, series name after it and quieter: the reader already
 * knows which series they pointed at and wants the number. Each row is keyed
 * by a short stroke of the series colour, never by coloured text. Recharts
 * shows the same readout on keyboard focus.
 */
export function ChartTooltip({ active, payload, label, formatLabel, formatValue, hideZero = false, showTotal = false }: Props) {
    if (!active || payload === undefined || payload.length === 0) {
        return null;
    }

    const rows = payload.filter((entry) => !hideZero || Number(entry.value) !== 0);
    const total = payload.reduce((sum, entry) => sum + Number(entry.value ?? 0), 0);
    const heading = formatLabel(String(label ?? ''));

    return (
        <div className="dash-tooltip" dir="rtl">
            {heading !== '' && <div className="dash-tooltip__label">{heading}</div>}
            {showTotal && (
                <div className="dash-tooltip__total">
                    <strong>{formatValue(total)}</strong>
                    <span>{ar.dashboard_total}</span>
                </div>
            )}
            {rows.length > 0 && (
                <ul className="dash-tooltip__rows">
                    {rows.map((entry) => (
                        <li key={String(entry.dataKey ?? entry.name)} className="dash-tooltip__row">
                            <span className="dash-tooltip__key" style={{ background: entry.color }} aria-hidden="true" />
                            <strong>{formatValue(Number(entry.value ?? 0))}</strong>
                            <span className="dash-tooltip__name">{String(entry.name ?? '')}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export interface LegendItem {
    key: string;
    label: string;
    color: string;
}

/** An HTML legend: a swatch beside ink-coloured text, always present for two or more series. */
export function ChartLegend({ items }: { items: LegendItem[] }) {
    return (
        <ul className="dash-legend">
            {items.map((item) => (
                <li key={item.key} className="dash-legend__item">
                    <span className="dash-legend__swatch" style={{ background: item.color }} aria-hidden="true" />
                    {item.label}
                </li>
            ))}
        </ul>
    );
}
