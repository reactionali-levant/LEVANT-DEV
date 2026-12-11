import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    completeActivationDataEntry,
    copyTextFor,
    fetchActivationDataEntry,
    operationBadgeClass,
    operationLabel,
    planChangeLine,
    planChangeSourceLine,
    supersededLine,
    type ActivationDataEntryStatus,
    type ActivationDataEntryTask,
} from '../api/activationDataEntry';
import { errorStatus, friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

/**
 * «استكمال بيانات التفعيل» — what still needs the provider's details entered.
 *
 * A list, a copy button and «مكتمل». The entering itself still happens in the
 * provider's own page and comes back as a structured Telegram message, so there
 * is no form here: a second way to enter the block would be a second parser to
 * keep in step with the first.
 *
 * «مكتمل» is not that form. It carries no provider data and writes none — it
 * closes the work item, which is what the «مكتملة» tab was already showing and
 * what nothing on this page could reach. An item finished any other way used to
 * sit in «قيد الانتظار» for good.
 *
 * Outstanding work by default: somebody opening this is here to do the next
 * item, not to browse what is finished.
 *
 * The page shows the classification, entity and place by name. That is the
 * deliberate asymmetry the whole feature rests on — this is our own server
 * behind a session and a second factor, and the Telegram side of the same
 * workflow sends a number and nothing else.
 */
export function ActivationDataEntryPage() {
    const [tasks, setTasks] = useState<ActivationDataEntryTask[] | null>(null);
    const [status, setStatus] = useState<ActivationDataEntryStatus>('pending');
    const [denied, setDenied] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [copied, setCopied] = useState<number | null>(null);
    const [completing, setCompleting] = useState<number | null>(null);
    const navigate = useNavigate();

    const load = useCallback(async (next: ActivationDataEntryStatus) => {
        setError(null);
        try {
            const page = await fetchActivationDataEntry(next);
            setTasks(page.tasks);
            setDenied(false);
        } catch (err) {
            if (errorStatus(err) === 403) {
                setDenied(true);
                setTasks(null);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        }
    }, []);

    useEffect(() => { void load(status); }, [load, status]);

    /**
     * «مكتمل» — close the item, then reload the list from the server.
     *
     * Reloaded rather than spliced: removing the row here would show the
     * client's own idea of what the server now holds, and «مكتملة» would be
     * built from the same guess. One request decides, and both tabs read the
     * result of it.
     *
     * `completing` is the whole double-submit guard. It disables the button that
     * was pressed and refuses a second call while one is in flight, and the
     * server is idempotent besides — a click that gets through anyway changes
     * nothing twice.
     *
     * Confirmed first, because this cannot be undone: there is no reopen action,
     * and a provider block arriving afterwards is answered `already_completed`
     * and writes nothing. So the confirmation names that consequence rather than
     * asking "are you sure" about a step whose cost the reader cannot see.
     * `window.confirm` is the pattern the rest of this application uses for an
     * irreversible row action.
     */
    const complete = useCallback(async (taskId: number) => {
        if (completing !== null) {
            return;
        }
        if (!window.confirm(ar.data_entry_complete_confirm)) {
            return;
        }
        setCompleting(taskId);
        setError(null);
        try {
            await completeActivationDataEntry(taskId);
            await load(status);
        } catch (err) {
            if (isFresh2faError(err)) {
                navigate('/two-factor', {
                    replace: true,
                    state: { from: { pathname: '/activation-data-entry' } },
                });

                return;
            }
            // No branch on the status: `friendlyMessage` already turns
            // `activation_data_entry_task_not_found` into its own sentence, and
            // a second mapping here would be a second place to update.
            setError(friendlyMessage(err, ar.data_entry_complete_failed));
        } finally {
            setCompleting(null);
        }
    }, [completing, load, navigate, status]);

    if (denied) {
        return (
            <AppShell>
                <div className="page-header"><h1>{ar.data_entry_title}</h1></div>
                <div className="gold-rule" />
                <section className="card accounts-state">
                    <h2>{ar.md_forbidden}</h2>
                    <p className="desc">{ar.data_entry_forbidden_note}</p>
                </section>
            </AppShell>
        );
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.data_entry_title}</h1>
                    <p className="sub">{ar.data_entry_intro}</p>
                </div>
                <div className="row-actions">
                    {/* Two states, so a segmented pair rather than a dropdown:
                        a picker with two options costs a click to discover
                        what a pair of buttons says outright. */}
                    {(['pending', 'completed'] as const).map((value) => (
                        <button
                            key={value}
                            type="button"
                            className={status === value ? 'btn btn-sm btn-primary' : 'btn btn-sm'}
                            onClick={() => setStatus(value)}
                        >
                            {value === 'pending' ? ar.data_entry_pending : ar.data_entry_completed}
                        </button>
                    ))}
                </div>
            </div>
            <div className="gold-rule" />

            {error && <div className="alert alert-error">{error}</div>}

            {tasks === null ? (
                <section className="card accounts-state">{ar.loading}</section>
            ) : tasks.length === 0 ? (
                <section className="card accounts-state">
                    <p className="desc">
                        {status === 'pending' ? ar.data_entry_none_pending : ar.data_entry_none_completed}
                    </p>
                </section>
            ) : (
                <section className="card">
                    <div className="admin-table-wrap admin-table-wrap--scroll">
                        <table className="admin-table">
                            <thead>
                                <tr>
                                    <th>{ar.data_entry_operation}</th>
                                    <th>{ar.accounts_account_number}</th>
                                    <th>{ar.accounts_classification}</th>
                                    <th>{ar.accounts_entity}</th>
                                    <th>{ar.accounts_distribution_place}</th>
                                    <th>{ar.data_entry_activated_at}</th>
                                    <th>{ar.accounts_actions}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tasks.map((task) => (
                                    <tr key={task.id}>
                                        <td>
                                            {/* The operation, badged. Stop and
                                                temporary stop share the warning
                                                family because their effect on
                                                the account is identical; the
                                                label is what tells them apart. */}
                                            <span className={operationBadgeClass(task.operation)}>
                                                {operationLabel(task.operation)}
                                            </span>
                                            {/* The recorded move and whether it came from
                                                provider verification or manual completion. */}
                                            {planChangeLine(task) !== null && (
                                                <div className="sub">{planChangeLine(task)}</div>
                                            )}
                                            {planChangeSourceLine(task) !== null && (
                                                <div className="sub">{planChangeSourceLine(task)}</div>
                                            )}
                                        </td>
                                        <td>
                                            {/* Left-to-right inside the RTL page, the
                                                same treatment every identifier gets. */}
                                            <bdi className="accounts-mono">{task.account.number}</bdi>
                                        </td>
                                        <td>{task.account.classification || '—'}</td>
                                        <td>{task.account.entity || '—'}</td>
                                        <td>{task.account.distribution_place || '—'}</td>
                                        <td className="accounts-col--date">
                                            {task.account.activated_at?.slice(0, 10) ?? '—'}
                                        </td>
                                        <td>
                                            <span className="row-actions">
                                                <button
                                                    type="button"
                                                    className="btn btn-sm"
                                                    onClick={() => {
                                                        void navigator.clipboard?.writeText(copyTextFor(task));
                                                        setCopied(task.id);
                                                    }}
                                                >
                                                    {copied === task.id ? ar.data_entry_copied : ar.data_entry_copy}
                                                </button>
                                                {/* Only on outstanding work. A
                                                    completed row has nothing to
                                                    complete, and offering it
                                                    would suggest there is a way
                                                    to reopen one — there is
                                                    deliberately none. */}
                                                {task.status === 'pending' && (
                                                    <button
                                                        type="button"
                                                        className="btn btn-sm btn-primary"
                                                        disabled={completing !== null}
                                                        onClick={() => { void complete(task.id); }}
                                                    >
                                                        {completing === task.id
                                                            ? ar.data_entry_completing
                                                            : ar.data_entry_complete}
                                                    </button>
                                                )}
                                                {task.completed_by !== null && (
                                                    <span className="muted">{task.completed_by}</span>
                                                )}
                                                {/* Out of the queue without being entered:
                                                    a newer Starlink reading made it stale. */}
                                                {supersededLine(task) !== null && (
                                                    <span className="badge badge-soft" title={task.superseded?.sync_operation_id ?? undefined}>
                                                        {supersededLine(task)}
                                                    </span>
                                                )}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
        </AppShell>
    );
}
