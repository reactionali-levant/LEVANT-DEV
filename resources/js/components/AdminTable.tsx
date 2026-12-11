import { ReactNode } from 'react';

/**
 * The wrapper every admin table needs, so that forgetting it stops being
 * possible.
 *
 * The visual language already existed: `.admin-table-wrap` for the surface and
 * horizontal scroll, `.admin-table` for the header band, the row separators and
 * the cell rhythm. What did not exist was anywhere to put it, so ~30 pages
 * repeated the same two elements by hand — and three of them repeated it
 * wrongly, writing `<table className="table">` against a class that is defined
 * nowhere in the sheet. Those three rendered as raw browser tables: no header
 * band, no separators, no padding, no surface, and no scroll container, which
 * is exactly the "not a real admin table" the owner reported. They were the
 * Requests, Senders and Supervisors pages.
 *
 * So this is deliberately not a table framework. It renders a wrapper and a
 * `<table>` and nothing else — no columns, no sorting, no pagination, no
 * schema. Every page keeps writing its own `<thead>` and `<tbody>`, because
 * what those cells contain is domain knowledge and the only thing worth
 * centralising was the chrome around them.
 */
type Props = {
    children: ReactNode;
    /**
     * Drops the wrapper's own card chrome.
     *
     * For a table that already sits inside a `.card` beside its filters —
     * otherwise the border, radius and shadow paint a second panel inside the
     * first, which reads as a nested box rather than as one grouped control.
     */
    flush?: boolean;
    /** Extra classes for the `<table>` itself, for per-page column sizing. */
    className?: string;
    'aria-label'?: string;
};

export function AdminTable({ children, flush = false, className, ...rest }: Props) {
    return (
        <div className={`admin-table-wrap admin-table-wrap--scroll${flush ? ' admin-table-wrap--flush' : ''}`}>
            <table
                className={`admin-table${className === undefined ? '' : ` ${className}`}`}
                aria-label={rest['aria-label']}
            >
                {children}
            </table>
        </div>
    );
}
