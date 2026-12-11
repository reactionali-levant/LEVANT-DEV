import { useId, useState } from 'react';
import { isSelected, type BulkOperation, type Selection } from '../api/accountSelection';
import { ar } from '../i18n/ar';

type Props = {
    selection: Selection;
    /** The ids of the rows on screen now (may be none: a search with no match). */
    pageIds: readonly number[];
    max: number;
    operations: readonly BulkOperation[];
    operationLabel: Record<BulkOperation, string>;
    /** Said under the bar: the limit refused a change, or accounts are no longer available. */
    notice: string | null;
    onOperation: (operation: BulkOperation) => void;
    onRemove: (id: number) => void;
    onRemoveUnavailable: () => void;
    onClear: () => void;
    /** The list was opened: the page asks the server which chosen accounts are still there. */
    onReview: () => void;
};

/**
 * The selection, wherever its accounts were found.
 *
 * Above the results rather than inside the table card, because a selection is
 * kept across searches: the search that finds the sixteenth account may show
 * none of the first fifteen, or nothing at all, and the bar — the count, the
 * edits, the way to inspect and remove — must still be there.
 */
export function AccountSelectionBar({
    selection, pageIds, max, operations, operationLabel, notice,
    onOperation, onRemove, onRemoveUnavailable, onClear, onReview,
}: Props) {
    const [open, setOpen] = useState(false);
    const listId = useId();
    const total = selection.accounts.length;
    const here = pageIds.filter((id) => isSelected(selection, id)).length;
    const unavailable = new Set(selection.unavailable);
    const count = (n: number) => n.toLocaleString('ar');

    const summary = ar.accounts_selected_count.replace(':count', count(total))
        + (here < total ? ar.accounts_selected_here.replace(':count', count(here)) : '');

    return (
        <section className="accounts-bulkbar" role="toolbar" aria-label={summary}>
            <div className="accounts-bulkbar__row">
                <strong aria-live="polite">{summary}</strong>
                <span className="muted accounts-bulkbar__limit">
                    {(total >= max ? ar.accounts_selection_full : ar.accounts_selection_room).replace(':max', count(max))}
                </span>
                {operations.map((operation) => (
                    <button
                        key={operation}
                        type="button"
                        className="btn btn-sm btn-secondary"
                        // A selection holding a gone account is refused whole by the server; say it first.
                        disabled={selection.unavailable.length > 0}
                        onClick={() => onOperation(operation)}
                    >
                        {operationLabel[operation]}
                    </button>
                ))}
                <button
                    type="button"
                    className="btn btn-sm btn-ghost"
                    aria-expanded={open}
                    aria-controls={listId}
                    onClick={() => {
                        if (!open) onReview();
                        setOpen(!open);
                    }}
                >
                    {open ? ar.accounts_selection_hide : ar.accounts_selection_show.replace(':count', count(total))}
                </button>
                <button type="button" className="btn btn-sm btn-ghost" onClick={onClear}>
                    {ar.accounts_selection_clear_all.replace(':count', count(total))}
                </button>
            </div>

            {notice !== null && <p className="accounts-bulkbar__notice" role="status">{notice}</p>}

            {selection.unavailable.length > 0 && (
                <div className="alert alert-warn accounts-bulkbar__gone" role="alert">
                    <p>{ar.accounts_selection_unavailable.replace(':count', count(selection.unavailable.length))}</p>
                    <button type="button" className="btn btn-sm" onClick={onRemoveUnavailable}>
                        {ar.accounts_selection_remove_unavailable.replace(':count', count(selection.unavailable.length))}
                    </button>
                </div>
            )}

            {open && (
                <ul className="accounts-bulkbar__list" id={listId} aria-label={ar.accounts_selection_list}>
                    {selection.accounts.map((account) => (
                        <li key={account.id} className={unavailable.has(account.id) ? 'is-unavailable' : undefined}>
                            <bdi className="accounts-mono">{account.account_number}</bdi>
                            {account.account_name !== null && account.account_name !== '' && <span className="muted">{account.account_name}</span>}
                            {unavailable.has(account.id) && <span className="badge badge-warn">{ar.accounts_selection_unavailable_badge}</span>}
                            <button
                                type="button"
                                className="accounts-bulkbar__remove"
                                aria-label={ar.accounts_selection_remove.replace(':number', account.account_number)}
                                onClick={() => onRemove(account.id)}
                            >
                                ×
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
