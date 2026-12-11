import { useState, type ReactNode } from 'react';
import { Icon } from '../Icon';
import { ar } from '../../i18n/ar';
import { ChartLegend, type LegendItem } from './ChartTooltip';

export interface ChartTable {
    columns: string[];
    rows: string[][];
}

/**
 * The minimum height of a card's drawing area.
 *
 * A minimum, not a size: every card in a grid row is stretched to the row's
 * height and its drawing area takes whatever that leaves, so two cards side by
 * side always end level — the chart, the table view and the empty state all
 * fill the same box.
 */
export type ChartSize = 'sm' | 'md' | 'lg';

type Props = {
    title: string;
    description?: string;
    /** The same values as a table — every chart has one, so no value is reachable only by hovering. */
    table?: ChartTable;
    /** When true the plot is replaced by a sentence saying why it is empty. */
    empty?: boolean;
    emptyText?: string;
    /** Two or more series get a legend, drawn in the card's footer so every chart above it starts level. */
    legend?: LegendItem[];
    size?: ChartSize;
    className?: string;
    children: ReactNode;
};

/**
 * One dashboard card: a header of fixed rhythm, a drawing area that fills the
 * card, and a footer for the legend.
 *
 * The table twin is not an export nicety: three of the series colours sit under
 * 3:1 contrast on a white card, and a reader who cannot tell two of them apart
 * still needs every number. It is also what a screen reader reads. It takes the
 * chart's place in the same box, so switching never changes the card's height.
 */
export function ChartCard({ title, description, table, empty = false, emptyText, legend, size = 'md', className = '', children }: Props) {
    const [asTable, setAsTable] = useState(false);
    const showToggle = !empty && table !== undefined;

    return (
        <section className={`card dash-chart dash-chart--${size} ${className}`.trim()}>
            <header className="dash-chart__head">
                <div className="dash-chart__heading">
                    <h3 className="dash-chart__title">{title}</h3>
                    {description !== undefined && <p className="dash-chart__desc">{description}</p>}
                </div>
                {showToggle && (
                    <button
                        type="button"
                        className="dash-chart__toggle"
                        aria-pressed={asTable}
                        onClick={() => setAsTable((current) => !current)}
                    >
                        <Icon name={asTable ? 'chart' : 'sheet'} size={15} />
                        <span>{asTable ? ar.dashboard_show_chart : ar.dashboard_show_table}</span>
                    </button>
                )}
            </header>
            <div className="dash-chart__plot">
                {empty
                    ? (
                        <div className="dash-chart__empty">
                            <Icon name="chart" size={20} />
                            <span>{emptyText ?? ar.dashboard_no_rows}</span>
                        </div>
                    )
                    : asTable && table !== undefined
                        ? <div className="dash-chart__fill dash-chart__scroll"><DataTable table={table} /></div>
                        : <div className="dash-chart__fill">{children}</div>}
            </div>
            {legend !== undefined && legend.length > 1 && !empty && !asTable && (
                <footer className="dash-chart__foot"><ChartLegend items={legend} /></footer>
            )}
        </section>
    );
}

/** A card that is not a chart — a list, a set of figures — on the same rhythm. */
export function PanelCard({ title, description, children, className = '' }: { title: string; description?: string; children: ReactNode; className?: string }) {
    return (
        <section className={`card dash-chart dash-panel ${className}`.trim()}>
            <header className="dash-chart__head">
                <div className="dash-chart__heading">
                    <h3 className="dash-chart__title">{title}</h3>
                    {description !== undefined && <p className="dash-chart__desc">{description}</p>}
                </div>
            </header>
            <div className="dash-panel__body">{children}</div>
        </section>
    );
}

export function DataTable({ table }: { table: ChartTable }) {
    return (
        <div className="dash-table-wrap">
            <table className="dash-table">
                <thead>
                    <tr>{table.columns.map((column) => <th key={column} scope="col">{column}</th>)}</tr>
                </thead>
                <tbody>
                    {table.rows.map((row, index) => (
                        <tr key={index}>
                            {row.map((cell, cellIndex) => cellIndex === 0
                                ? <th key={cellIndex} scope="row">{cell}</th>
                                : <td key={cellIndex}>{cell}</td>)}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
