import { ExcelJobState, translateJobState } from '../../../api/excelLab';

interface Props {
    state: ExcelJobState;
}

export default function JobStatePill({ state }: Props) {
    const cls = stateClass(state);
    return <span className={`badge ${cls}`}>{translateJobState(state)}</span>;
}

function stateClass(state: ExcelJobState): string {
    switch (state) {
        case 'ready':            return 'badge-ok';
        case 'failed':           return 'badge-error';
        case 'awaiting_confirm': return 'badge-warn';
        default:                 return 'badge-soft';
    }
}
