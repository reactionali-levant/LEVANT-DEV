import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    approvalNoticeKey,
    approveRequest,
    completeActivation,
    failActivation,
    fetchRequestCenter,
    handOffToSupplier,
    rejectRequest,
    claimRequest,
    updateAssignedRequest,
    rowActions,
    rowCan,
    rowActivationHold,
    rowPendingConversion,
    rowPlanChange,
    rowTechnicalAccount,
    rowRejectionReason,
    rowRevision,
    rowSelectsPackage,
    rowSupplierHandoffs,
    activeSupplierHandoff,
    withdrawSupplierHandoff,
    type ActivationHold,
    type PendingConversion,
    type PlanChangePair,
    type TechnicalAccount,
    type RequestAction,
    type RequestCenterFilters,
    type RequestCenterPayload,
    type RequestRow,
} from '../api/requestCenter';
import { activationResultMessage } from '../api/activationPackage';
import { bookNumberDisplay } from '../api/bookNumber';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { commitActivationPackage } from '../api/senderWorkspace';
import { ActivationPackagePicker } from '../components/ActivationPackagePicker';
import { AdminTable } from '../components/AdminTable';
import { AppShell } from '../components/AppShell';
import { EmptyState } from '../components/EmptyState';
import { Select } from '../components/Select';
import { SupplierHandoffModal, SupplierHandoffNote, WithdrawHandoffModal } from '../components/SupplierHandoff';
import { SupplierTasksPanel } from '../components/SupplierTasksPanel';
import { ar } from '../i18n/ar';

const t = ar as unknown as Record<string, string>;

/** A reason the page must collect before it may act. */
type ReasonPrompt = { row: RequestRow; kind: 'reject' | 'fail' } | null;

/**
 * A package the page must collect before it may approve a New Activation —
 * somebody else's (`own: false`, the Supervisor's approval) or the actor's own
 * (`own: true`, their trusted commit). Never chosen for them.
 */
type PackagePrompt = { row: RequestRow; own: boolean } | null;

/**
 * `الطلبات` — one page, four ways of being involved in a request.
 *
 * The mode, the tabs, the filters, the columns and every button come from the
 * server. Nothing here reads a role, and nothing infers an action from a status
 * string: a row is actionable because the server said so, and the server says
 * so per row.
 *
 * When an action comes back as already handled the list reloads, because what
 * is on screen is no longer true — somebody decided it in Telegram while this
 * page was open, which is the normal case rather than the exceptional one.
 */
