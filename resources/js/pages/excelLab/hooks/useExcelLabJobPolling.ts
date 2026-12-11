import { useEffect, useRef } from 'react';
import {
    DiffPreview,
    ExcelJob,
    fetchExcelLabJob,
    fetchExcelLabOutcomes,
    fetchExcelLabPreview,
    OutcomeBreakdown,
} from '../../../api/excelLab';
import { friendlyMessage, isAuthError } from '../../../api/client';

type Args = {
    job: ExcelJob | null;
    setJob: (j: ExcelJob | null) => void;
    preview: DiffPreview | null;
    setPreview: (p: DiffPreview | null) => void;
    outcomes: OutcomeBreakdown | null;
    setOutcomes: (o: OutcomeBreakdown | null) => void;
    finalizing: boolean;
    setFinalizing: (f: boolean) => void;
    sessionExpired: boolean;
    setSessionExpired: (s: boolean) => void;
    setError: (msg: string | null) => void;
    errorKeys: { jobState: string; previewLoad: string };
};

export function useExcelLabJobPolling({
    job, setJob, preview, setPreview, outcomes, setOutcomes,
    finalizing, setFinalizing, sessionExpired, setSessionExpired,
    setError, errorKeys,
}: Args): { stopPoll: () => void } {
    const pollRef = useRef<number | null>(null);

    function stopPoll() {
        if (pollRef.current !== null) {
            window.clearInterval(pollRef.current);
            pollRef.current = null;
        }
    }

    useEffect(() => () => stopPoll(), []);

    useEffect(() => {
        if (sessionExpired) { stopPoll(); return; }
        if (job === null) return;

        if (job.is_terminal) {
            stopPoll();
            if (finalizing) setFinalizing(false);
            if (job.state === 'ready' && outcomes === null) {
                fetchExcelLabOutcomes(job.uuid)
                    .then(setOutcomes)
                    .catch((e) => {
                        if (isAuthError(e)) { stopPoll(); setSessionExpired(true); }
                    });
            }
            return;
        }

        if (finalizing) {
            if (pollRef.current !== null) return;
            pollRef.current = window.setInterval(async () => {
                try {
                    setJob(await fetchExcelLabJob(job.uuid));
                } catch (e) {
                    if (isAuthError(e)) { stopPoll(); setSessionExpired(true); return; }
                    setError(friendlyMessage(e, errorKeys.jobState));
                }
            }, 1500);
            return;
        }

        if (job.state === 'awaiting_confirm') {
            stopPoll();
            if (preview === null) {
                fetchExcelLabPreview(job.uuid)
                    .then(setPreview)
                    .catch((e) => {
                        if (isAuthError(e)) { stopPoll(); setSessionExpired(true); return; }
                        setError(friendlyMessage(e, errorKeys.previewLoad));
                    });
            }
            return;
        }
        if (pollRef.current !== null) return;
        pollRef.current = window.setInterval(async () => {
            try {
                setJob(await fetchExcelLabJob(job.uuid));
            } catch (e) {
                if (isAuthError(e)) { stopPoll(); setSessionExpired(true); return; }
                setError(friendlyMessage(e, errorKeys.jobState));
            }
        }, 1500);
    }, [job, preview, outcomes, sessionExpired, finalizing]);

    return { stopPoll };
}
