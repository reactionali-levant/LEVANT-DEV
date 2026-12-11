import { useState } from 'react';
import {
    cancelExcelLabJob,
    DiffPreview,
    ExcelJob,
} from '../../../api/excelLab';
import { friendlyMessage, isAuthError } from '../../../api/client';

type Args = {
    job: ExcelJob | null;
    setJob: (j: ExcelJob | null) => void;
    setPreview: (p: DiffPreview | null) => void;
    setSessionExpired: (s: boolean) => void;
    setError: (msg: string | null) => void;
    errorKey: string;
    clearErrorOnStart?: boolean;
};

export function useExcelLabCancel({
    job, setJob, setPreview, setSessionExpired, setError, errorKey, clearErrorOnStart,
}: Args): { cancel: () => Promise<void>; cancelling: boolean } {
    const [cancelling, setCancelling] = useState(false);

    async function cancel() {
        if (job === null) return;
        if (clearErrorOnStart) setError(null);
        setCancelling(true);
        try {
            const updated = await cancelExcelLabJob(job.uuid);
            setJob(updated);
            setPreview(null);
        } catch (e) {
            if (isAuthError(e)) { setSessionExpired(true); return; }
            setError(friendlyMessage(e, errorKey));
        } finally {
            setCancelling(false);
        }
    }

    return { cancel, cancelling };
}
