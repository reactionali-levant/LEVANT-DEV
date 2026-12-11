import type { ReactNode } from 'react';
import { Icon } from '../Icon';

type Props = {
    title: string;
    description?: string;
    /**
     * Which time the section's numbers belong to: the selected period for event
     * counts, «الآن» for the estate as it is. One quiet chip per section, never
     * a date repeated in every card.
     */
    when?: { label: string; kind: 'period' | 'now' };
    children: ReactNode;
};

/** One titled band of the dashboard. Sections, not a wall of cards. */
export function AnalyticsSection({ title, description, when, children }: Props) {
    return (
        <section className="dash-section">
            <header className="dash-section__header">
                <div className="dash-section__titles">
                    <h2>{title}</h2>
                    {when !== undefined && (
                        <span className={`dash-when dash-when--${when.kind}`}>
                            <Icon name={when.kind === 'now' ? 'clock' : 'calendar'} size={13} />
                            {when.label}
                        </span>
                    )}
                </div>
                {description !== undefined && <p className="dash-section__desc">{description}</p>}
            </header>
            {children}
        </section>
    );
}
