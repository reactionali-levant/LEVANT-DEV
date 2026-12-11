import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    activationNoticeMatches,
    asksClassification,
    BRANCH_SEARCH_THRESHOLD,
    branchesFor,
    commitActivationPackage,
    fetchCommercialPlanOffers,
    fetchMyBranches,
    filesInsideClassification,
    filingRefusalKey,
    isExistingAccountRequest,
    placesOf,
    refusesActivationNotice,
    requiresStopReason,
    searchBranches,
    selectableBranches,
    selectedClassification,
    submitSenderRequest,
    SENDER_REQUEST_TYPES,
    type ActivationNotice,
    type SenderBranchesPayload,
    type CommercialPlanOffer,
    type ConfigurationOffer,
    type SenderRequestType,
} from '../api/senderWorkspace';
import { activationResultMessage, type ActivationPackage } from '../api/activationPackage';
import { errorStatus, friendlyMessage, isFresh2faError } from '../api/client';
import { ActivationPackagePicker } from '../components/ActivationPackagePicker';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const t = ar as unknown as Record<string, string>;

/**
 * One choice of the plan picker: a fixed plan at its price version, or a
 * data-block configuration at its final price with the token of that price.
 * Only ids and the token are sent; the server prices the choice again.
 */
type CommercialChoice = {
    key: string;
    planId: number;
    priceId: number | null;
    configurationId: number | null;
    pricingToken: string | null;
    name: string;
    price: { currency: string; minor_unit_exponent: number; sell_price_minor: number };
    timingOptions: Array<'immediate' | 'next_cycle'>;
};

function commercialChoices(offers: CommercialPlanOffer[], configurations: ConfigurationOffer[]): CommercialChoice[] {
    return [
        ...offers.map((offer) => ({
            key: `p:${offer.plan.id}:${offer.price.id}`, planId: offer.plan.id, priceId: offer.price.id,
            configurationId: null, pricingToken: null, name: offer.plan.name_ar, price: offer.price, timingOptions: offer.timing_options,
        })),
        ...configurations.map((offer) => ({
            key: `c:${offer.plan.id}:${offer.configuration.id}`, planId: offer.plan.id, priceId: null,
            configurationId: offer.configuration.id, pricingToken: offer.price.pricing_token,
            name: offer.configuration.name_ar, price: offer.price, timingOptions: offer.timing_options,
        })),
    ];
}

function formatCommercialPrice(choice: CommercialChoice): string {
    const amount = choice.price.sell_price_minor / (10 ** choice.price.minor_unit_exponent);
    return `${amount.toFixed(choice.price.minor_unit_exponent)} ${choice.price.currency}`;
}

type Draft = {
    type: SenderRequestType;
    /** An Operator's: asked when they serve several, selected when they serve one. */
    classification_id: number | '';
    entity_id: number | '';
    public_code: string;
    identifier_value: string;
    holder_name: string;
    book_number: string;
    /** «لا يوجد كتاب» chosen — the explicit answer, never an empty field. */
    book_none: boolean;
    package: string;
    /** The `CommercialChoice.key` picked; '' for none. */
    commercial_choice: string;
    plan_change_timing: 'immediate' | 'next_cycle' | '';
    priority: string;
    problem: string;
    stop_reason: string;
};

const EMPTY: Draft = {
    type: 'new_activation',
    classification_id: '',
    entity_id: '',
    public_code: '',
    identifier_value: '',
    holder_name: '',
    book_number: '',
    book_none: false,
    package: '',
    commercial_choice: '',
    plan_change_timing: '',
    priority: 'normal',
    problem: '',
    stop_reason: '',
};

