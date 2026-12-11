import { useCallback, useEffect, useState } from 'react';
import { friendlyMessage } from '../../api/client';
import {
    addClassificationSupervisor,
    attachClassificationOperator,
    attachClassificationSender,
    detachClassificationOperator,
    detachClassificationSender,
    disableClassificationSupervisor,
    getClassificationIntakeOptions,
    setClassificationIntakeGroup,
    updateClassificationSupervisor,
    type ClassificationIntakeConfig,
    type IntakeOptions,
    type IntakeSupervisorRow,
} from '../../api/masterData';
import { Combobox } from '../Combobox';
import { Select } from '../Select';
import { ar } from '../../i18n/ar';
import { ActiveBadge } from './MasterDataShared';

type Props = {
    classificationId: number;
    isActive: boolean;
    config: ClassificationIntakeConfig;
    can: {
        group: boolean;
        senders: boolean;
        supervisors: boolean;
        operators: boolean;
    };
    onChanged: (next: ClassificationIntakeConfig) => void;
};

/**
 * The Telegram intake configuration a classification owns.
 *
 * This is the section that replaced the separate Intake Parties page: the group
 * requests route to, the senders allowed to file them, the supervisors who
 * approve them, and the internal operators who follow them up. Every control
 * here is the same operation the retired page offered, on the record that
 * actually owns it.
 *
 * Each capability is passed in separately because they are separate
 * responsibilities — the server decides, the component only renders. No
 * permission name is evaluated here.
 */
