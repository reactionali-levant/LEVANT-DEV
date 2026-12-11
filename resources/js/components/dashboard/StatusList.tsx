import type { Count } from '../../api/dashboardAnalyticsContract';
import { formatCount } from './format';

export interface StatusListItem {
    key: string;
    label: string;
    value: Count;
    /** Marks a row that needs somebody's attention when it is not zero. */
    alert?: boolean;
}

/**
 * A short labelled list of counts, each on a quiet track scaled to the largest.
 *
 * For the few-row answers that are not worth a chart but read badly as a raw
 * table — "what is waiting, and where". The number is always text; the track
 * is only a sense of proportion beside it.
 */
export function StatusList({ items }: { items: StatusListItem[] }) {
    const largest = Math.max(1, ...items.map((item) => item.value ?? 0));

    return (
        <ul className="dash-status-list">
            {items.map((item) => {
                const value = item.value ?? 0;
                const tone = item.alert === true && value > 0 ? ' is-alert' : '';

                return (
                    <li key={item.key} className={`dash-status-list__row${tone}`}>
                        <span className="dash-status-list__label">{item.label}</span>
                        <strong className="dash-status-list__value">{formatCount(item.value)}</strong>
                        <span className="dash-status-list__track" aria-hidden="true">
                            <span className="dash-status-list__fill" style={{ inlineSize: `${(value / largest) * 100}%` }} />
                        </span>
                    </li>
                );
            })}
        </ul>
    );
}