/**
 * «تقديم طلب» — the web half of the same request the bot files.
 *
 * The form asks which branch and which delivery location inside it. For a
 * Sender and a Supervisor the Classification follows from the branch. An
 * Operator files inside a Classification fixed first (owner, 2026-10-21), as
 * in the bot: one who serves several is asked it and then offered only its
 * branches; one who serves one has it selected without a question. The server
 * decides both (`asksClassification`, `selectedClassification`). A long branch
 * list of theirs can be searched by name or code — inside that Classification
 * only, and the search never chooses for them.
 *
 * The branch question exists because a Place may serve several branches: the
 * place alone no longer says where a request is going, and a shared depot would
 * otherwise be filed against whichever branch it was created under. It is
 * hidden when the sender has exactly one, for the same reason the bot does not
 * ask then — a control with a single option trains people to answer without
 * reading, and then the answer that matters looks like all the others.
 *
 * Places are offered by name *and* code, because the sender picks by name and
 * what travels is the code. Only places that actually carry a code are offered
 * — one without a code cannot be named by code, and listing it would produce a
 * refusal the sender could do nothing about. A place is optional metadata
 * (owner, 2026-10-20): a branch with none has no place question at all and its
 * request is filed against the branch; a branch with places offers them beside
 * «بدون جهة فرعية», the empty choice — the same answers the bot offers.
 *
 * Review before submit, and nothing is created until confirm. Cancelling makes
 * no request at all.
 */