export function RequestCenterPage() {
    const [data, setData] = useState<RequestCenterPayload | null>(null);
    const [filters, setFilters] = useState<RequestCenterFilters>({});
    const [error, setError] = useState<string | null>(null);
    const [denied, setDenied] = useState(false);
    const [busy, setBusy] = useState(false);
    const [prompt, setPrompt] = useState<ReasonPrompt>(null);
    const [packagePrompt, setPackagePrompt] = useState<PackagePrompt>(null);
    // The Operator's «إحالة للمورد», asked before anything is sent.
    const [handoffRow, setHandoffRow] = useState<RequestRow | null>(null);
    // «إلغاء الإحالة للمورد», confirmed before anything is sent.
    const [withdrawRow, setWithdrawRow] = useState<RequestRow | null>(null);
    const [reason, setReason] = useState('');
    // What an activation approval answered, worded — success, or a refusal
    // after which nothing changed and the request can be approved again.
    const [notice, setNotice] = useState<{ text: string; ok: boolean } | null>(null);

    const navigate = useNavigate();

    const handleError = useCallback((err: unknown) => {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/requests' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }, [navigate]);

    const load = useCallback(async (next: RequestCenterFilters) => {
        setError(null);
        try {
            setData(await fetchRequestCenter(next));
            setDenied(false);
        } catch (err) {
            // A person with no part in requests gets a plain explanation
            // rather than an empty table they will report as a bug.
            const status = (err as { response?: { status?: number } })?.response?.status;
            if (status === 403) {
                setDenied(true);
                setData(null);
                return;
            }
            handleError(err);
        }
    }, [handleError]);

    useEffect(() => {
        void load(filters);
    }, [filters, load]);

    async function act(work: () => Promise<unknown>) {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const outcome = await work();
            const decided = outcome as { result?: unknown; request?: { type?: unknown } | null } | null | undefined;
            const result = decided?.result;
            const generic = approvalNoticeKey(typeof result === 'string' ? result : null, typeof decided?.request?.type === 'string' ? decided.request.type : null);
            const text = generic !== null ? ar[generic] : typeof result === 'string' ? activationResultMessage(result) : null;
            setNotice(text === null ? null : { text, ok: result === 'approved' || result === 'conversion_rejected' });
            setPrompt(null);
            setPackagePrompt(null);
            setHandoffRow(null);
            setWithdrawRow(null);
            setReason('');
            await load(filters);
        } catch (err) {
            // Reload either way: a refusal usually means the row moved.
            void load(filters);
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    if (denied) {
        return (
            <AppShell>
                <div className="page-header"><h1>{ar.request_center_title}</h1></div>
                <div className="gold-rule"></div>
                <p className="empty">{ar.request_center_no_view}</p>
            </AppShell>
        );
    }

    const mode = data?.mode ?? null;

    return (
        <AppShell>
            {/*
              * One page title, whatever the view.
              *
              * The heading used to be the active view's own title, so choosing
              * "مركز الطلبات" replaced «الطلبات المسندة إليّ» at the top of the
              * screen — and a page whose title changes is a page you have left.
              * There is one route and one component here; the view is a view,
              * and it names itself in the switcher below and in the subtitle.
              */}
            <div className="page-header">
                <div>
                    <h1>{ar.request_center_title}</h1>
                    <p className="sub">
                        {data?.title === undefined ? ar.request_center_intro : (t[data.title] ?? ar.request_center_intro)}
                    </p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {data && data.views.length > 1 && (
                <div
                    className="segmented"
                    role="tablist"
                    aria-label={ar.request_center_title}
                    style={{ marginBottom: '.75rem' }}
                >
                    {data.views.map((view) => (
                        <button
                            key={view.key}
                            type="button"
                            role="tab"
                            aria-selected={view.key === mode}
                            className={`segmented__item${view.key === mode ? ' is-active' : ''}`}
                            disabled={busy}
                            /*
                             * Filters reset with the view, deliberately. Each
                             * view declares its own filter set from the server,
                             * and carrying a status from one into another would
                             * silently hide rows the new view does define.
                             */
                            onClick={() => setFilters({ view: view.key })}
                        >
                            {t[view.label] ?? view.label}
                        </button>
                    ))}
                </div>
            )}

            {data?.notice && (
                <div className="alert alert-error">{t['request_center_notice_' + data.notice] ?? data.notice}</div>
            )}
            {error && <div className="alert alert-error">{error}</div>}
            {notice && <div className={`alert ${notice.ok ? 'alert-success' : 'alert-warn'}`}>{notice.text}</div>}

            <section className="card">
                <div style={{ display: 'flex', gap: '.5rem', marginBottom: '.75rem', flexWrap: 'wrap' }}>
                    {Object.entries(data?.filters ?? {}).map(([field, choices]) => (
                        <Select
                            key={field}
                            className="rc-filter"
                            value={(filters as Record<string, unknown>)[field] as string ?? ''}
                            disabled={busy}
                            placeholder={t['request_center_filter_' + field] ?? field}
                            options={choices.map((choice) => ({
                                value: choice,
                                label: t['request_center_value_' + choice] ?? choice,
                            }))}
                            onChange={(next) => setFilters({
                                ...filters,
                                [field]: next || undefined,
                                page: 1,
                            })}
                        />
                    ))}
                    <button type="button" className="btn btn-sm" disabled={busy} onClick={() => void load(filters)}>
                        {ar.request_center_refresh}
                    </button>
                </div>

                {data === null && <p className="empty">{ar.loading}</p>}
                {data !== null && data.items.length === 0 && (
                    /*
                     * Two sentences instead of one, because "لا توجد طلبات
                     * مطابقة" alone cannot tell an operator whether nothing has
                     * been filed yet or their own filters are hiding it — and
                     * those have opposite next actions. The word "مطابقة" was
                     * already admitting a filter was involved; this says so.
                     */
                    <EmptyState
                        icon="inbox"
                        title={ar.empty_requests_title}
                        body={ar.empty_requests_body}
                    />
                )}

                {data !== null && data.items.length > 0 && (
                    <AdminTable flush aria-label={ar.request_center_title}>
                        <thead>
                            <tr>
                                <th>{ar.request_center_col_reference}</th>
                                <th>{ar.request_center_col_type}</th>
                                <th>{ar.request_center_col_detail}</th>
                                <th>{ar.request_center_col_status}</th>
                                <th>{ar.request_center_col_requested}</th>
                                <th>{ar.senders_col_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {data.items.map((row) => (
                                <tr key={row.job_id ?? row.id}>
                                    <td>{row.reference ?? `#${row.job_id ?? row.id}`}</td>
                                    <td>
                                        {t['approvals_command_' + row.type] ?? row.type}
                                        <PlanChangeNote change={rowPlanChange(row)} />
                                        <TechnicalAccountNote account={rowTechnicalAccount(row)} />
                                        <ConversionNote conversion={rowPendingConversion(row)} />
                                        <HoldNote hold={rowActivationHold(row)} />
                                        <BookNumberNote display={bookNumberDisplay(row.book_number)} />
                                        <CommercialPlanNote selection={row.commercial_selection} />
                                        <SupplierHandoffNote handoffs={rowSupplierHandoffs(row)} />
                                    </td>
                                    {/* The identifier is the one cell that can run long
                                        and must not wrap the row into two lines. */}
                                    <td dir="ltr" className="is-text">
                                        {String(row.identifier_value ?? row.customer_name ?? '—')}
                                    </td>
                                    <td>
                                        <StatusBadge row={row} />
                                        <RejectionNote reason={rowRejectionReason(row)} />
                                    </td>
                                    <td>{String(row.requested_at ?? '').slice(0, 10) || '—'}</td>
                                    <td>
                                        <RowActions
                                            row={row}
                                            busy={busy}
                                            onApprove={() => {
                                                if (row.id === null || rowRevision(row) === null) return;
                                                // Approving a New Activation IS choosing its package.
                                                if (rowSelectsPackage(row)) {
                                                    setPackagePrompt({ row, own: false });
                                                    return;
                                                }
                                                void act(() => approveRequest(row.id as number, rowRevision(row) as number));
                                            }}
                                            onChooseOwnPackage={() => setPackagePrompt({ row, own: true })}
                                            onReject={() => { setPrompt({ row, kind: 'reject' }); setReason(''); }}
                                            onComplete={() => row.job_id !== null && void act(() => completeActivation(row.job_id as number))}
                                            onFail={() => { setPrompt({ row, kind: 'fail' }); setReason(''); }}
                                            onStatus={(status) => row.id !== null && void act(() => updateAssignedRequest(row.id as number, { status }))}
                                            onHandOff={() => setHandoffRow(row)}
                                            onWithdrawHandoff={() => setWithdrawRow(row)}
                                            onClaim={() => row.id !== null && void act(() => claimRequest(row.id as number))}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </AdminTable>
                )}

                {data !== null && data.meta.last_page > 1 && (
                    <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem' }}>
                        <button
                            type="button" className="btn btn-sm"
                            disabled={busy || data.meta.page <= 1}
                            onClick={() => setFilters({ ...filters, page: data.meta.page - 1 })}
                        >
                            {ar.request_center_prev}
                        </button>
                        <span className="muted">{data.meta.page} / {data.meta.last_page}</span>
                        <button
                            type="button" className="btn btn-sm"
                            disabled={busy || data.meta.page >= data.meta.last_page}
                            onClick={() => setFilters({ ...filters, page: data.meta.page + 1 })}
                        >
                            {ar.request_center_next}
                        </button>
                    </div>
                )}
            </section>

            {/* The Operator's «طلبات المورد»: work on an account, not a request. */}
            {mode === 'assigned' && (
                <SupplierTasksPanel
                    onFresh2faRequired={() => navigate('/two-factor', { replace: true, state: { from: { pathname: '/requests' } } })}
                />
            )}

            {packagePrompt && (
                <div className="modal-backdrop" role="dialog" aria-modal="true">
                    <div className="card modal-card">
                        <h2 className="card-title">{ar.activation_package_title}</h2>
                        <ActivationPackagePicker
                            prompt={rowHasCommercialSelection(packagePrompt.row)
                                ? ar.activation_package_commercial_prompt
                                : packagePrompt.own ? ar.activation_package_own_prompt : ar.activation_package_prompt}
                            busy={busy}
                            packages={rowHasCommercialSelection(packagePrompt.row) ? ['commercial'] : undefined}
                            onChoose={(activationPackage) => {
                                const id = packagePrompt.row.id;
                                const revision = rowRevision(packagePrompt.row);
                                if (id === null || revision === null) return;
                                void act(() => packagePrompt.own
                                    ? commitActivationPackage(id, revision, activationPackage)
                                    : approveRequest(id, revision, activationPackage));
                            }}
                            // Cancel touches nothing: no request, no write.
                            onCancel={() => setPackagePrompt(null)}
                        />
                    </div>
                </div>
            )}

            {handoffRow && (
                <SupplierHandoffModal
                    busy={busy}
                    onCancel={() => setHandoffRow(null)}
                    onSubmit={(reasonCode, reasonText) => {
                        const revision = rowRevision(handoffRow);
                        if (handoffRow.id === null || revision === null) return;
                        void act(() => handOffToSupplier(handoffRow.id as number, {
                            reason: reasonCode,
                            reason_text: reasonCode === 'other' ? reasonText : undefined,
                            revision,
                        }));
                    }}
                />
            )}

            {withdrawRow && (
                <WithdrawHandoffModal
                    busy={busy}
                    // Cancel touches nothing: no request, no write.
                    onCancel={() => setWithdrawRow(null)}
                    onConfirm={() => {
                        const handoff = activeSupplierHandoff(withdrawRow);
                        const revision = rowRevision(withdrawRow);
                        if (withdrawRow.id === null || handoff === null || revision === null) return;
                        void act(() => withdrawSupplierHandoff(withdrawRow.id as number, { handoff_id: handoff.id, revision }));
                    }}
                />
            )}

            {prompt && (
                <ReasonModal
                    kind={prompt.kind}
                    conversion={prompt.kind === 'reject' && rowPendingConversion(prompt.row) !== null}
                    reason={reason}
                    busy={busy}
                    onReason={setReason}
                    // Cancel closes the dialog and touches nothing: no request,
                    // no write, no state moved.
                    onCancel={() => { setPrompt(null); setReason(''); }}
                    onSubmit={() => {
                        const trimmed = reason.trim();
                        if (trimmed.length < 3) return;
                        const revision = rowRevision(prompt.row);
                        if (prompt.kind === 'reject' && revision === null) return;
                        void act(() => prompt.kind === 'reject'
                            ? rejectRequest(prompt.row.id as number, trimmed, revision as number)
                            : failActivation(prompt.row.job_id as number, trimmed));
                    }}
                />
            )}
        </AppShell>
    );
}

function rowHasCommercialSelection(row: RequestRow): boolean {
    return row.commercial_selection !== null && typeof row.commercial_selection === 'object';
}

function CommercialPlanNote({ selection }: { selection: unknown }) {
    if (selection === null || typeof selection !== 'object' || Array.isArray(selection)) return null;
    const fields = selection as Record<string, unknown>;
    const name = typeof fields.plan_name_ar === 'string' ? fields.plan_name_ar : '';
    const price = typeof fields.sell_price_minor === 'number' ? fields.sell_price_minor : null;
    const exponent = typeof fields.minor_unit_exponent === 'number' ? fields.minor_unit_exponent : 2;
    const currency = typeof fields.currency === 'string' ? fields.currency : 'USD';
    const timing = fields.plan_change_timing === 'immediate'
        ? ar.commercial_plan_change_immediate
        : fields.plan_change_timing === 'next_cycle' ? ar.commercial_plan_change_next_cycle : null;
    if (name === '' || price === null || exponent < 0 || exponent > 6) return null;
    const divisor = 10 ** exponent;
    const amount = `${Math.floor(price / divisor)}${exponent === 0 ? '' : `.${String(price % divisor).padStart(exponent, '0')}`}`;
    return <div className="muted">
        {ar.new_request_selected_plan}: {name} — {amount} {currency}
        {timing ? ` · ${ar.commercial_plan_change_timing}: ${timing}` : ''}
    </div>;
}

function statusKey(row: RequestRow): string {
    return String(row.job_status ?? row.stage ?? row.approval_status ?? row.status ?? '');
}

function statusLabel(row: RequestRow): string {
    const key = statusKey(row);

    return t['request_center_value_' + key] ?? key ?? '—';
}

/** Server tone → the badge class that carries it. */
const TONES: Record<string, string> = {
    ok: 'badge-ok',
    error: 'badge-error',
    waiting: 'badge-warn',
    active: 'badge-warn',
};

/**
 * A status as a badge rather than a bare word.
 *
 * The words come from the server now. They used to be assembled here out of
 * `status`, which is storage — so a finished stop request read «منجز» on one
 * screen and «مكتمل» on the other, and neither said the device had been
 * stopped. `display_status` is the same sentence on every surface because there
 * is only one place that writes it.
 *
 * The fallback below is not dead code: billing rows are activation jobs rather
 * than submissions and carry `job_status`, which has always been rendered from
 * these keys.
 */
function StatusBadge({ row }: { row: RequestRow }) {
    const display = typeof row.display_status === 'string' ? row.display_status : null;
    if (display !== null) {
        const tone = TONES[String(row.display_status_tone ?? '')] ?? 'badge-soft';

        return <span className={`badge ${tone}`}>{display}</span>;
    }

    const key = statusKey(row);
    const tone = ({
        done: 'badge-ok',
        approved: 'badge-ok',
        activated: 'badge-ok',
        completed: 'badge-ok',
        not_done: 'badge-error',
        rejected: 'badge-error',
        failed: 'badge-error',
        dispatch_failed: 'badge-error',
        cancelled: 'badge-error',
        not_completed: 'badge-error',
        pending: 'badge-warn',
        awaiting_approval: 'badge-warn',
        waiting_for_account: 'badge-warn',
        awaiting_failure_reason: 'badge-warn',
        in_activation: 'badge-warn',
        in_progress: 'badge-warn',
    } as Record<string, string>)[key] ?? 'badge-soft';

    if (key === '') return <span className="muted">—</span>;

    return <span className={`badge ${tone}`}>{statusLabel(row)}</span>;
}

/**
 * Why the request was rejected, under its «مرفوض» badge. The Sender's row
 * carried `rejection_reason` from the day «طلباتي» shipped and nothing drew it,
 * so a requester saw that their request was refused and never why — the reason
 * `/استعلام` has always given them.
 */
function RejectionNote({ reason }: { reason: string | null }) {
    if (reason === null) return null;
    return (
        <div className="request-conversion-note">
            <span>{ar.request_center_rejection_reason} {reason}</span>
        </div>
    );
}

/**
 * An Operator's proposed type change, in the row's type cell: from, to, why
 * and by whom — labelled, never an arrow, which reads either way here.
 */
function ConversionNote({ conversion }: { conversion: PendingConversion | null }) {
    if (conversion === null) return null;
    return (
        <div className="request-conversion-note">
            <strong>{ar.request_center_conversion_title}</strong>
            <span>{ar.request_center_conversion_from} {t['approvals_command_' + conversion.from] ?? conversion.from}</span>
            <span>{ar.request_center_conversion_to} {t['approvals_command_' + conversion.to] ?? conversion.to}</span>
            <span>{ar.request_center_conversion_reason} {conversion.reason}</span>
            {conversion.convertedBy !== null && <span>{ar.request_center_conversion_by} {conversion.convertedBy}</span>}
        </div>
    );
}

/**
 * «تغيير الباقة»: the package the device is on and the one it moves to, as
 * the server derived them — labelled, like the conversion note.
 */
function PlanChangeNote({ change }: { change: PlanChangePair | null }) {
    if (change === null) return null;
    return (
        <div className="request-conversion-note">
            <span>{ar.request_center_plan_current} {change.current === null ? change.currentLabel : ar[`plan_package_${change.current}`]}</span>
            <span>{ar.request_center_plan_target} {change.target === null ? change.targetLabel : ar[`plan_package_${change.target}`]}</span>
        </div>
    );
}

/** «إضافة حساب تقني»: the e-mail and «الرقم», on the Operator's row only. */
function TechnicalAccountNote({ account }: { account: TechnicalAccount | null }) {
    if (account === null) return null;
    return (
        <div className="request-conversion-note">
            <span>{ar.request_center_technical_email} <bdi dir="ltr">{account.email}</bdi></span>
            <span>{ar.request_center_technical_number} <bdi dir="ltr">{account.number}</bdi></span>
        </div>
    );
}

/**
 * A live activation attempt waiting on people: «الايميل مستخدم» on its own
 * serial, so no other account may be taken automatically. Never drawn for a
 * Sender — their rows do not carry it.
 */
function HoldNote({ hold }: { hold: ActivationHold | null }) {
    if (hold === null) return null;
    return (
        <div className="request-conversion-note">
            <strong>⚠️ {ar.request_center_hold_title}</strong>
            <span>{ar.request_center_hold_body}</span>
            {hold.accountNumber !== null && <span>{ar.request_center_hold_account} {hold.accountNumber}</span>}
        </div>
    );
}

/**
 * «رقم الكتاب» on a New Activation that was asked it — the Supervisor's,
 * Operator's and Billing's rows carry it; any other row carries null and draws
 * nothing.
 */
function BookNumberNote({ display }: { display: string | null }) {
    if (display === null) return null;
    return (
        <div className="request-conversion-note">
            <span>{ar.book_number_label}: <bdi>{display}</bdi></span>
        </div>
    );
}

/**
 * Buttons come from the row's own capabilities, never from its status.
 *
 * A status is a fact about the request; whether this person may act on it is a
 * fact about them, and only the server holds both.
 */
function RowActions({
    row,
    busy,
    onApprove,
    onChooseOwnPackage,
    onReject,
    onComplete,
    onFail,
    onStatus,
    onHandOff,
    onWithdrawHandoff,
    onClaim,
}: {
    row: RequestRow;
    busy: boolean;
    onApprove: () => void;
    onChooseOwnPackage: () => void;
    onReject: () => void;
    onComplete: () => void;
    onFail: () => void;
    onStatus: (status: string) => void;
    onHandOff: () => void;
    onWithdrawHandoff: () => void;
    onClaim: () => void;
}) {
    // Named by the server after what they do to this request — «تم إيقاف
    // الجهاز», not «منجز» — and offered only when the row says this actor may.
    const actions: RequestAction[] = rowActions(row);
    // Deciding an Operator's TYPE CHANGE, not the request as filed.
    const conversion = rowPendingConversion(row) !== null;

    return (
        // `.row-actions` rather than an inline flex: the same action-cell
        // treatment every other admin table uses, so the controls line up down
        // the column instead of each cell arranging itself.
        <span className="row-actions">
            {/* Nobody's yet: claiming it is the only action, and the server
                offers no other until it is this Operator's (2026-10-22). */}
            {rowCan(row, 'can_claim') && (
                <button type="button" className="btn btn-sm btn-primary" disabled={busy} onClick={onClaim}>
                    {ar.request_center_claim}
                </button>
            )}
            {rowCan(row, 'can_approve') && (
                <button type="button" className="btn btn-sm" disabled={busy} onClick={onApprove}>
                    {conversion ? ar.approvals_approve_conversion : ar.approvals_approve}
                </button>
            )}
            {rowCan(row, 'can_choose_activation_package') && (
                <button type="button" className="btn btn-sm btn-primary" disabled={busy} onClick={onChooseOwnPackage}>
                    {ar.activation_package_choose_own}
                </button>
            )}
            {rowCan(row, 'can_reject') && (
                <button type="button" className="btn btn-sm" disabled={busy} onClick={onReject}>
                    {conversion ? ar.approvals_reject_conversion : ar.approvals_reject}
                </button>
            )}
            {rowCan(row, 'can_complete_activation') && (
                <button type="button" className="btn btn-sm" disabled={busy} onClick={onComplete}>
                    {ar.request_center_activated}
                </button>
            )}
            {rowCan(row, 'can_fail_activation') && (
                <button type="button" className="btn btn-sm" disabled={busy} onClick={onFail}>
                    {ar.request_center_not_activated}
                </button>
            )}
            {actions.length > 0 && (
                <Select
                    value=""
                    disabled={busy}
                    placeholder={ar.request_center_set_status}
                    options={actions.map((action) => ({ value: action.key, label: action.label }))}
                    onChange={(next) => next && onStatus(next)}
                />
            )}
            {rowCan(row, 'can_hand_off_to_supplier') && rowRevision(row) !== null && (
                <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={onHandOff}>
                    {ar.handoff_action}
                </button>
            )}
            {rowCan(row, 'can_withdraw_supplier_handoff') && activeSupplierHandoff(row) !== null && rowRevision(row) !== null && (
                <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={onWithdrawHandoff}>
                    {ar.handoff_withdraw}
                </button>
            )}
        </span>
    );
}

/**
 * The reason a rejection or a failure requires.
 *
 * Nothing is written until submit. Cancelling makes no API call, which is the
 * whole point of collecting the reason before acting rather than after.
 */
function ReasonModal({
    kind,
    conversion,
    reason,
    busy,
    onReason,
    onCancel,
    onSubmit,
}: {
    kind: 'reject' | 'fail';
    /** Rejecting an Operator's type change: the reason goes to the Operators, never the requester. */
    conversion: boolean;
    reason: string;
    busy: boolean;
    onReason: (value: string) => void;
    onCancel: () => void;
    onSubmit: () => void;
}) {
    return (
        <div className="modal-backdrop" role="dialog" aria-modal="true">
            <div className="card modal-card">
                <h2 className="card-title">
                    {kind === 'reject'
                        ? (conversion ? ar.approvals_reject_conversion : ar.approvals_reject)
                        : ar.request_center_not_activated}
                </h2>
                <p className="sub">{conversion ? ar.request_center_conversion_reject_hint : ar.request_center_reason_required}</p>
                <textarea
                    value={reason}
                    rows={3}
                    autoFocus
                    placeholder={ar.approvals_reason_ph}
                    onChange={(e) => onReason(e.target.value)}
                />
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem' }}>
                    <button
                        type="button"
                        className="btn btn-sm btn-primary"
                        disabled={busy || reason.trim().length < 3}
                        onClick={onSubmit}
                    >
                        {ar.request_center_confirm}
                    </button>
                    <button type="button" className="btn btn-sm" disabled={busy} onClick={onCancel}>
                        {ar.approvals_cancel}
                    </button>
                </div>
            </div>
        </div>
    );
}
