import { useEffect, useState } from 'react';
import { ExcelJobState } from '../../../api/excelLab';
import { ar } from '../../../i18n/ar';

interface Props {
    state: ExcelJobState;
}

/**
 * Surfaces a small calm hint when a job has been in the `queued` state
 * for an unusually long time. Production runs the worker synchronously
 * today, so any visible "queued" wait beyond a few seconds usually means
 * the queue worker is not running — NOT an auth failure. Keeping this
 * separate from the session-expired banner avoids the two confusing
 * each other.
 */
export default function QueueStuckHint({ state }: Props) {
    const [secondsInQueued, setSecondsInQueued] = useState(0);

    useEffect(() => {
        if (state !== 'queued') {
            setSecondsInQueued(0);
            return;
        }
        const startedAt = Date.now();
        const id = window.setInterval(() => {
            setSecondsInQueued(Math.floor((Date.now() - startedAt) / 1000));
        }, 1000);
        return () => window.clearInterval(id);
    }, [state]);

    if (state !== 'queued' || secondsInQueued < 20) return null;

    return (
        <p className="msg-warn">{ar.excel_queue_stuck_hint(secondsInQueued)}</p>
    );
}