export function NewRequestPage() {
    const [workspace, setWorkspace] = useState<SenderBranchesPayload | null>(null);
    const [commercialOffers, setCommercialOffers] = useState<{ enabled: boolean; offers: CommercialPlanOffer[]; configurations: ConfigurationOffer[] }>({ enabled: false, offers: [], configurations: [] });
    const [draft, setDraft] = useState<Draft>(EMPTY);
    /** What an Operator typed to narrow a long branch list — never a choice. */
    const [branchQuery, setBranchQuery] = useState('');
    const [reviewing, setReviewing] = useState(false);
    const [reviewNotice, setReviewNotice] = useState<ActivationNotice | null>(null);
    // A ref closes the same-tick double-click window before React renders busy.
    const submissionFlight = useRef(false);
    const [busy, setBusy] = useState(false);
    const [loading, setLoading] = useState(true);
    const [denied, setDenied] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [created, setCreated] = useState<string | null>(null);
    /*
     * Your own New Activation, filed and waiting for the package YOU choose —
     * the web half of the bot's package keyboard. Nothing else approves it and
     * no card goes to anybody. Supervisors can also finish it later from the
     * Requests page.
     */
    const [awaitingPackage, setAwaitingPackage] = useState<{ id: number; revision: number; commercial: boolean } | null>(null);
    const [packageNotice, setPackageNotice] = useState<{ text: string; ok: boolean } | null>(null);

    const navigate = useNavigate();

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const loaded = await fetchMyBranches();
            setWorkspace(loaded);
            // An Operator's only Classification is selected, as the bot does.
            // One branch: chosen for them, and the control is not rendered.
            // Somebody asked the Classification first has no branch to
            // preselect until they answer it.
            const classificationId = selectedClassification(loaded);
            const only = branchesFor(loaded, classificationId);
            setDraft((current) => ({
                ...current,
                classification_id: classificationId,
                entity_id: only.length === 1 ? only[0].id : current.entity_id,
            }));
            setDenied(false);
        } catch (err) {
            if (errorStatus(err) === 403) {
                setDenied(true);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => { void load(); }, [load]);

    useEffect(() => {
        let current = true;
        const direction = draft.type;
        if (direction !== 'new_activation' && direction !== 'plan_change') {
            setCommercialOffers({ enabled: false, offers: [], configurations: [] });
            return () => { current = false; };
        }
        const identifier = direction === 'plan_change' ? draft.identifier_value.trim() : undefined;
        if (direction === 'plan_change' && identifier === '') {
            setCommercialOffers({ enabled: true, offers: [], configurations: [] });
            return () => { current = false; };
        }
        const timer = window.setTimeout(() => void fetchCommercialPlanOffers(direction, identifier)
            .then((result) => { if (current) setCommercialOffers(result); })
            .catch(() => { if (current) setCommercialOffers({ enabled: false, offers: [], configurations: [] }); }), 250);
        return () => { current = false; window.clearTimeout(timer); };
    }, [draft.type, draft.identifier_value]);

    const allBranches = workspace === null ? [] : selectableBranches(workspace);
    const asksClass = workspace !== null && asksClassification(workspace);
    const insideClassification = workspace !== null && filesInsideClassification(workspace);
    const classifications = workspace?.classifications ?? [];
    const classification = classifications.find((candidate) => candidate.id === draft.classification_id) ?? null;
    // Narrowed to the chosen Classification when one is asked; every branch otherwise.
    const branches = workspace === null ? [] : branchesFor(workspace, draft.classification_id);
    const branch = branches.find((candidate) => candidate.id === draft.entity_id) ?? null;
    /*
     * An Operator's long list can be searched — inside the chosen
     * Classification, because `branches` already is. The search only narrows
     * what is drawn: the branch already chosen stays in the list so the
     * control never shows a value it does not offer, and a single match is
     * still the person's to pick.
     */
    const searchesBranches = insideClassification && branches.length > BRANCH_SEARCH_THRESHOLD;
    const matching = searchesBranches ? searchBranches(branches, branchQuery) : branches;
    const offeredBranches = branch !== null && !matching.includes(branch) ? [branch, ...matching] : matching;
    // Scoped to the chosen branch. Offering every place the sender can reach
    // would let them pair a place with a branch that does not serve it, which
    // the server refuses — a choice the form should not have offered.
    const places = branch === null ? [] : placesOf(branch);
    /*
     * «رقم الكتاب» where the chosen branch's Classification asks it, on a New
     * Activation only. Drawn from the server's hint; the server decides again
     * when the request is filed, and refuses a missing answer where it asks
     * and any answer where it does not.
     */
    const asksBookNumber = draft.type === 'new_activation' && branch?.classification.asks_book_number === true;
    const bookNumberAnswered = draft.book_none || draft.book_number.trim() !== '';
    const choices = commercialChoices(commercialOffers.offers, commercialOffers.configurations);
    const chosenCommercialOffer = choices.find((choice) => choice.key === draft.commercial_choice) ?? null;
    const availableTimingOptions = chosenCommercialOffer?.timingOptions ?? [];

    async function confirm(acceptedNoticeVersion?: string) {
        if (!reviewing || submissionFlight.current) return;
        if (draft.type === 'new_activation' && (!activationNoticeMatches(reviewNotice, workspace?.activation_notice)
            || acceptedNoticeVersion !== reviewNotice?.version)) {
            setError(ar.new_request_activation_notice_unavailable);
            return;
        }
        submissionFlight.current = true;
        setBusy(true);
        setError(null);
        try {
            const request = await submitSenderRequest({
                type: draft.type,
                ...(draft.type === 'new_activation' ? { activation_notice_version: acceptedNoticeVersion } : {}),
                // Omitted entirely for an existing-account request. The server
                // ignores them for those types; sending them anyway would put a
                // second opinion about the destination on the wire.
                entity_id: isExistingAccountRequest(draft.type) ? undefined : Number(draft.entity_id),
                // Only from an Operator — the answer they gave, or their only
                // Classification — and the server holds the branch to it.
                classification_id: isExistingAccountRequest(draft.type) || !insideClassification || draft.classification_id === ''
                    ? undefined
                    : Number(draft.classification_id),
                // No place chosen — a branch with none — sends no place at all.
                public_code: isExistingAccountRequest(draft.type) || draft.public_code === '' ? undefined : draft.public_code,
                identifier_value: draft.identifier_value.trim(),
                holder_name: draft.holder_name.trim() || null,
                // Only where it is asked. A blank field is never sent as
                // «لا يوجد كتاب»: that is a choice, made with its own control.
                ...(asksBookNumber
                    ? draft.book_none
                        ? { book_number_status: 'none' as const, book_number: null }
                        : { book_number_status: 'provided' as const, book_number: draft.book_number.trim() }
                    : {}),
                // No device type: the server reads it from the serial and
                // refuses one sent (`server_selects_device_type`).
                package: draft.package || null,
                ...(commercialOffers.enabled && chosenCommercialOffer !== null ? {
                    commercial_plan_id: chosenCommercialOffer.planId,
                    ...(chosenCommercialOffer.configurationId !== null && chosenCommercialOffer.pricingToken !== null
                        ? { commercial_configuration_id: chosenCommercialOffer.configurationId, commercial_pricing_token: chosenCommercialOffer.pricingToken }
                        : { commercial_price_id: chosenCommercialOffer.priceId ?? undefined }),
                    ...(draft.type === 'plan_change' ? { plan_change_timing: draft.plan_change_timing || undefined } : {}),
                } : {}),
                priority: draft.priority || null,
                problem: draft.type === 'fault' ? (draft.problem.trim() || null) : null,
                // Sent only for the types that have one. The server refuses a
                // reason on a reactivation rather than dropping it, so sending
                // an empty string here would turn a valid request into a 422.
                stop_reason: requiresStopReason(draft.type) ? (draft.stop_reason.trim() || null) : null,
            });
            setCreated(request.reference ?? `#${request.id}`);
            setPackageNotice(null);
            setAwaitingPackage(request.awaits_package_decision === true
                ? { id: request.id, revision: request.command_revision ?? 0, commercial: commercialOffers.enabled && chosenCommercialOffer !== null }
                : null);
            setReviewing(false);
            setReviewNotice(null);
            // The branch survives the reset: somebody filing a second request
            // is almost always filing it for the same branch, and clearing it
            // would make them re-choose on every one.
            setDraft({ ...EMPTY, classification_id: draft.classification_id, entity_id: draft.entity_id });
        } catch (err) {
            // A refused place is one code for every cause — the page says the
            // same thing whether the code was unknown or somebody else's,
            // because the server deliberately does not tell it apart.
            const data = (err as { response?: { data?: { code?: string; errors?: unknown; refusal?: { service_status?: string | null } } } })?.response?.data;
            const status = data?.refusal?.service_status?.trim() ?? '';
            const key = filingRefusalKey(data?.code, status);
            // A notice the server no longer accepts: only a reload brings the
            // current one, so say that instead of an unnamed invalid field.
            setError(refusesActivationNotice(data?.code, data?.errors) ? ar.new_request_activation_notice_unavailable
                : key === null ? friendlyMessage(err, ar.generic_error)
                    : key === 'new_request_serial_not_eligible_status' ? ar.new_request_serial_not_eligible_status(status)
                        : key === 'new_request_already_in_state' ? ar.new_request_already_in_state(status)
                            : ar[key]);
            setReviewing(false);
            setReviewNotice(null);
        } finally {
            setBusy(false);
        }
    }

    async function choosePackage(activationPackage: ActivationPackage) {
        if (awaitingPackage === null) return;
        setBusy(true);
        setError(null);
        setPackageNotice(null);
        try {
            const { result } = await commitActivationPackage(awaitingPackage.id, awaitingPackage.revision, activationPackage);
            const text = activationResultMessage(result);
            setPackageNotice(text === null ? null : { text, ok: result === 'approved' });
            // A recoverable refusal (no stock yet, the serial's status) leaves
            // the request pending, so the choice stays on screen to try again.
            if (result === 'approved') setAwaitingPackage(null);
        } catch (err) {
            if (isFresh2faError(err)) {
                // The commit needs fresh 2FA, like any approval. The request is
                // safe; the Requests page offers the same choice afterwards.
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/requests' } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    if (loading) {
        return <AppShell><section className="card accounts-state">{ar.loading}</section></AppShell>;
    }

    if (denied) {
        return (
            <AppShell>
                <div className="page-header"><h1>{ar.new_request_title}</h1></div>
                <div className="gold-rule" />
                <section className="card accounts-state">
                    <h2>{ar.my_entity_setup_incomplete}</h2>
                    <p className="desc">{ar.my_entity_setup_note}</p>
                </section>
            </AppShell>
        );
    }

    const submitting = (event: FormEvent) => {
        event.preventDefault();
        setError(null);
        if (commercialOffers.enabled && (choices.length === 0 || chosenCommercialOffer === null || (draft.type === 'plan_change' && !availableTimingOptions.includes(draft.plan_change_timing as 'immediate' | 'next_cycle')))) {
            setError(ar.new_request_plan_required);
            return;
        }
        const notice = workspace?.activation_notice ?? null;
        if (draft.type === 'new_activation' && notice === null) {
            setError(ar.new_request_activation_notice_unavailable);
            return;
        }
        submissionFlight.current = false;
        setReviewNotice(draft.type === 'new_activation' ? notice : null);
        setReviewing(true);
    };

    const chosen = places.find((place) => place.public_code === draft.public_code) ?? null;

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.new_request_title}</h1>
                    <p className="sub">{ar.new_request_intro}</p>
                </div>
            </div>
            <div className="gold-rule" />

            {error && <div className="alert alert-error">{error}</div>}
            {created !== null && (
                <div className="alert alert-success">
                    {ar.new_request_created} <bdi className="accounts-mono">{created}</bdi>
                    {' '}
                    <button type="button" className="link-btn" onClick={() => navigate('/requests')}>
                        {ar.nav_my_requests}
                    </button>
                </div>
            )}

            {packageNotice && (
                <div className={`alert ${packageNotice.ok ? 'alert-success' : 'alert-warn'}`}>{packageNotice.text}</div>
            )}
            {awaitingPackage !== null && (
                <section className="card">
                    <h2 className="card-title">{ar.activation_package_title}</h2>
                    {awaitingPackage.commercial
                        ? <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void choosePackage('commercial')}>{ar.activation_package_commercial}</button>
                        : <ActivationPackagePicker
                            prompt={ar.activation_package_own_prompt}
                            busy={busy}
                            onChoose={(activationPackage) => void choosePackage(activationPackage)}
                        />}
                </section>
            )}

            {workspace !== null && !workspace.capabilities.can_submit_request && (
                <div className="alert alert-error">{ar.new_request_unavailable}</div>
            )}

            {allBranches.length === 0 ? (
                <section className="card accounts-state">
                    <p className="desc">{ar.new_request_no_branches}</p>
                </section>
            ) : reviewing ? (
                <section className="card">
                    <h2 className="card-title">{ar.new_request_review}</h2>
                    <p className="sub">{ar.new_request_review_note}</p>
                    <dl className="md-counts">
                        <Row label={ar.new_request_type} value={t['approvals_command_' + draft.type] ?? draft.type} />
                        {/* Shown even when it was not asked, because the review
                            is where somebody checks where this is going. */}
                        {asksClass && !isExistingAccountRequest(draft.type) && (
                            <Row label={ar.new_request_classification} value={classification?.name ?? '—'} />
                        )}
                        {!isExistingAccountRequest(draft.type) && <Row label={ar.new_request_branch} value={branch?.name ?? '—'} />}
                        {/* The place NAME is shown here, on an authenticated
                            page belonging to the person who chose it. Telegram
                            deliberately shows only the code. */}
                        {!isExistingAccountRequest(draft.type) && <Row label={ar.new_request_place} value={chosen?.name ?? ar.new_request_no_place} />}
                        {!isExistingAccountRequest(draft.type) && chosen !== null && <Row label={ar.md_public_code} value={draft.public_code} ltr />}
                        <Row label={ar.new_request_identifier} value={draft.identifier_value} ltr />
                        {draft.holder_name !== '' && <Row label={ar.new_request_holder} value={draft.holder_name} />}
                        {asksBookNumber && (
                            <Row
                                label={ar.book_number_label}
                                value={draft.book_none ? ar.book_number_none : draft.book_number.trim()}
                            />
                        )}
                        {commercialOffers.enabled && chosenCommercialOffer !== null && (
                            <Row label={ar.new_request_package} value={`${chosenCommercialOffer.name} — ${formatCommercialPrice(chosenCommercialOffer)}`} />
                        )}
                        {draft.type === 'plan_change' && draft.plan_change_timing !== '' && (
                            <Row label={ar.commercial_plan_change_timing} value={draft.plan_change_timing === 'immediate' ? ar.commercial_plan_change_immediate : ar.commercial_plan_change_next_cycle} />
                        )}
                        {!commercialOffers.enabled && draft.package !== '' && <Row label={ar.new_request_package} value={draft.package} />}
                        <Row label={ar.new_request_priority} value={draft.priority} />
                        {draft.type === 'fault' && draft.problem !== '' && (
                            <Row label={ar.new_request_problem} value={draft.problem} />
                        )}
                        {requiresStopReason(draft.type) && (
                            <Row
                                label={draft.type === 'device_temporary_stop'
                                    ? ar.new_request_stop_reason_temporary
                                    : ar.new_request_stop_reason}
                                value={draft.stop_reason}
                            />
                        )}
                    </dl>
                    {draft.type === 'new_activation' && reviewNotice !== null && (
                        <div className="alert alert-warn" role="note" id="activation-notice" data-testid="activation-notice" style={{ whiteSpace: 'pre-wrap' }}>
                            {reviewNotice.text}
                        </div>
                    )}
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '.5rem', marginTop: '.75rem' }}>
                        <button type="button" className="btn btn-sm btn-primary" disabled={busy || (draft.type === 'new_activation' && !activationNoticeMatches(reviewNotice, workspace?.activation_notice))}
                            aria-describedby={draft.type === 'new_activation' ? 'activation-notice' : undefined}
                            onClick={() => void confirm(draft.type === 'new_activation' ? reviewNotice?.version : undefined)}>
                            {draft.type === 'new_activation' ? reviewNotice?.accept_label : ar.new_request_submit}
                        </button>
                        <button type="button" className="btn btn-sm" disabled={busy} onClick={() => { setReviewing(false); setReviewNotice(null); }}>
                            {draft.type === 'new_activation' ? reviewNotice?.cancel_label : ar.new_request_back}
                        </button>
                    </div>
                </section>
            ) : (
                <section className="card">
                    <form onSubmit={submitting}>
                        <div className="field">
                            <label htmlFor="req-type">{ar.new_request_type}</label>
                            <Select
                                id="req-type"
                                value={draft.type}
                                options={SENDER_REQUEST_TYPES.map((type) => ({
                                    value: type,
                                    label: t['approvals_command_' + type] ?? type,
                                }))}
                                onChange={(next) => setDraft({ ...draft, type: next as SenderRequestType, commercial_choice: '', plan_change_timing: '' })}
                            />
                        </div>

                        {/* The Classification first, for an Operator who serves
                            several — and only for a request that chooses a
                            destination. Changing it empties the branch and the
                            place, which belonged to the previous one; a
                            Classification with one branch chooses it. */}
                        {asksClass && !isExistingAccountRequest(draft.type) && (
                            <div className="field">
                                <label htmlFor="req-classification">{ar.new_request_classification}</label>
                                <Select
                                    id="req-classification"
                                    value={draft.classification_id === '' ? '' : String(draft.classification_id)}
                                    placeholder={ar.new_request_pick_classification}
                                    options={classifications.map((candidate) => ({
                                        value: String(candidate.id),
                                        label: candidate.name,
                                    }))}
                                    onChange={(next) => {
                                        const classificationId = next ? Number(next) : '';
                                        const inside = workspace === null ? [] : branchesFor(workspace, classificationId);
                                        setDraft({
                                            ...draft,
                                            classification_id: classificationId,
                                            entity_id: inside.length === 1 ? inside[0].id : '',
                                            public_code: '',
                                        });
                                        // A search typed inside the previous
                                        // Classification means nothing here.
                                        setBranchQuery('');
                                    }}
                                />
                            </div>
                        )}

                        {/* Only when there is a choice, and only when the
                            request type actually makes one. The three
                            existing-account types take their destination from
                            the account, so offering a branch picker would offer
                            a decision the server ignores. */}
                        {branches.length > 1 && !isExistingAccountRequest(draft.type) && (
                            <div className="field">
                                <label htmlFor="req-branch">{ar.new_request_branch}</label>
                                {searchesBranches && (
                                    <>
                                        <input
                                            id="req-branch-search"
                                            type="search"
                                            aria-label={ar.new_request_branch_search}
                                            placeholder={ar.new_request_branch_search}
                                            value={branchQuery}
                                            onChange={(e) => setBranchQuery(e.target.value)}
                                        />
                                        {matching.length === 0 && <p className="field-help">{ar.new_request_branch_search_none}</p>}
                                    </>
                                )}
                                <Select
                                    id="req-branch"
                                    value={draft.entity_id === '' ? '' : String(draft.entity_id)}
                                    placeholder={ar.new_request_pick_branch}
                                    options={offeredBranches.map((candidate) => ({
                                        value: String(candidate.id),
                                        label: candidate.name,
                                    }))}
                                    onChange={(next) => setDraft({
                                        ...draft,
                                        entity_id: next ? Number(next) : '',
                                        // The place belonged to the previous
                                        // branch. Keeping it would submit a pair
                                        // the server refuses, and the sender
                                        // would not see why.
                                        public_code: '',
                                    })}
                                />
                            </div>
                        )}

                        {/* Same reasoning: the place comes from the account.
                            And only where the branch has places to choose
                            from — a branch with none files without one. */}
                        {!isExistingAccountRequest(draft.type) && places.length > 0 && (
                        <div className="field">
                            <label htmlFor="req-place">{ar.new_request_place}</label>
                            <Select
                                id="req-place"
                                value={draft.public_code}
                                // The empty row IS an answer: no place.
                                placeholder={ar.new_request_no_place}
                                options={places.map((place) => ({
                                    value: place.public_code as string,
                                    label: `${place.name} — ${place.public_code}`,
                                }))}
                                onChange={(next) => setDraft({ ...draft, public_code: next })}
                            />
                        </div>
                        )}

                        <div className="field">
                            <label htmlFor="req-identifier">{ar.new_request_identifier}</label>
                            <input
                                id="req-identifier"
                                dir="ltr"
                                required
                                value={draft.identifier_value}
                                onChange={(e) => setDraft({ ...draft, identifier_value: e.target.value })}
                            />
                        </div>

                        {draft.type === 'new_activation' && (
                            <>
                                <div className="field">
                                    <label htmlFor="req-holder">{ar.new_request_holder}</label>
                                    <input
                                        id="req-holder"
                                        value={draft.holder_name}
                                        onChange={(e) => setDraft({ ...draft, holder_name: e.target.value })}
                                    />
                                </div>
                                {asksBookNumber && (
                                    <div className="field">
                                        <label htmlFor="req-book-number">{ar.book_number_label}</label>
                                        <input
                                            id="req-book-number"
                                            maxLength={64}
                                            disabled={draft.book_none}
                                            value={draft.book_none ? '' : draft.book_number}
                                            onChange={(e) => setDraft({ ...draft, book_number: e.target.value })}
                                        />
                                        <label className="check" htmlFor="req-book-none">
                                            <input
                                                id="req-book-none"
                                                type="checkbox"
                                                checked={draft.book_none}
                                                onChange={(e) => setDraft({ ...draft, book_none: e.target.checked })}
                                            />
                                            <span>{ar.book_number_none}</span>
                                        </label>
                                        <p className="field-help">{ar.new_request_book_number_hint}</p>
                                    </div>
                                )}
                                {!commercialOffers.enabled && <div className="field">
                                    <label htmlFor="req-package">{ar.new_request_package}</label>
                                    <input
                                        id="req-package"
                                        value={draft.package}
                                        onChange={(e) => setDraft({ ...draft, package: e.target.value })}
                                    />
                                </div>}
                            </>
                        )}

                        {commercialOffers.enabled && (
                            <div className="field">
                                <label htmlFor="req-commercial-plan">{ar.new_request_package}</label>
                                <Select
                                    id="req-commercial-plan"
                                    value={draft.commercial_choice}
                                    placeholder={ar.new_request_pick_plan}
                                    options={choices.map((choice) => ({
                                        value: choice.key,
                                        label: `${choice.name} — ${formatCommercialPrice(choice)}`,
                                    }))}
                                    onChange={(next) => setDraft({ ...draft, commercial_choice: next, plan_change_timing: '' })}
                                />
                                <p className="field-help">{ar.new_request_plan_snapshot_hint}</p>
                                {choices.length === 0 && <p className="field-help">{ar.new_request_no_plans_available}</p>}
                            </div>
                        )}
                        {draft.type === 'plan_change' && commercialOffers.enabled && chosenCommercialOffer !== null && (
                            <div className="field">
                                <label htmlFor="req-plan-change-timing">{ar.commercial_plan_change_timing}</label>
                                <Select
                                    id="req-plan-change-timing"
                                    value={draft.plan_change_timing}
                                    placeholder={ar.new_request_pick_plan}
                                    options={availableTimingOptions.map((timing) => ({
                                        value: timing,
                                        label: timing === 'immediate' ? ar.commercial_plan_change_immediate : ar.commercial_plan_change_next_cycle,
                                    }))}
                                    onChange={(next) => setDraft({ ...draft, plan_change_timing: next as 'immediate' | 'next_cycle' })}
                                />
                            </div>
                        )}

                        {draft.type === 'fault' && (
                            <div className="field">
                                <label htmlFor="req-problem">{ar.new_request_problem}</label>
                                <textarea
                                    id="req-problem"
                                    rows={3}
                                    value={draft.problem}
                                    onChange={(e) => setDraft({ ...draft, problem: e.target.value })}
                                />
                            </div>
                        )}

                        {/* One field, two labels — the same split the bot uses.
                            `required` so the browser refuses an empty one before
                            the request is made; the server refuses it again. */}
                        {requiresStopReason(draft.type) && (
                            <div className="field">
                                <label htmlFor="req-stop-reason">
                                    {draft.type === 'device_temporary_stop'
                                        ? ar.new_request_stop_reason_temporary
                                        : ar.new_request_stop_reason}
                                </label>
                                <textarea
                                    id="req-stop-reason"
                                    rows={3}
                                    required
                                    value={draft.stop_reason}
                                    onChange={(e) => setDraft({ ...draft, stop_reason: e.target.value })}
                                />
                            </div>
                        )}

                        <div className="field">
                            <label htmlFor="req-priority">{ar.new_request_priority}</label>
                            <Select
                                id="req-priority"
                                value={draft.priority}
                                options={['critical', 'urgent', 'high', 'normal', 'low']}
                                onChange={(next) => setDraft({ ...draft, priority: next })}
                            />
                        </div>

                        <button
                            type="submit"
                            className="btn btn-sm btn-primary"
                            disabled={busy
                                // A branch is required; a place never is.
                                || (!isExistingAccountRequest(draft.type) && draft.entity_id === '')
                                || draft.identifier_value.trim() === ''
                                || (asksBookNumber && !bookNumberAnswered)}
                        >
                            {ar.new_request_continue}
                        </button>
                    </form>
                </section>
            )}
        </AppShell>
    );
}

function Row({ label, value, ltr }: { label: string; value: string; ltr?: boolean }) {
    return (
        <div className="count-card">
            <span className="muted">{label}</span>
            <strong>{ltr === true ? <bdi className="accounts-mono">{value}</bdi> : value}</strong>
        </div>
    );
}
