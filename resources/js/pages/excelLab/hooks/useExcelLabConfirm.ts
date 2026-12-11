import { useRef, useState } from 'react';
import {
    confirmExcelLabJob,
    DiffPreview,
    excelLabErrorMessage,
    ExcelJob,
    extractConflictState,
    fetchExcelLabJob,
} from '../../../api/excelLab';
import { friendlyMessage, isAuthError } from '../../../api/client';

type Args = {
    job: ExcelJob | null;
    setJob: (j: ExcelJob | null) => void;
    setPreview: (p: DiffPreview | null) => void;
    setFinalizing: (f: boolean) => void;
    setSessionExpired: (s: boolean) => void;
    setError: (msg: string | null) => void;
    errorKey: string;
    clearErrorOnStart?: boolean;
};

export function useExcelLabConfirm({
    job, setJob, setPreview, setFinalizing, setSessionExpired, setError, errorKey, clearErrorOnStart,
}: Args): { confirm: () => Promise<void>; confirming: boolean } {
    const [confirming, setConfirming] = useState(false);
    const confirmInFlight = useRef(false);

    async function confirm() {
        if (job === null) return;
        if (confirmInFlight.current) return;
        confirmInFlight.current = true;
        if (clearErrorOnStart) setError(null);
        setConfirming(true);
        try {
            const updated = await confirmExcelLabJob(job.uuid);
            setFinalizing(true);
            setJob(updated);
            setPreview(null);
        } catch (e) {
            if (isAuthError(e)) { setSessionExpired(true); return; }
            const conflictState = extractConflictState(e);
            if (conflictState !== null && conflictState !== 'awaiting_confirm') {
                try {
                    const refreshed = await fetchExcelLabJob(job.uuid);
                    setJob(refreshed);
                    setPreview(null);
                    if (refreshed.state !== 'ready') {
                        setError(excelLabErrorMessage(e, errorKey));
                    }
                    return;
                } catch { /* fall through to error display */ }
            }
            setError(excelLabErrorMessage(e, friendlyMessage(e, errorKey)));
        } finally {
            confirmInFlight.current = false;
            setConfirming(false);
        }
    }

    return { confirm, confirming };
}
