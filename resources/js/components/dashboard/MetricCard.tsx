import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { ar } from '../../i18n/ar';
import { HintBubble } from './HintBubble';

type Props = {
    label: string;
    value: string;
    /** What the number means, where it could be misread. Shown on hover, keyboard focus and tap. */
    hint?: string;
    /** A second line under the value — «4 أجهزة مختلفة». */
    sub?: string;
    tone?: 'ok' | 'error';
    /**
     * The page where the rows behind this number live. Only for a figure with
     * a clear row set: a link must open exactly the rows it counts.
     */
    href?: string;
};

/**
 * One figure in a `.stats-grid` instrument row.
 *
 * The explanation is a real element described by the button, not a `title`
 * attribute: a title never appears on keyboard focus or on a touch screen, and
 * these explanations are the difference between "stopped now" and "stops this
 * month". It is portalled (`HintBubble`) so the grid's `overflow: hidden` can
 * no longer cut it off.
 *
 * A linked figure's accessible name is the whole sentence — label, value and
 * what the link does — because «5 عمليات» alone says nothing about where it
 * leads.
 */
export function MetricCard({ label, value, hint, sub, tone, href }: Props) {
    const valueClass = `stat__value${tone === 'ok' ? ' stat__value--ok' : tone === 'error' ? ' stat__value--error' : ''}`;

    return (
        <div className="stat dash-metric">
            <div className="dash-metric__head">
                <p className="stat__label">{label}</p>
                {hint !== undefined && <HintBubble text={hint} label={ar.dashboard_about} />}
            </div>
            {href !== undefined
                ? (
                    <Link
                        to={href}
                        className={`${valueClass} dash-metric__link`}
                        aria-label={ar.dashboard_open_rows(label, value, sub)}
                    >
                        {value}
                    </Link>
                )
                : <div className={valueClass}>{value}</div>}
            {sub !== undefined && <p className="dash-metric__sub">{sub}</p>}
        </div>
    );
}

/**
 * A row of figures. `inset` is the same grid drawn inside a card — hairline
 * dividers, no second border and shadow — so a card of figures does not read
 * as a card inside a card.
 */
export function MetricRow({ children, inset = false }: { children: ReactNode; inset?: boolean }) {
    return <div className={`stats-grid dash-metrics${inset ? ' dash-metrics--inset' : ''}`}>{children}</div>;
}
