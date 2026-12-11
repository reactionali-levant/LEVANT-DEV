import type { ReactNode } from 'react';
import { Icon, IconName } from './Icon';

/**
 * The screen with nothing on it.
 *
 * Every list in this application had the same empty state: one grey sentence,
 * centred, in an otherwise blank card. It is accurate and it answers the wrong
 * question. Nobody looking at an empty table wonders whether it is empty —
 * they can see that. What they cannot see is *which* empty this is:
 *
 *   - nothing has happened yet, and the screen is correct
 *   - a filter is excluding everything, and one click fixes it
 *   - their scope grant resolves to no rows, and no amount of clicking fixes it
 *
 * Those are three different situations with three different next actions, and
 * "لا توجد طلبات مطابقة" covers all of them equally badly. So the body line is
 * required rather than optional: a caller that has nothing to explain is
 * usually a caller that has not worked out which case it is in.
 *
 * No illustration. An illustration is a decoration that pushes the answer
 * further down a screen somebody opened to find something.
 */
type Props = {
    /** Names the state. Short — the body carries the explanation. */
    title: string;
    /** Why it is empty and what to do. One sentence. */
    body: string;
    icon?: IconName;
    /** The one thing to do about it, if there is one. */
    action?: ReactNode;
};

export function EmptyState({ title, body, icon = 'inbox', action }: Props) {
    return (
        <div className="empty-state">
            <span className="empty-state__mark"><Icon name={icon} size={22} /></span>
            <h3 className="empty-state__title">{title}</h3>
            <p className="empty-state__body">{body}</p>
            {action !== undefined && <div className="empty-state__actions">{action}</div>}
        </div>
    );
}