export function ClassificationIntakeSection({ classificationId, isActive, config, can, onChanged }: Props) {
    const [options, setOptions] = useState<IntakeOptions | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const anyCapability = can.group || can.senders || can.supervisors || can.operators;

    const loadOptions = useCallback(async () => {
        if (!anyCapability) return;
        try {
            setOptions(await getClassificationIntakeOptions(classificationId));
        } catch {
            setOptions(null);
        }
    }, [classificationId, anyCapability]);

    useEffect(() => { void loadOptions(); }, [loadOptions]);

    /**
     * Runs one mutation and hands the refreshed configuration up.
     *
     * Every endpoint answers with the whole config, so there is no local state
     * to reconcile and no chance of the screen disagreeing with the server.
     */
    const run = async (action: () => Promise<ClassificationIntakeConfig>, success: string) => {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            onChanged(await action());
            setNotice(success);
            void loadOptions();
        } catch (err) {
            const code = (err as { response?: { data?: { code?: string } } }).response?.data?.code;
            setError(code ? ((ar[`err_${code}` as keyof typeof ar] as string | undefined) ?? friendlyMessage(err, ar.generic_error)) : friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="card">
            <div className="accounts-pending__head">
                <div>
                    <h2>{ar.md_intake_section}</h2>
                    <p className="sub">{ar.md_intake_section_note}</p>
                </div>
                <span className={config.routing_ready ? 'chip' : 'chip md-chip-inactive'}>
                    {config.routing_ready ? ar.md_intake_routing_ready : ar.md_intake_routing_blocked}
                </span>
            </div>

            {!config.routing_ready && (
                <p className="desc">
                    {config.group === null ? ar.md_intake_routing_no_group : !isActive ? ar.md_intake_routing_inactive : ''}
                </p>
            )}

            {error && <div className="alert alert-error">{error}</div>}
            {notice && <div className="alert alert-success">{notice}</div>}

            <GroupBlock
                config={config}
                options={options}
                canManage={can.group}
                busy={busy}
                onSet={(groupId) => void run(
                    () => setClassificationIntakeGroup(classificationId, groupId),
                    ar.md_intake_group_changed,
                )}
            />

            <SendersBlock
                config={config}
                options={options}
                canManage={can.senders}
                busy={busy}
                onAttach={(senderId) => void run(
                    () => attachClassificationSender(classificationId, senderId),
                    ar.md_intake_sender_attached,
                )}
                onDetach={(senderId) => void run(
                    () => detachClassificationSender(classificationId, senderId),
                    ar.md_intake_sender_detached,
                )}
            />

            <SupervisorsBlock
                config={config}
                options={options}
                canManage={can.supervisors}
                busy={busy}
                onAdd={(payload) => void run(
                    () => addClassificationSupervisor(classificationId, payload),
                    ar.md_intake_supervisor_added,
                )}
                onUpdate={(id, payload) => void run(
                    () => updateClassificationSupervisor(classificationId, id, payload),
                    ar.md_intake_supervisor_updated,
                )}
                onDisable={(id) => void run(
                    () => disableClassificationSupervisor(classificationId, id),
                    ar.md_intake_supervisor_disabled,
                )}
            />

            <OperatorsBlock
                config={config}
                options={options}
                canManage={can.operators}
                busy={busy}
                onAttach={(operatorId) => void run(
                    () => attachClassificationOperator(classificationId, operatorId),
                    ar.md_intake_operator_attached,
                )}
                onDetach={(operatorId) => void run(
                    () => detachClassificationOperator(classificationId, operatorId),
                    ar.md_intake_operator_detached,
                )}
            />
        </section>
    );
}

// ---------------------------------------------------------------------------

function GroupBlock({ config, options, canManage, busy, onSet }: {
    config: ClassificationIntakeConfig;
    options: IntakeOptions | null;
    canManage: boolean;
    busy: boolean;
    onSet: (groupId: number | null) => void;
}) {
    const [picked, setPicked] = useState<number | ''>('');

    const group = config.group;
    const thread = (value: number | null, label: string) => (
        <span key={label} className="chip">{label}: {value === null ? ar.md_intake_group_general : value.toLocaleString('ar')}</span>
    );

    return (
        <div className="md-intake-block">
            <h3>{ar.md_intake_group}</h3>
            {group === null ? (
                <p className="desc">{ar.md_intake_group_none}</p>
            ) : (
                <div className="md-intake-group">
                    <strong>{group.name}</strong> <ActiveBadge isActive={group.is_active} />
                    <p className="muted">{ar.md_intake_group_chat_id}: {group.telegram_chat_id}</p>
                    <div className="chips">
                        {thread(group.thread_new_activation, ar.md_intake_thread_activation)}
                        {thread(group.thread_fault, ar.md_intake_thread_fault)}
                        {thread(group.thread_password_change, ar.md_intake_thread_password)}
                        {thread(group.thread_violations, ar.md_intake_thread_violations)}
                    </div>
                </div>
            )}

            {canManage && (
                <div className="md-intake-actions">
                    <Select
                        value={picked === '' ? '' : String(picked)}
                        disabled={busy}
                        placeholder={ar.md_intake_group_pick}
                        options={(options?.groups ?? []).map((option) => ({
                            value: String(option.id),
                            label: `${option.name} — ${option.telegram_chat_id}`,
                        }))}
                        onChange={(value) => setPicked(value === '' ? '' : Number(value))}
                    />
                    <button
                        type="button"
                        className="btn btn-sm"
                        disabled={busy || picked === ''}
                        onClick={() => { onSet(Number(picked)); setPicked(''); }}
                    >
                        {ar.md_intake_group}
                    </button>
                    {group !== null && (
                        <button type="button" className="btn btn-sm btn-danger-outline" disabled={busy} onClick={() => onSet(null)}>
                            {ar.md_intake_group_detach}
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

function SendersBlock({ config, options, canManage, busy, onAttach, onDetach }: {
    config: ClassificationIntakeConfig;
    options: IntakeOptions | null;
    canManage: boolean;
    busy: boolean;
    onAttach: (senderId: number) => void;
    onDetach: (senderId: number) => void;
}) {
    const [picked, setPicked] = useState<number | ''>('');

    const assigned = new Set(config.senders.map((sender) => sender.id));
    const assignable = (options?.senders ?? []).filter((sender) => !assigned.has(sender.id));

    return (
        <div className="md-intake-block">
            <h3>{ar.md_intake_senders}</h3>
            <p className="sub">{ar.md_intake_senders_note}</p>

            {config.senders.length === 0 ? (
                <p className="desc">{ar.md_intake_sender_none}</p>
            ) : (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.md_name}</th>
                                <th>{ar.md_intake_supervisor_tg}</th>
                                <th>{ar.md_status}</th>
                                {canManage && <th>{ar.accounts_actions}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {config.senders.map((sender) => (
                                <tr key={sender.id} className={sender.is_active ? undefined : 'is-archived'}>
                                    <td>{sender.label ?? '—'}</td>
                                    <td>{sender.telegram_id}</td>
                                    <td><ActiveBadge isActive={sender.is_active} /></td>
                                    {canManage && (
                                        <td>
                                            <button
                                                type="button"
                                                className="btn btn-sm btn-ghost"
                                                disabled={busy}
                                                onClick={() => {
                                                    if (window.confirm(ar.md_intake_sender_detach_confirm.replace(':name', sender.label ?? sender.telegram_id))) {
                                                        onDetach(sender.id);
                                                    }
                                                }}
                                            >
                                                {ar.md_intake_sender_detach}
                                            </button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {canManage && (
                assignable.length === 0 ? (
                    <p className="muted">{ar.md_intake_sender_no_options}</p>
                ) : (
                    <div className="md-intake-actions">
                        <Select
                            value={picked === '' ? '' : String(picked)}
                            disabled={busy}
                            placeholder={ar.md_intake_sender_pick}
                            options={assignable.map((sender) => ({
                                value: String(sender.id),
                                label: `${sender.label ?? '—'} — ${sender.telegram_id}`,
                            }))}
                            onChange={(value) => setPicked(value === '' ? '' : Number(value))}
                        />
                        <button
                            type="button"
                            className="btn btn-sm"
                            disabled={busy || picked === ''}
                            onClick={() => { onAttach(Number(picked)); setPicked(''); }}
                        >
                            {ar.md_intake_sender_add}
                        </button>
                    </div>
                )
            )}
        </div>
    );
}

/**
 * Supervisors are people the platform already knows.
 *
 * Adding one used to mean retyping a name and a Telegram id that are already
 * stored against a user account, which invented a second identity source for
 * one person: a mistyped chat id produced a supervisor the bot could never
 * match, and nothing connected the record to the account that signs in to
 * approve. The add path now selects the user and the server derives the rest.
 *
 * Editing still exposes the two fields, and deliberately: the estate carries
 * pre-selector records with no `user_id`, and correcting one of those is the
 * only way to repair it without creating a second row and detaching its
 * approval history.
 */
function SupervisorsBlock({ config, options, canManage, busy, onAdd, onUpdate, onDisable }: {
    config: ClassificationIntakeConfig;
    options: IntakeOptions | null;
    canManage: boolean;
    busy: boolean;
    onAdd: (payload: { user_id: number }) => void;
    onUpdate: (id: number, payload: { name?: string; telegram_id?: string }) => void;
    onDisable: (id: number) => void;
}) {
    const [name, setName] = useState('');
    const [telegramId, setTelegramId] = useState('');
    const [pickedUser, setPickedUser] = useState<number | null>(null);
    const [editing, setEditing] = useState<IntakeSupervisorRow | null>(null);

    // Identifying enough to tell two people with one name apart: the Telegram
    // id when the account has one, the email otherwise.
    const userOptions = (options?.assignable_users ?? []).map((user) => ({
        id: user.id,
        name: `${user.name} — ${user.telegram_chat_id ?? user.email}`,
    }));

    const submit = () => {
        if (editing === null) {
            if (pickedUser === null) return;
            onAdd({ user_id: pickedUser });
        } else {
            if (name.trim() === '' || telegramId.trim() === '') return;
            onUpdate(editing.id, { name: name.trim(), telegram_id: telegramId.trim() });
        }
        setName('');
        setTelegramId('');
        setPickedUser(null);
        setEditing(null);
    };

    return (
        <div className="md-intake-block">
            <h3>{ar.md_intake_supervisors}</h3>
            <p className="sub">{ar.md_intake_supervisors_note}</p>

            {config.supervisors.length === 0 ? (
                <p className="desc">{ar.md_intake_supervisor_none}</p>
            ) : (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.md_intake_supervisor_name}</th>
                                <th>{ar.md_intake_supervisor_tg}</th>
                                <th>{ar.md_status}</th>
                                {canManage && <th>{ar.accounts_actions}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {config.supervisors.map((supervisor) => (
                                <tr key={supervisor.id} className={supervisor.is_active ? undefined : 'is-archived'}>
                                    <td>{supervisor.name}</td>
                                    <td>{supervisor.telegram_id}</td>
                                    <td><ActiveBadge isActive={supervisor.is_active} /></td>
                                    {canManage && (
                                        <td>
                                            {/*
                                              * No manual editor for a linked
                                              * record: its name and chat id are
                                              * the user's, and the server
                                              * refuses to change them here.
                                              * Legacy rows keep it — their typed
                                              * pair is their only identity.
                                              */}
                                            {supervisor.is_user_backed !== true && (
                                                <button
                                                    type="button"
                                                    className="btn btn-sm btn-ghost"
                                                    disabled={busy}
                                                    onClick={() => {
                                                        setEditing(supervisor);
                                                        setName(supervisor.name);
                                                        setTelegramId(supervisor.telegram_id);
                                                    }}
                                                >
                                                    {ar.md_intake_supervisor_edit}
                                                </button>
                                            )}
                                            {supervisor.is_active && (
                                                <button
                                                    type="button"
                                                    className="btn btn-sm btn-danger-outline"
                                                    disabled={busy}
                                                    onClick={() => {
                                                        if (window.confirm(ar.md_intake_supervisor_disable_confirm.replace(':name', supervisor.name))) {
                                                            onDisable(supervisor.id);
                                                        }
                                                    }}
                                                >
                                                    {ar.md_intake_supervisor_disable}
                                                </button>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {canManage && editing === null && (
                <>
                    {userOptions.length === 0 ? (
                        <p className="muted">{ar.md_intake_supervisor_no_users}</p>
                    ) : (
                        <div className="md-intake-actions">
                            <Combobox
                                label={ar.md_intake_supervisor_user}
                                value={pickedUser}
                                options={userOptions}
                                disabled={busy}
                                placeholder={ar.md_intake_supervisor_user_pick}
                                onChange={setPickedUser}
                            />
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy || pickedUser === null}
                                onClick={submit}
                            >
                                {ar.md_intake_supervisor_add}
                            </button>
                        </div>
                    )}

                    {/*
                      * The people this list does NOT contain, and why. A role is
                      * one exclusive column, so this page cannot convert an
                      * employee without stripping their permissions — and
                      * saying "N others, invite them as supervisors" is the
                      * difference between a short list and a list that looks
                      * complete.
                      */}
                    {(options?.ineligible_user_count ?? 0) > 0 && (
                        <p className="desc">
                            {ar.md_intake_supervisor_ineligible
                                .replace(':count', String(options?.ineligible_user_count ?? 0))}
                        </p>
                    )}
                </>
            )}

            {canManage && editing !== null && (
                <div className="md-intake-actions">
                    <input
                        type="text"
                        value={name}
                        placeholder={ar.md_intake_supervisor_name}
                        disabled={busy}
                        onChange={(event) => setName(event.target.value)}
                    />
                    <input
                        type="text"
                        inputMode="numeric"
                        value={telegramId}
                        placeholder={ar.md_intake_supervisor_tg}
                        disabled={busy}
                        onChange={(event) => setTelegramId(event.target.value)}
                    />
                    <button
                        type="button"
                        className="btn btn-sm"
                        disabled={busy || name.trim() === '' || telegramId.trim() === ''}
                        onClick={submit}
                    >
                        {ar.md_intake_supervisor_edit}
                    </button>
                    <button
                        type="button"
                        className="btn btn-sm btn-ghost"
                        disabled={busy}
                        onClick={() => { setEditing(null); setName(''); setTelegramId(''); }}
                    >
                        {ar.cancel}
                    </button>
                </div>
            )}
        </div>
    );
}

function OperatorsBlock({ config, options, canManage, busy, onAttach, onDetach }: {
    config: ClassificationIntakeConfig;
    options: IntakeOptions | null;
    canManage: boolean;
    busy: boolean;
    onAttach: (operatorId: number) => void;
    onDetach: (operatorId: number) => void;
}) {
    const [picked, setPicked] = useState<number | ''>('');

    const assigned = new Set(config.operators.map((operator) => operator.id));
    const assignable = (options?.operators ?? []).filter((operator) => !assigned.has(operator.id));

    return (
        <div className="md-intake-block">
            <h3>{ar.md_intake_operators}</h3>
            <p className="sub">{ar.md_intake_operators_note}</p>

            {config.operators.length === 0 ? (
                <p className="desc">{ar.md_intake_operator_none}</p>
            ) : (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.md_name}</th>
                                <th>{ar.md_intake_supervisor_tg}</th>
                                <th>{ar.md_status}</th>
                                {canManage && <th>{ar.accounts_actions}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {config.operators.map((operator) => (
                                <tr key={operator.id} className={operator.is_active ? undefined : 'is-archived'}>
                                    <td>{operator.name ?? '—'}</td>
                                    <td>{operator.telegram_id}</td>
                                    <td><ActiveBadge isActive={operator.is_active} /></td>
                                    {canManage && (
                                        <td>
                                            <button
                                                type="button"
                                                className="btn btn-sm btn-ghost"
                                                disabled={busy}
                                                onClick={() => {
                                                    if (window.confirm(ar.md_intake_operator_remove_confirm.replace(':name', operator.name ?? operator.telegram_id))) {
                                                        onDetach(operator.id);
                                                    }
                                                }}
                                            >
                                                {ar.md_intake_operator_remove}
                                            </button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {/*
              * The empty case says so rather than removing the control.
              * Hiding it made "there is no operator left to attach" look
              * identical to "this screen cannot attach operators", and the only
              * way to tell them apart was to go and read the operators page.
              */}
            {canManage && assignable.length === 0 && (
                <p className="muted">{ar.md_intake_operator_no_options}</p>
            )}

            {canManage && assignable.length > 0 && (
                <div className="md-intake-actions">
                    <Select
                        value={picked === '' ? '' : String(picked)}
                        disabled={busy}
                        placeholder={ar.md_intake_operator_pick}
                        options={assignable.map((operator) => ({
                            value: String(operator.id),
                            label: `${operator.name ?? '—'} — ${operator.telegram_id}`,
                        }))}
                        onChange={(value) => setPicked(value === '' ? '' : Number(value))}
                    />
                    <button
                        type="button"
                        className="btn btn-sm"
                        disabled={busy || picked === ''}
                        onClick={() => { onAttach(Number(picked)); setPicked(''); }}
                    >
                        {ar.md_intake_operator_add}
                    </button>
                </div>
            )}
        </div>
    );
}
