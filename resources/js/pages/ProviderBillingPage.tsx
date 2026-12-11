import { Fragment, useEffect, useRef, useState } from 'react';

import {
    fullyCorrectProviderBillingEntry,
    fetchInvoicePeriodStatus,
    generateCurrentMonthInvoices,
    invoiceDownloadUrl,
    type InvoiceGenerationResult,
    type InvoicePeriodIndex,
    type InvoicePeriodStatus,
    type InvoicePopulationRejection,
    deleteProviderBillingEntry,
    fetchProviderBillingBucket,
    settleProviderBillingDay,
    fetchProviderBillingDay,
    fetchProviderBillingEntries,
    fetchProviderBillingSummary,
    providerBillingArchiveUrl,
    providerBillingEvidenceUrl,
    providerBillingExportUrl,
    uploadProviderBillingEvidence,
    withdrawProviderBillingEvidence,
    type ProviderBillingBucketPage,
    type ProviderBillingCorrectableFields,
    type ProviderBillingDay,
    type ProviderBillingEntry,
    type ProviderBillingFilters,
    type ProviderBillingSummary,
} from '../api/providerBilling';
import {
    KPI_SHORTCUTS,
    isShortcutActive,
    toggleKpiShortcut,
    type KpiShortcut,
} from '../api/providerBillingShortcuts';
import { isSameBucket, toggleAmountBucket, type AmountBucket }
    from '../api/providerBillingBucketContract';
import { pruneExportDays, toggleExportDay } from '../api/providerBillingExportContract';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Icon } from '../components/Icon';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';
import { arabicDate, arabicMonth, dayAndMonth } from '../lib/arabicDate';
import { formatUsdAmount } from '../lib/usdDisplay';

/**
 * The monthly supplier-cost reconciliation workspace.
 *
 * One month at a time, deliberately. This is not a browse-everything screen:
 * the question it answers is "what did Starlink charge us in September, and
 * does every line have an account behind it" — and an unbounded query over
 * financial history is a slow page with no reader.
 *
 * Amounts stay STRINGS from the API to the cell. Parsing `"52.75"` into a
 * JavaScript number to render it introduces binary floating point into a ledger
 * for no benefit; the server already formatted the total at the column's own
 * precision. What reaches the screen goes through `formatUsdAmount`, which
 * drops a `.00` nobody needs to read and keeps any real fraction as written —
 * string surgery, never a number. Keys, chip identity and anything sent back to
 * the server keep the raw string.
 */

/**
 * The ledger table's columns before the optional action column — what the
 * attention line under a row spans. `providerBillingAttentionContract` counts
 * the header cells and holds this to them.
 */
const LEDGER_COLUMNS = 14;

/**
 * The operation in words.
 *
 * Null for entries captured before the classification existed — rendered as a
 * dash rather than invented, because guessing which operation an old row was
 * would be fabricating financial history.
 */
function operationLabel(type: string | null): string {
    switch (type) {
        case 'billing_account': return ar.pb_op_billing_account;
        case 'new_activation': return ar.pb_op_new_activation;
        case 'transfer_or_renewal': return ar.pb_op_transfer_or_renewal;
        default: return '—';
    }
}

/**
 * Why the month-end export refused to price one account.
 *
 * The server sends a machine code; Finance reads Arabic. An unknown code is
 * shown as itself rather than swallowed, so a new server reason is never hidden
 * behind a generic line while the fix is pending.
 */
function invRejectionReason(code: string): string {
    switch (code) {
        case 'missing_supplier_baseline': return ar.pb_inv_reason_missing_baseline;
        case 'no_commercial_plan_resolved': return ar.pb_inv_reason_no_plan;
        case 'sell_price_not_usd': return ar.pb_inv_reason_sell_not_usd;
        case 'negative_supplier_amount': return ar.pb_inv_reason_negative_amount;
        case 'configuration_account_no_fixed_supplier_price': return ar.pb_inv_reason_configuration;
        case 'amount_exceeds_safe_bound': return ar.pb_inv_reason_exceeds_bound;
        case 'plan_history_unknown': return ar.pb_inv_reason_plan_history_unknown;
        case 'plan_history_out_of_step': return ar.pb_inv_reason_plan_history_out_of_step;
        default: return code;
    }
}

/*
 * `periodLabel()` and `PERIOD_CLASS` used to live here.
 *
 * They rendered «فاتورة سابقة / فاتورة الشهر الحالي / فاتورة لاحقة» — a
 * classification of an invoice's date against the month the row was FILED in.
 * Under the register-then-pay workflow that month is the month of
 * REGISTRATION, so the badge called an ordinary payment "later" and a routine
 * one "previous", and there is no business workflow for paying an invoice that
 * has not been generated. The exact invoice DATE is shown instead, which is
 * what the badge was summarising.
 *
 * The server still computes `period` and still stores the invoice evidence; only
 * this presentation of it is gone.
 */

/**
 * The page sizes the ledger offers.
 *
 * A short list rather than a free number: the server bounds `per_page` to the
 * same set, and a control offering a value the API refuses is a control that
 * looks broken.
 */
const PAGE_SIZES = [20, 50, 100] as const;

/**
 * The page buttons to draw, with `null` for an elided run.
 *
 * Always first and last, always the current page and its neighbours. A pager
 * that renders every page is unusable at 120 pages, and one that renders only
 * arrows makes an operator click eleven times to reach page twelve.
 */
function pageNumbers(current: number, last: number): (number | null)[] {
    if (last <= 7) {
        return Array.from({ length: last }, (_, i) => i + 1);
    }

    const pages = new Set<number>([1, last, current]);
    if (current - 1 > 1) pages.add(current - 1);
    if (current + 1 < last) pages.add(current + 1);

    const sorted = [...pages].sort((a, b) => a - b);
    const out: (number | null)[] = [];

    sorted.forEach((page, i) => {
        // A gap only where one is real: consecutive pages get no ellipsis.
        if (i > 0 && page - sorted[i - 1] > 1) out.push(null);
        out.push(page);
    });

    return out;
}

export function ProviderBillingPage() {
    const { workspace } = useAuth();
    const canCorrect = workspace?.capabilities?.can_correct_provider_billing === true;
    /*
     * A stricter authority than `canCorrect`. The server requires
     * `provider-billing.correct` AND an unrestricted view scope AND fresh 2FA,
     * which is Finance-or-Admin — a supplier holds the first and cannot hold
     * the second. Hiding the form is convenience; the route decides.
     */
    const canCorrectFully = workspace?.capabilities?.can_fully_correct_provider_billing === true;
    const canDelete = workspace?.capabilities?.can_delete_provider_billing === true;
    /*
     * Generating covers every classification at once, so it needs the
     * unrestricted ledger view. The server decides regardless — this only keeps
     * a button off a page where pressing it would be refused.
     */
    const canGenerateInvoices = workspace?.capabilities?.can_generate_provider_billing_invoices === true;
    // A separate key from `can_correct_…`: uploading a day's invoice image is
    // routine finance work, while superseding a committed amount is not.
    /*
     * Named after the ACTION, because two different authorities reach it: Finance
     * by `provider-billing.evidence.manage`, the supplier by their billing
     * assignments. `can_manage_provider_billing_evidence` stays Finance's own
     * and is not what gates this button.
     */
    const canUploadEvidence = workspace?.capabilities?.can_upload_provider_billing_evidence === true;

    /*
     * Whether the mark-paid / revert actions render.
     *
     * A CAPABILITY the server sent, never a role name read on the client. The
     * server refuses the write regardless — this only stops the supplier and
     * Finance being shown a button that would 403 at them.
     */
    const canSettleDays = workspace?.capabilities?.can_settle_provider_billing_days === true;

    /*
     * The same page reads differently to its two audiences, and the subtitle is
     * the cheapest honest way to say which one you are: Finance is reviewing the
     * estate's supplier cost, the supplier is looking at their own invoices.
     * Derived from a capability the server sent, never from a role the client
     * guessed — and it changes wording only, never what is shown.
     */
    const isScopedToOwnAccounts = workspace?.capabilities?.can_correct_provider_billing !== true
        && workspace?.capabilities?.can_upload_provider_billing_evidence === true
        && workspace?.key === 'billing';

    /*
     * Empty until the server names it. The current month is a financial fact
     * on the provider-billing business calendar (Europe/Istanbul); the
     * browser's clock put a page opened at 00:30 local on the 1st in the
     * previous month. The first summary is asked with no month and answers
     * with the one it used.
     */
    const [month, setMonth] = useState('');
    const [invStatus, setInvStatus] = useState<InvoicePeriodStatus | null>(null);
    const [invResult, setInvResult] = useState<InvoiceGenerationResult | null>(null);
    const [invBusy, setInvBusy] = useState(false);
    const [invError, setInvError] = useState<string | null>(null);
    // Accounts the month-end export refused to price. Non-null means the whole
    // ZIP was rejected and nothing was issued.
    const [invRejections, setInvRejections] = useState<InvoicePopulationRejection[] | null>(null);
    // The read-only historical-invoices finder: look up an already-issued batch
    // (any month, whole-month or a retired a/b half) and download it, never
    // regenerating it.
    const [histMonth, setHistMonth] = useState('');
    const [histPeriod, setHistPeriod] = useState<InvoicePeriodIndex>('m');
    const [histStatus, setHistStatus] = useState<InvoicePeriodStatus | null>(null);
    const [histBusy, setHistBusy] = useState(false);
    const [histError, setHistError] = useState<string | null>(null);
    const [histSearched, setHistSearched] = useState(false);
    const [billingAccount, setBillingAccount] = useState('');
    const [search, setSearch] = useState('');
    const [operationType, setOperationType] = useState('');
    // Table-only drilldowns. They narrow the rows and never the KPI strip.
    const [settlementStatus, setSettlementStatus] = useState<'all' | 'unpaid' | 'paid'>('all');
    /** Bumped to ask for a reload that will see the filters just written — see below. */
    const [reloadToken, setReloadToken] = useState(0);

    const [entries, setEntries] = useState<ProviderBillingEntry[]>([]);
    const [summary, setSummary] = useState<ProviderBillingSummary | null>(null);
    const [meta, setMeta] = useState<{ current_page: number; last_page: number; total: number } | null>(null);

    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    /*
     * The day panel, on the same page rather than a second one.
     *
     * A month total nobody can break into days is a number without a next
     * question, and the day is where the supplier's invoices and the ledger's
     * money finally meet.
     */
    const [selectedDate, setSelectedDate] = useState<string | null>(null);
    const [day, setDay] = useState<ProviderBillingDay | null>(null);
    const [dayLoading, setDayLoading] = useState(false);
    const [dayError, setDayError] = useState<string | null>(null);

    const [uploadBusy, setUploadBusy] = useState(false);
    const [uploadMessage, setUploadMessage] = useState<string | null>(null);

    /*
     * Which payment days the Excel file is narrowed to.
     *
     * Separate from `selectedDate`, which is the day whose breakdown is OPEN
     * below. They are two different questions — "show me this day" and "put
     * these days in the file" — and one control answering both would make
     * reading a day's evidence silently rewrite the download.
     *
     * Nothing here touches the table or the four figures: the month's totals
     * stay the month's totals, and the server only reads this on the export
     * route, so that separation is structural rather than a promise.
     */
    const [exportDays, setExportDays] = useState<string[]>([]);

    /*
     * The amount bucket being inspected inside ONE Billing Account.
     *
     * «bg.10 — 66 جهاز» is an aggregate nobody can act on; this is the twenty
     * rows behind the $115 part of it. Local by construction: it has its own
     * state, its own request and its own panel, and it writes none of the four
     * filter fields above. Two financial filters where only one is visible is
     * how somebody reads a total that does not mean what they think.
     */
    /*
     * The settlement confirmation, holding the DIRECTION being confirmed.
     *
     * Marking a day paid is a financial declaration, so it is never one click.
     * The dialog names the day and quotes the server's own total and count —
     * `day` below — so the person confirming sees what they are settling.
     */
    const [settling, setSettling] = useState<'pay' | 'revert' | null>(null);
    const [settleBusy, setSettleBusy] = useState(false);
    const [settleError, setSettleError] = useState<string | null>(null);

    const [amountBucket, setAmountBucket] = useState<AmountBucket | null>(null);
    const [bucketRows, setBucketRows] = useState<ProviderBillingBucketPage | null>(null);
    const [bucketLoading, setBucketLoading] = useState(false);
    const [bucketError, setBucketError] = useState<string | null>(null);

    const daysRef = useRef<HTMLDivElement | null>(null);
    const [needsReview, setNeedsReview] = useState(false);
    const [fullCorrecting, setFullCorrecting] = useState<ProviderBillingEntry | null>(null);
    const [fullFields, setFullFields] = useState<ProviderBillingCorrectableFields>({});
    const [fullReason, setFullReason] = useState('');
    const [fullBusy, setFullBusy] = useState(false);
    const [fullError, setFullError] = useState<string | null>(null);
    // Deletion holds the ENTRY rather than a boolean, so the confirmation can
    // name the exact ACC and amount about to leave the ledger. A modal that
    // says only "are you sure" is a modal people dismiss.
    const [deleting, setDeleting] = useState<ProviderBillingEntry | null>(null);
    const [deleteReason, setDeleteReason] = useState('');
    const [deleteBusy, setDeleteBusy] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);

    const [pageSize, setPageSize] = useState<number>(PAGE_SIZES[0]);

    const filters = (page?: number, perPage?: number): ProviderBillingFilters => ({
        month,
        billing_account: billingAccount.trim() || undefined,
        operation_type: operationType || undefined,
        search: search.trim() || undefined,
        needs_review: needsReview || undefined,
        settlement_status: settlementStatus,
        page,
        per_page: perPage ?? pageSize,
    });

    async function load(page = 1, perPage?: number) {
        setLoading(true);
        setError(null);
        try {
            // Both together: a total that does not describe the rows below it is
            // worse than no total, so they are never fetched independently.
            let list: Awaited<ReturnType<typeof fetchProviderBillingEntries>>;
            let totals: ProviderBillingSummary;
            if (month === '') {
                // Opening: the server names the month, then the table is
                // fetched for exactly that month — never two months at once.
                totals = await fetchProviderBillingSummary(filters());
                setMonth(totals.month);
                list = await fetchProviderBillingEntries({ ...filters(page, perPage), month: totals.month });
            } else {
                [list, totals] = await Promise.all([
                    fetchProviderBillingEntries(filters(page, perPage)),
                    fetchProviderBillingSummary(filters()),
                ]);
            }
            setEntries(list.data);
            setMeta(list.meta);
            setSummary(totals);
            /*
             * A selected day can stop existing under the operator: a filter
             * narrows, or the last entry on that day is deleted. Keeping it
             * would leave a count on the download button that no card on
             * screen accounts for.
             */
            setExportDays((current) => pruneExportDays(current, totals.days.map((d) => d.date)));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
            setEntries([]);
            setSummary(null);
            setMeta(null);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => {
        void load(1);
        /* eslint-disable-next-line react-hooks/exhaustive-deps */
    }, []);

    /*
     * A handler that CHANGES a filter cannot also read it back.
     *
     * `load()` builds its request from `filters()`, which reads state, and
     * React has not committed a setter by the time the handler that called it
     * returns. So a card that set its filter and loaded in one breath would
     * fetch the PREVIOUS filter set and then light itself up over rows that
     * never matched it. Apply is safe only because the operator's typing was
     * committed renders earlier.
     *
     * The reload is therefore REQUESTED, and this effect performs it after the
     * commit — at which point `filters()` reads what was just set.
     */
    const reloadFromPageOne = () => setReloadToken((token) => token + 1);

    useEffect(() => {
        if (reloadToken === 0) return;
        void load(1);
        /* eslint-disable-next-line react-hooks/exhaustive-deps */
    }, [reloadToken]);

    /** The filters a KPI card owns, as `providerBillingShortcuts` reasons about them. */
    const shortcutState = () => ({ settlementStatus, needsReview });

    /*
     * The same authority decides the active treatment and what a press does.
     *
     * Not `settlementStatus === 'unpaid'` and friends: a direct field check can
     * disagree with the module — it did, and a card lit up over an
     * intersection narrower than its own figure.
     */
    const cardIsActive = (shortcut: KpiShortcut) => isShortcutActive(shortcutState(), shortcut);

    /**
     * Press a KPI card, or press the active one again to come back out.
     *
     * The complete shortcut state is computed in `toggleKpiShortcut` and
     * applied whole, so a competing selection is cleared by construction
     * rather than by remembering it exists. The workspace — month, mailbox,
     * search, operation type — is deliberately untouched: it is the slice the
     * KPI was computed under.
     */
    function shortcutTo(shortcut: KpiShortcut) {
        const next = toggleKpiShortcut(shortcutState(), shortcut);

        setSettlementStatus(next.settlementStatus);
        setNeedsReview(next.needsReview);

        // The open day and bucket described the previous list.
        setSelectedDate(null);
        setDay(null);
        setAmountBucket(null);
        setBucketRows(null);
        reloadFromPageOne();
    }

    /*
     * Everything operational, without moving the operator to another month.
     *
     * The month is the one thing NOT cleared: it is where they are, not a
     * filter they applied, and resetting it would answer "show me everything"
     * by silently changing which month "everything" means.
     */
    function clearFilters() {
        setBillingAccount('');
        setSearch('');
        setOperationType('');
        setSettlementStatus('all');
        setNeedsReview(false);

        setSelectedDate(null);
        setDay(null);
        setAmountBucket(null);
        setBucketRows(null);
        setExportDays([]);
        reloadFromPageOne();
    }

    function applyFilters(e?: React.FormEvent) {
        e?.preventDefault();
        // A new filter set makes the open day's numbers stale, and a stale
        // reconciliation is worse than a closed one.
        setSelectedDate(null);
        setDay(null);
        setAmountBucket(null);
        setBucketRows(null);
        // And the download selection with them. `load()` prunes to whatever the
        // new month offers, but clearing here is what an operator expects from
        // pressing Apply — the days they ticked described the old result set.
        setExportDays([]);
        reloadFromPageOne();
    }

    async function openDay(date: string) {
        // The open bucket belongs to the day it was opened from. Carrying it
        // across would leave a panel of rows headed by another date's account.
        setAmountBucket(null);
        setBucketRows(null);
        setBucketError(null);
        // A confirmation belongs to the day it was opened from.
        setSettling(null);
        setSettleError(null);

        if (selectedDate === date) {
            setSelectedDate(null);
            setDay(null);
            return;
        }

        setSelectedDate(date);
        setDay(null);
        setDayError(null);
        setDayLoading(true);
        try {
            setDay(await fetchProviderBillingDay(date, {
                billing_account: billingAccount.trim() || undefined,
                operation_type: operationType || undefined,
                search: search.trim() || undefined,
            }));
        } catch (err) {
            setDayError(friendlyMessage(err, ar.generic_error));
        } finally {
            setDayLoading(false);
        }
    }

    /*
     * Open one account's amount bucket, or close the one that is open.
     *
     * Deliberately touches nothing the Apply button owns — see
     * `providerBillingBucketContract`, and the contract test that asserts the
     * absence of those setters here.
     */
    async function openAmountBucket(mailbox: string, amount: string) {
        const next = toggleAmountBucket(amountBucket, mailbox, amount);
        setAmountBucket(next);
        setBucketRows(null);
        setBucketError(null);

        if (next === null || selectedDate === null) return;

        setBucketLoading(true);
        try {
            setBucketRows(await fetchProviderBillingBucket(selectedDate, next, {
                operation_type: operationType || undefined,
                search: search.trim() || undefined,
            }));
        } catch (err) {
            setBucketError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBucketLoading(false);
        }
    }

    /**
     * Mark the open day paid, or undo it.
     *
     * The day panel keeps the authoritative settlement the server just
     * returned. Everything else is RE-READ rather than adjusted here, because
     * «المبلغ المتبقي للدفع» moves with this click and a figure the browser
     * arrived at by subtracting is a figure nobody can reconcile. The month,
     * the filters, the open day and the export selection all survive: settling
     * a day is not a reason to lose the operator's place.
     */
    async function applySettlement(paid: boolean) {
        if (!selectedDate) return;

        setSettleBusy(true);
        setSettleError(null);
        try {
            const settlement = await settleProviderBillingDay(selectedDate, paid);

            // Spliced rather than re-read: the server just returned the state
            // it wrote for this day.
            setDay((current) => (current ? { ...current, settlement } : current));
            setSettling(null);

            /*
             * The day badges and the remaining amount come back from `summary`,
             * and the rows come back with them — under a settlement filter this
             * day's entries have just entered or left the list, so the page
             * they were on no longer describes the same set and page 1 is the
             * only page that is certainly still there.
             */
            await load(settlementStatus === 'all' ? meta?.current_page ?? 1 : 1);
        } catch (err) {
            setSettleError(friendlyMessage(err, ar.pb_settle_failed));
        } finally {
            setSettleBusy(false);
        }
    }

    async function uploadEvidence(date: string, files: File[]) {
        if (files.length === 0) return;

        setUploadBusy(true);
        setUploadMessage(null);
        try {
            const result = await uploadProviderBillingEvidence(date, files);

            /*
             * Report all three outcomes, not just success.
             *
             * A batch is deliberately per-file: nineteen good screenshots are
             * not lost to one screen recording, and duplicate bytes are one row
             * rather than an error. So "uploaded" alone would be a lie on any
             * batch that was partly refused, and silence on the duplicates would
             * read as images that vanished.
             */
            const parts = [`${result.stored} ${ar.pb_upload_stored}`];
            if (result.duplicates > 0) parts.push(`${result.duplicates} ${ar.pb_upload_duplicate}`);
            if (result.failed.length > 0) parts.push(`${result.failed.length} ${ar.pb_upload_failed}`);
            setUploadMessage(parts.join(' · '));

            // The day's evidence list is now stale; re-read it rather than
            // splicing a client-side guess into it.
            setDay(await fetchProviderBillingDay(date, {
                billing_account: billingAccount.trim() || undefined,
                operation_type: operationType || undefined,
                search: search.trim() || undefined,
            }));
        } catch (err) {
            setUploadMessage(friendlyMessage(err, ar.generic_error));
        } finally {
            setUploadBusy(false);
        }
    }

    async function withdrawEvidence(evidenceId: string) {
        const reason = window.prompt(ar.pb_withdraw_reason_prompt);
        if (reason === null || reason.trim() === '') return;

        try {
            await withdrawProviderBillingEvidence(evidenceId, reason.trim());
            if (selectedDate) {
                const current = selectedDate;
                setSelectedDate(null);
                await openDay(current);
            }
        } catch (err) {
            setDayError(friendlyMessage(err, ar.generic_error));
        }
    }

    /**
     * `115.00` is what the ledger stores; `115` is what a correction may send.
     *
     * Pre-filling the stored form would hand the operator a value the server
     * refuses — the read contract and the write contract differ deliberately,
     * and this is the one place a human sees both. String surgery, never
     * `parseFloat`.
     */
    function toWholeDollars(stored: string): string {
        return stored.replace(/\.0+$/, '');
    }


    /**
     * Open the full-correction form, pre-filled with what the row says now.
     *
     * Pre-filling matters: an operator corrects one field, and a blank form
     * would invite them to retype the rest and post eight "changes" for one
     * edit. Only genuinely different values are sent.
     */
    /*
     * The current month's whole-month status, read independently of the ledger
     * filter: `month` is the ledger's selected month and may be historical, but
     * the export is always the current business month, so the status is fetched
     * with no month (the server pins it). The last generation RESULT is cleared
     * when the panel (re)loads.
     */
    useEffect(() => {
        if (!canGenerateInvoices) return;

        let live = true;
        setInvResult(null);
        setInvError(null);
        void fetchInvoicePeriodStatus()
            .then((status) => { if (live) setInvStatus(status); })
            .catch(() => { if (live) setInvStatus(null); });

        return () => { live = false; };
    }, [canGenerateInvoices]);

    async function generateInvoices() {
        setInvBusy(true);
        setInvError(null);
        try {
            const result = await generateCurrentMonthInvoices();
            setInvResult(result);
            setInvRejections(null);
            setInvStatus(await fetchInvoicePeriodStatus());
        } catch (err) {
            /*
             * Contention is not a failure. Two people generating one month is
             * ordinary, and the server says so with its own code rather than a
             * 500 — so this says "try again shortly" instead of the generic
             * error, which would send somebody to file a bug.
             */
            const data = (err as {
                response?: { data?: { code?: string; rejections?: InvoicePopulationRejection[] } };
            })?.response?.data;
            const code = data?.code;
            if (code === 'invoice_population_incomplete') {
                /*
                 * The whole ZIP was refused: at least one non-free account
                 * could not be priced. Nothing was issued. Name every account
                 * and why, so Finance fixes the data and exports again — never
                 * a partial invoice.
                 */
                setInvRejections(data?.rejections ?? []);
                setInvError(ar.pb_inv_incomplete);
            } else if (code === 'invoice_period_policy_conflict') {
                // This month was already invoiced under the half-month system;
                // the whole-month export is refused so the overlap is not billed
                // twice. The old files stay downloadable below.
                setInvRejections(null);
                setInvError(ar.pb_inv_period_conflict);
            } else {
                setInvRejections(null);
                setInvError(
                    code === 'invoice_month_lock_timeout'
                        ? ar.pb_inv_busy
                        : friendlyMessage(err, ar.generic_error),
                );
            }
        } finally {
            setInvBusy(false);
        }
    }

    // Read-only: look up an already-issued batch for a month + period so its ZIP
    // can be downloaded. It never generates — the server's `show` only reads.
    async function lookupHistoricalInvoice() {
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(histMonth)) {
            setHistError(ar.pb_inv_hist_month_invalid);
            setHistStatus(null);
            setHistSearched(true);

            return;
        }
        setHistBusy(true);
        setHistError(null);
        try {
            setHistStatus(await fetchInvoicePeriodStatus(histMonth, histPeriod));
        } catch (err) {
            setHistStatus(null);
            setHistError(friendlyMessage(err, ar.generic_error));
        } finally {
            setHistBusy(false);
            setHistSearched(true);
        }
    }

    function openFullCorrection(entry: ProviderBillingEntry) {
        setFullCorrecting(entry);
        setFullFields({
            acc: entry.acc,
            billing_account: entry.billing_account ?? '',
            operation_type: entry.operation_type ?? '',
            amount_usd: toWholeDollars(entry.amount_usd),
            supplier_note: entry.supplier_note ?? '',
            recorded_at: entry.recorded_at ?? '',
            paid_on: entry.provider_paid_on ?? '',
            due_date: entry.due_date ?? '',
            billing_cycle_start: entry.billing_due_date ?? '',
        });
        setFullReason('');
        setFullError(null);
    }

    async function submitFullCorrection(e: React.FormEvent) {
        e.preventDefault();
        if (!fullCorrecting) return;

        if (fullReason.trim() === '') {
            setFullError(ar.pb_correction_reason_required);
            return;
        }

        /*
         * Send only what actually differs from the row on screen.
         *
         * The server refuses a no-op anyway, but posting every field would put
         * eight entries in the audit's `changed_fields` for a one-field edit
         * and make the log useless for the question it exists to answer.
         */
        const changes: ProviderBillingCorrectableFields = {};
        const current: Record<string, string> = {
            acc: fullCorrecting.acc ?? '',
            billing_account: fullCorrecting.billing_account ?? '',
            operation_type: fullCorrecting.operation_type ?? '',
            amount_usd: toWholeDollars(fullCorrecting.amount_usd),
            supplier_note: fullCorrecting.supplier_note ?? '',
            recorded_at: fullCorrecting.recorded_at ?? '',
            paid_on: fullCorrecting.provider_paid_on ?? '',
            due_date: fullCorrecting.due_date ?? '',
            billing_cycle_start: fullCorrecting.billing_due_date ?? '',
        };
        (Object.keys(current) as (keyof ProviderBillingCorrectableFields)[]).forEach((key) => {
            const next = (fullFields[key] ?? '') as string;
            if (next !== current[key as string]) {
                (changes as Record<string, string>)[key as string] = next;
            }
        });

        if (Object.keys(changes).length === 0) {
            setFullError(ar.pb_fc_no_changes);
            return;
        }

        setFullBusy(true);
        setFullError(null);
        try {
            await fullyCorrectProviderBillingEntry(fullCorrecting.entry_id, changes, fullReason.trim());
            setFullCorrecting(null);
            await load(meta?.current_page ?? 1);
        } catch (err) {
            setFullError(friendlyMessage(err, ar.generic_error));
        } finally {
            setFullBusy(false);
        }
    }

    function openDelete(entry: ProviderBillingEntry) {
        setDeleting(entry);
        setDeleteReason('');
        setDeleteError(null);
    }

    async function submitDelete() {
        if (!deleting) return;

        setDeleteBusy(true);
        setDeleteError(null);
        try {
            await deleteProviderBillingEntry(deleting.entry_id, deleteReason.trim());
            setDeleting(null);
            // Reload rather than splicing the row out locally: the totals above
            // the table move too, and a page that removed the line but kept the
            // old total would be lying about money.
            await load(meta?.current_page ?? 1);
        } catch (err) {
            setDeleteError(friendlyMessage(err, ar.pb_delete_failed));
        } finally {
            setDeleteBusy(false);
        }
    }

    /*
     * The day strip scrolls rather than wraps.
     *
     * A month can carry thirty-one days, and a wrapped block of chips stops
     * being a band you scan along. Native overflow keeps a trackpad and a touch
     * screen working; these two buttons exist for a mouse.
     */
    const scrollDays = (direction: 1 | -1) => {
        const track = daysRef.current;
        if (!track) return;
        // In RTL `scrollLeft` runs negative, so the sign is applied to the
        // delta and the browser resolves the direction — no manual mirroring.
        track.scrollBy({ left: direction * 320, behavior: 'smooth' });
    };

    return (
        <AppShell>
            <header className="pb-head">
                <div>
                    <h1>{ar.pb_title}</h1>
                    {/* The trail, not a sentence. It says where this page sits,
                        which a subtitle describing the page cannot. */}
                    <nav className="pb-crumbs" aria-label={ar.pb_crumb_home}>
                        <span>{ar.pb_crumb_home}</span>
                        <span aria-hidden="true">›</span>
                        <span>{ar.pb_crumb_section}</span>
                        <span aria-hidden="true">›</span>
                        <span className="pb-crumb-current">{ar.pb_title}</span>
                    </nav>
                    {/* Kept from the previous header: a SUPPLIER is told the page
                        is bounded to their own mailboxes, which the breadcrumb
                        cannot say and which is the difference between "this is
                        the ledger" and "this is your part of it". */}
                    <p className="pb-panel-sub" style={{ marginBlockStart: '6px' }}>
                        {isScopedToOwnAccounts ? ar.pb_subtitle_supplier : ar.pb_subtitle}
                    </p>
                </div>
                {/* A plain link, not an XHR: the response is a streamed file and
                    the browser saves it natively. */}
                <div className="pb-export">
                    <a
                        className="btn"
                        // No file before the server has named the month.
                        href={month === '' ? undefined : providerBillingExportUrl({ ...filters(), paid_on_dates: exportDays })}
                        aria-disabled={month === ''}
                        rel="noopener"
                    >
                        <Icon name="sheet" size={16} />
                        {ar.pb_export}
                        {/* The scope of the file, on the control that produces
                            it. Without this the only thing distinguishing a
                            three-day export from a whole month is the filename
                            after it has already downloaded. */}
                        {exportDays.length > 0 && (
                            <span className="pb-export-count">{ar.pb_days_selected(exportDays.length)}</span>
                        )}
                    </a>
                    {exportDays.length > 0 && (
                        <button type="button" className="pb-export-clear" onClick={() => setExportDays([])}>
                            {ar.pb_clear_days}
                        </button>
                    )}
                </div>
            </header>

            {error && <div className="alert alert-error">{error}</div>}

            {/*
              * The month's four figures.
              *
              * Tinted rather than four white boxes: they answer different
              * questions — money, what is owed, volume, what needs a person —
              * and an identical row makes them read as one series.
              *
              * ONE attention figure. There were three — «غير مطابق», «اختلاف
              * حساب الفوترة» and «يحتاج مراجعة» — counting the capture-time
              * state, which never cleared when the account was created or its
              * mailbox corrected; the owner asked for one (2026-10-14). The
              * server decides it and every row says why it is counted.
              */}
            <section className="pb-kpis">
                <article className="pb-kpi pb-kpi-money">
                    <div className="pb-kpi-text">
                        <div className="pb-kpi-label">{ar.pb_total} — {arabicMonth(month)}</div>
                        <strong className="pb-kpi-value pb-ltr">
                            {summary ? `$${formatUsdAmount(summary.total_amount_usd)}` : '—'}
                        </strong>
                    </div>
                    <span className="pb-kpi-icon"><Icon name="coins" size={21} /></span>
                </article>

                {/*
                  * What is still owed, under the same filters as the total.
                  *
                  * Styled as a MONEY card rather than a warning: an unsettled
                  * balance is the ordinary state of a month in progress, and
                  * colouring it as an error would make working normally look
                  * like something had gone wrong.
                  */}
                <button
                    type="button"
                    className={`pb-kpi pb-kpi-money pb-kpi-action${cardIsActive(KPI_SHORTCUTS.remaining) ? ' is-active' : ''}`}
                    onClick={() => shortcutTo(KPI_SHORTCUTS.remaining)}
                    aria-pressed={cardIsActive(KPI_SHORTCUTS.remaining)}
                >
                    <div className="pb-kpi-text">
                        <div className="pb-kpi-label">{ar.pb_remaining}</div>
                        <strong className="pb-kpi-value pb-ltr">
                            {summary ? `$${formatUsdAmount(summary.remaining_amount_usd)}` : '—'}
                        </strong>
                    </div>
                    <span className="pb-kpi-icon"><Icon name="coins" size={21} /></span>
                </button>

                <article className="pb-kpi pb-kpi-count">
                    <div className="pb-kpi-text">
                        <div className="pb-kpi-label">{ar.pb_count}</div>
                        <strong className="pb-kpi-value">{summary?.entry_count ?? '—'}</strong>
                    </div>
                    <span className="pb-kpi-icon"><Icon name="log" size={21} /></span>
                </article>

                <button
                    type="button"
                    className={`pb-kpi pb-kpi-review pb-kpi-action${cardIsActive(KPI_SHORTCUTS.needsReview) ? ' is-active' : ''}`}
                    onClick={() => shortcutTo(KPI_SHORTCUTS.needsReview)}
                    aria-pressed={cardIsActive(KPI_SHORTCUTS.needsReview)}
                >
                    <div className="pb-kpi-text">
                        <div className="pb-kpi-label">{ar.pb_needs_review}</div>
                        <strong className="pb-kpi-value">{summary?.needs_review_count ?? '—'}</strong>
                    </div>
                    <span className="pb-kpi-icon"><Icon name="hourglass" size={21} /></span>
                </button>
            </section>

            <form className="pb-panel" onSubmit={applyFilters}>
                <div className="pb-panel-head">
                    <h2 className="pb-panel-title">
                        <Icon name="filter" size={17} />
                        {ar.pb_filters_title}
                    </h2>
                </div>
                <div className="pb-panel-body">
                    {/* A grid, not a wrapping flex of labels: every control gets
                        the same track and the same 40px box, so the row shares
                        one baseline however wide the viewport is. */}
                    <div className="pb-filters">
                        <div className="pb-field">
                            <label className="pb-field-label" htmlFor="pb-month">{ar.pb_month}</label>
                            <input
                                id="pb-month"
                                type="month"
                                value={month}
                                onChange={(e) => {
                                    setMonth(e.target.value);
                                    // Immediately, not on Apply. The days on
                                    // screen belong to the old month, and a
                                    // selection carried into a different one
                                    // would scope a file to days the operator
                                    // never looked at.
                                    setExportDays([]);
                                }}
                                style={{ direction: 'ltr' }}
                                required
                            />
                        </div>

                        <div className="pb-field">
                            <label className="pb-field-label" htmlFor="pb-mailbox">{ar.pb_billing_account}</label>
                            <input
                                id="pb-mailbox"
                                type="text"
                                value={billingAccount}
                                onChange={(e) => setBillingAccount(e.target.value)}
                                placeholder="bg.6"
                                style={{ direction: 'ltr' }}
                            />
                        </div>

                        {/*
                          * `operation_type` is a WORKSPACE filter: it narrows the
                          * KPIs and the day strip with the table, because it says
                          * which slice of the month is being looked at.
                          */}
                        <div className="pb-field">
                            <label className="pb-field-label" htmlFor="pb-operation">{ar.pb_operation_type}</label>
                            <select
                                id="pb-operation"
                                value={operationType}
                                onChange={(e) => setOperationType(e.target.value)}
                            >
                                <option value="">{ar.pb_all}</option>
                                <option value="billing_account">{ar.pb_op_billing_account}</option>
                                <option value="new_activation">{ar.pb_op_new_activation}</option>
                                <option value="transfer_or_renewal">{ar.pb_op_transfer_or_renewal}</option>
                            </select>
                        </div>

                        {/*
                          * TABLE-ONLY: it narrows the rows and never the KPI
                          * strip — a card that recomputed itself from its own
                          * drilldown would stop describing the month the moment
                          * somebody clicked it.
                          */}
                        <div className="pb-field">
                            <label className="pb-field-label" htmlFor="pb-settlement">{ar.pb_settlement_status}</label>
                            <select
                                id="pb-settlement"
                                value={settlementStatus}
                                onChange={(e) => setSettlementStatus(e.target.value as 'all' | 'unpaid' | 'paid')}
                            >
                                <option value="all">{ar.pb_settlement_all}</option>
                                <option value="unpaid">{ar.pb_settlement_unpaid}</option>
                                <option value="paid">{ar.pb_settlement_paid}</option>
                            </select>
                        </div>

                        {/*
                          * One box over ACC, the mailbox, the login and الرقم.
                          * The server reaches الرقم through BOTH approved
                          * sources in the resolver's own precedence, so what is
                          * typed here finds the row the screen would show.
                          */}
                        <div className="pb-field pb-field-wide">
                            <label className="pb-field-label" htmlFor="pb-search">{ar.pb_search}</label>
                            <input
                                id="pb-search"
                                type="search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={ar.pb_search_placeholder}
                            />
                        </div>

                        <div className="pb-filter-actions">
                            {/*
                              * The attention drilldown. It shares its state with
                              * the KPI card rather than duplicating it, which
                              * is what keeps this from being a second control
                              * that has to agree with the first.
                              */}
                            <label className="pb-inline-check" htmlFor="pb-needs-review">
                                <input
                                    id="pb-needs-review"
                                    type="checkbox"
                                    checked={needsReview}
                                    onChange={(e) => setNeedsReview(e.target.checked)}
                                />
                                {ar.pb_needs_review_only}
                            </label>

                            <button className="btn pb-apply" type="submit" disabled={loading}>
                                <Icon name="search" size={16} />
                                {ar.pb_apply}
                            </button>

                            {/*
                              * Clears the operational filters and KEEPS the
                              * month. The month is where the operator is, not
                              * something they filtered by — resetting it would
                              * answer "show me everything" by quietly changing
                              * which month that is.
                              */}
                            <button
                                className="btn btn-ghost pb-apply"
                                type="button"
                                onClick={clearFilters}
                                disabled={loading}
                            >
                                {ar.pb_clear_filters}
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            {/* The month's days. Each one opens the breakdown and its invoices. */}
            {summary && summary.days.length > 0 && (
                <section className="pb-panel">
                    <div className="pb-panel-head">
                        <div>
                            <h2 className="pb-panel-title">
                                <Icon name="calendar" size={17} />
                                {ar.pb_days}
                            </h2>
                            <p className="pb-panel-sub">{ar.pb_days_hint}</p>
                            {/* Said once, near the control. The tick is small on
                                purpose and an operator who never notices it
                                keeps the whole-month export they already had. */}
                            <p className="pb-panel-sub">{ar.pb_days_pick_hint}</p>
                        </div>
                    </div>

                    <div className="pb-panel-body">
                        <div className="pb-days">
                            <button
                                type="button"
                                className="pb-day-nav"
                                onClick={() => scrollDays(-1)}
                                aria-label={ar.pb_days_prev}
                            >
                                <Icon name="chevron" size={16} />
                            </button>

                            <div className="pb-days-track" ref={daysRef}>
                                {summary.days.map((d) => {
                                    const picked = exportDays.includes(d.date);

                                    /*
                                     * Two controls, because a chip answers two
                                     * questions. The body opens the day's
                                     * breakdown and its invoice images — the
                                     * behaviour this strip already had — and the
                                     * tick chooses whether the day goes in the
                                     * Excel file. Folding them together would
                                     * mean opening a day to read it silently
                                     * rewrote the download.
                                     *
                                     * They are siblings rather than nested: a
                                     * button inside a button is invalid markup
                                     * and browsers do not agree on what it does.
                                     */
                                    return (
                                        <div
                                            key={d.date}
                                            className={'pb-day-wrap' + (picked ? ' pb-day-picked' : '')}
                                        >
                                            <button
                                                type="button"
                                                className={'pb-day' + (selectedDate === d.date ? ' pb-day-on' : '')}
                                                onClick={() => void openDay(d.date)}
                                                title={arabicDate(d.date)}
                                                aria-pressed={selectedDate === d.date}
                                            >
                                                {/* Day AND month.
                                                    The strip groups by `paid_on` and
                                                    `billing_month` is `Y-m` of it by
                                                    construction, so every chip here IS
                                                    inside the month in the heading. It
                                                    was not always: while the strip
                                                    grouped by the invoice `due_date` a
                                                    September workspace legitimately held
                                                    an October date, and a bare `7`
                                                    silently relabelled it.
                                                    The month is kept anyway — a chip is
                                                    read on its own, quoted in a message
                                                    or screenshotted, and repeating it
                                                    costs nothing. The year stays in the
                                                    title for anyone checking. */}
                                                <span className="pb-day-num">{dayAndMonth(d.date)}</span>
                                                <span className="pb-day-total">${formatUsdAmount(d.total_usd)}</span>
                                                <span className="pb-day-count">{d.entry_count}</span>
                                                {/* Has LEVANT paid the SUPPLIER for this
                                                    day — not a Starlink payment state.
                                                    On every card so a month can be
                                                    scanned without opening thirty days,
                                                    which is the whole point for the
                                                    supplier. */}
                                                <span className={'pb-settle-chip' + (d.is_paid ? ' pb-settle-on' : '')}>
                                                    {d.is_paid ? ar.pb_settled : ar.pb_unsettled}
                                                </span>
                                            </button>

                                            <button
                                                type="button"
                                                role="checkbox"
                                                aria-checked={picked}
                                                className="pb-day-pick"
                                                title={`${arabicDate(d.date)} — ${picked ? ar.pb_picked_day : ar.pb_pick_day}`}
                                                aria-label={`${arabicDate(d.date)} — ${picked ? ar.pb_picked_day : ar.pb_pick_day}`}
                                                onClick={() => setExportDays((current) => toggleExportDay(current, d.date))}
                                            >
                                                {picked && <Icon name="check" size={12} />}
                                            </button>
                                        </div>
                                    );
                                })}
                            </div>

                            <button
                                type="button"
                                className="pb-day-nav"
                                onClick={() => scrollDays(1)}
                                aria-label={ar.pb_days_next}
                                style={{ transform: 'scaleX(-1)' }}
                            >
                                <Icon name="chevron" size={16} />
                            </button>
                        </div>

                        {/* What the two numbers on a chip mean, said once. */}
                        <div className="pb-legend">
                            <span className="pb-legend-item">
                                <span className="pb-legend-key">$</span>{ar.pb_legend_amount}
                            </span>
                            <span className="pb-legend-item">
                                <span className="pb-legend-key">#</span>{ar.pb_legend_count}
                            </span>
                            <span className="pb-legend-item">
                                <span className="pb-legend-dot" />{ar.pb_legend_rare}
                            </span>
                        </div>
                    </div>
                </section>
            )}

            {selectedDate && (
                <section className="pb-panel">
                    <div className="pb-panel-head">
                        <h2 className="pb-panel-title">
                            <Icon name="calendar" size={17} />
                            {ar.pb_day_title} {arabicDate(selectedDate)}
                        </h2>
                        {day && day.evidence.count > 0 && (
                            <a className="btn btn-ghost" href={providerBillingArchiveUrl(selectedDate)} rel="noopener">
                                {ar.pb_download_all}
                            </a>
                        )}
                    </div>

                    <div className="pb-panel-body">
                        {dayError && <div className="alert alert-error">{dayError}</div>}
                        {dayLoading && <p className="muted">{ar.loading}</p>}

                        {day && !dayLoading && (
                            <>
                                {/* LEVANT's settlement with the supplier, at the top
                                    of the day because it is the first thing both
                                    audiences look for. `is_paid === null` means the
                                    caller may not be told — a day with no rows in
                                    their scope — so the row is absent rather than
                                    claiming "unpaid". */}
                                {day.settlement.is_paid !== null && (
                                    <div className="pb-settle">
                                        <div className="pb-settle-head">
                                            <Icon name="coins" size={16} />
                                            <span className="pb-settle-label">{ar.pb_settlement_title}</span>
                                            <span className={'pb-settle-state' + (day.settlement.is_paid ? ' pb-settle-on' : '')}>
                                                {day.settlement.is_paid ? ar.pb_settled : ar.pb_unsettled}
                                            </span>
                                        </div>

                                        {day.settlement.is_paid && day.settlement.paid_by && (
                                            <div className="pb-settle-meta">
                                                <span>{ar.pb_settled_by}: {day.settlement.paid_by}</span>
                                                {day.settlement.paid_at && (
                                                    <span>
                                                        {ar.pb_settled_at}:{' '}
                                                        <span className="pb-ltr">
                                                            {day.settlement.paid_at.slice(0, 16).replace('T', ' ')}
                                                        </span>
                                                    </span>
                                                )}
                                            </div>
                                        )}

                                        {/* Admin only. The server refuses the write for
                                            everybody else regardless — this stops the
                                            supplier and Finance being shown a button
                                            that would 403 at them. */}
                                        {canSettleDays && (
                                            <div className="pb-settle-actions">
                                                {settling === null ? (
                                                    <button
                                                        type="button"
                                                        className={day.settlement.is_paid ? 'pb-export-clear' : 'btn btn-ghost'}
                                                        onClick={() => {
                                                            setSettleError(null);
                                                            setSettling(day.settlement.is_paid ? 'revert' : 'pay');
                                                        }}
                                                    >
                                                        {day.settlement.is_paid ? ar.pb_revert_settled : ar.pb_mark_settled}
                                                    </button>
                                                ) : (
                                                    /* The confirmation quotes the SERVER's
                                                       total and count — the same figures
                                                       rendered below — so the person
                                                       confirming sees what they settle.
                                                       They are not sent back: the server
                                                       settles its own authoritative day. */
                                                    <div className="pb-settle-confirm">
                                                        <strong>
                                                            {settling === 'pay'
                                                                ? ar.pb_settle_confirm(arabicDate(selectedDate))
                                                                : ar.pb_revert_confirm(arabicDate(selectedDate))}
                                                        </strong>
                                                        <span className="muted">
                                                            {ar.pb_settle_total}:{' '}
                                                            <span className="pb-ltr">${formatUsdAmount(day.grand_total_usd)}</span>
                                                            {' · '}
                                                            {ar.pb_settle_count}: {day.entry_count}
                                                        </span>
                                                        <div className="pb-settle-buttons">
                                                            <button
                                                                type="button"
                                                                className="btn"
                                                                disabled={settleBusy}
                                                                onClick={() => void applySettlement(settling === 'pay')}
                                                            >
                                                                {settleBusy ? ar.loading : ar.confirm}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="btn btn-ghost"
                                                                disabled={settleBusy}
                                                                onClick={() => setSettling(null)}
                                                            >
                                                                {ar.cancel}
                                                            </button>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {settleError && <div className="alert alert-error">{settleError}</div>}
                                    </div>
                                )}

                                {/* Three measurements, boxed. Loose label/value
                                    pairs in a row read as one sentence. */}
                                <div className="pb-stats">
                                    <div className="pb-stat">
                                        <div>
                                            <div className="pb-stat-label">{ar.pb_day_entries}</div>
                                            <strong className="pb-stat-value">{day.entry_count}</strong>
                                        </div>
                                        <Icon name="log" size={20} />
                                    </div>
                                    <div className="pb-stat">
                                        <div>
                                            <div className="pb-stat-label">{ar.pb_day_distinct}</div>
                                            <strong className="pb-stat-value">{day.distinct_amount_count}</strong>
                                        </div>
                                        <Icon name="hash" size={20} />
                                    </div>
                                    <div className="pb-stat">
                                        <div>
                                            <div className="pb-stat-label">{ar.pb_day_total}</div>
                                            {/* A string from the server. Never
                                                parsed, never re-added. */}
                                            <strong className="pb-stat-value pb-ltr">${formatUsdAmount(day.grand_total_usd)}</strong>
                                        </div>
                                        <Icon name="coins" size={20} />
                                    </div>
                                </div>

                                <div className="pb-split">
                                    <div className="pb-sub">
                                        <div className="pb-sub-head">
                                            <Icon name="chart" size={16} />
                                            {ar.pb_by_amount}
                                        </div>
                                        <table className="pb-mini">
                                            <thead>
                                                <tr>
                                                    <th>{ar.pb_col_amount}</th>
                                                    <th>{ar.pb_col_count}</th>
                                                    <th>{ar.pb_col_subtotal}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {day.amounts.map((row) => (
                                                    <tr key={row.amount_usd}>
                                                        <td className="pb-ltr">${formatUsdAmount(row.amount_usd)}</td>
                                                        <td>{row.count}</td>
                                                        <td className="pb-ltr">
                                                            <strong>${formatUsdAmount(row.subtotal_usd)}</strong>
                                                            {/* A hint, never a rejection: the
                                                                amount is counted and totalled
                                                                exactly like every other. */}
                                                            {row.is_rare && (
                                                                <span
                                                                    className="badge badge-warn"
                                                                    style={{ marginInlineStart: '8px' }}
                                                                >
                                                                    {ar.pb_rare}
                                                                </span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="pb-sub">
                                        <div className="pb-sub-head">
                                            <Icon name="log" size={16} />
                                            {ar.pb_by_billing_account}
                                            <span className="pb-sub-hint">{ar.pb_amount_mix_hint}</span>
                                        </div>
                                        <table className="pb-mini">
                                            <thead>
                                                <tr>
                                                    <th>{ar.pb_col_billing_account}</th>
                                                    <th>{ar.pb_col_count}</th>
                                                    <th>{ar.pb_col_subtotal}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {day.billing_accounts.map((group) => (
                                                    <tr key={group.billing_account}>
                                                        <td className="pb-mono">
                                                            {group.billing_account || ar.pb_bucket_direct}
                                                            {/* The composition, under the account it
                                                                belongs to. A row of small chips rather
                                                                than a second table: one day holds
                                                                several accounts and an account several
                                                                prices, and a card per amount would push
                                                                the evidence below the fold. Scrolls
                                                                sideways when it has to. */}
                                                            {group.amounts.length > 0 && (
                                                                <div className="pb-mix">
                                                                    {group.amounts.map((bucket) => {
                                                                        const on = isSameBucket(
                                                                            amountBucket,
                                                                            group.billing_account,
                                                                            bucket.amount_usd,
                                                                        );

                                                                        return (
                                                                            <button
                                                                                key={bucket.amount_usd}
                                                                                type="button"
                                                                                className={'pb-mix-chip' + (on ? ' pb-mix-on' : '')}
                                                                                aria-pressed={on}
                                                                                title={ar.pb_bucket_open}
                                                                                onClick={() => void openAmountBucket(
                                                                                    group.billing_account,
                                                                                    bucket.amount_usd,
                                                                                )}
                                                                            >
                                                                                {/* The raw string above is the
                                                                                    chip's identity; only the
                                                                                    label is trimmed for reading. */}
                                                                                <span className="pb-ltr">${formatUsdAmount(bucket.amount_usd)}</span>
                                                                                <span className="pb-mix-x">×</span>
                                                                                <span>{bucket.count}</span>
                                                                            </button>
                                                                        );
                                                                    })}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td>{group.entry_count}</td>
                                                        <td className="pb-ltr">
                                                            <strong>${formatUsdAmount(group.subtotal_usd)}</strong>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {/* The rows behind ONE chip.
                                    Under the two breakdowns rather than replacing
                                    them, because the answer to "which twenty" only
                                    means something beside the twenty it came from.
                                    Compact on purpose: ACC, الرقم and the amount are
                                    what identifies a device here — the full ledger row
                                    already exists in the table above. */}
                                {amountBucket && (
                                    <div className="pb-sub" style={{ marginBlockStart: '14px' }}>
                                        <div className="pb-sub-head">
                                            <Icon name="search" size={16} />
                                            {ar.pb_bucket_title(
                                                amountBucket.billingAccount || ar.pb_bucket_direct,
                                                formatUsdAmount(amountBucket.amountUsd),
                                            )}
                                            {bucketRows && (
                                                <span className="pb-sub-hint">
                                                    {ar.pb_bucket_count(
                                                        bucketRows.data.length,
                                                        bucketRows.meta.total,
                                                    )}
                                                </span>
                                            )}
                                            <button
                                                type="button"
                                                className="pb-export-clear pb-bucket-close"
                                                onClick={() => void openAmountBucket(
                                                    amountBucket.billingAccount,
                                                    amountBucket.amountUsd,
                                                )}
                                            >
                                                {ar.pb_bucket_close}
                                            </button>
                                        </div>

                                        <div style={{ padding: '4px 0' }}>
                                            {bucketError && <div className="alert alert-error">{bucketError}</div>}
                                            {bucketLoading && <p className="muted" style={{ padding: '10px 14px' }}>{ar.loading}</p>}

                                            {bucketRows && !bucketLoading && (
                                                bucketRows.data.length === 0 ? (
                                                    <p className="muted" style={{ padding: '10px 14px' }}>
                                                        {ar.pb_bucket_empty}
                                                    </p>
                                                ) : (
                                                    <table className="pb-mini">
                                                        <thead>
                                                            <tr>
                                                                <th>{ar.pb_col_acc}</th>
                                                                <th>{ar.pb_col_account_number}</th>
                                                                <th>{ar.pb_col_amount}</th>
                                                                {/* NOT the payment day: every row in a
                                                                    bucket shares it by construction, so
                                                                    the column would repeat the panel
                                                                    heading thirty times. The operation
                                                                    is what actually differs between two
                                                                    devices at the same price. */}
                                                                <th>{ar.pb_col_operation}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {bucketRows.data.map((row) => (
                                                                <tr key={row.entry_id}>
                                                                    <td className="pb-mono">{row.acc}</td>
                                                                    <td className="pb-mono">{row.account_number ?? '—'}</td>
                                                                    <td className="pb-ltr">${formatUsdAmount(row.amount_usd)}</td>
                                                                    <td>{operationLabel(row.operation_type)}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                )
                                            )}
                                        </div>
                                    </div>
                                )}

                                <div className="pb-sub" style={{ marginBlockStart: '14px' }}>
                                    <div className="pb-sub-head">
                                        <Icon name="image" size={16} />
                                        {ar.pb_evidence}
                                    </div>
                                    <div style={{ padding: '14px' }}>
                                        {/* Finance's own upload, on
                                            `provider-billing.evidence.manage`. The
                                            supplier writes the same rows through the
                                            extension; this exists so a person holding
                                            a screenshot does not need a supplier
                                            credential to file it. */}
                                        {canUploadEvidence && (
                                            <div className="pb-upload">
                                                <label className="btn btn-ghost">
                                                    <Icon name="upload" size={15} />
                                                    {uploadBusy ? ar.pb_uploading : ar.pb_upload}
                                                    <input
                                                        type="file"
                                                        accept="image/jpeg,image/png,image/webp"
                                                        multiple
                                                        disabled={uploadBusy}
                                                        hidden
                                                        onChange={(e) => {
                                                            const files = Array.from(e.target.files ?? []);
                                                            // Reset first: picking the same file
                                                            // twice fires no change event
                                                            // otherwise, and the second attempt
                                                            // looks like a dead button.
                                                            e.target.value = '';
                                                            void uploadEvidence(selectedDate, files);
                                                        }}
                                                    />
                                                </label>
                                                <span className="muted pb-upload-hint">{ar.pb_upload_hint}</span>
                                                {uploadMessage && <span className="pb-upload-msg">{uploadMessage}</span>}
                                            </div>
                                        )}

                                        {day.evidence.items.length === 0 && (
                                            <p className="pb-evidence-empty">{ar.pb_evidence_none}</p>
                                        )}

                                        <div className="pb-evidence">
                                            {day.evidence.items.map((item) => (
                                                <figure key={item.evidence_id} className="pb-shot">
                                                    <a
                                                        href={providerBillingEvidenceUrl(item.evidence_id)}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                    >
                                                        <img
                                                            src={providerBillingEvidenceUrl(item.evidence_id)}
                                                            alt={item.original_name}
                                                        />
                                                    </a>
                                                    <figcaption>{item.original_name}</figcaption>
                                                    <div className="pb-shot-actions">
                                                        <a
                                                            className="btn btn-ghost"
                                                            href={providerBillingEvidenceUrl(item.evidence_id, true)}
                                                            rel="noopener"
                                                        >
                                                            {ar.pb_download}
                                                        </a>
                                                        {canCorrect && (
                                                            <button
                                                                type="button"
                                                                className="btn btn-ghost"
                                                                onClick={() => void withdrawEvidence(item.evidence_id)}
                                                            >
                                                                {ar.pb_withdraw}
                                                            </button>
                                                        )}
                                                    </div>
                                                </figure>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                </section>
            )}

            <section className="pb-panel">
                <div className="pb-panel-head">
                    <h2 className="pb-panel-title">
                        <Icon name="log" size={17} />
                        {ar.pb_table_title}
                    </h2>
                    {meta && <span className="pb-chip">{ar.pb_table_count(meta.total)}</span>}
                </div>

                {loading && <div className="pb-panel-body"><p className="muted">{ar.loading}</p></div>}

                {!loading && entries.length === 0 && (
                    <div className="pb-panel-body"><p className="muted">{ar.pb_empty}</p></div>
                )}

                {!loading && entries.length > 0 && (
                    <div className="pb-table-wrap">
                        <table className="pb-table">
                            <thead>
                                <tr>
                                    {/* The manager's eleven, in their order, then
                                        what LEVANT keeps for itself. The order is a
                                        contract with a person reading this beside a
                                        supplier invoice — the same eleven the XLSX
                                        leads with, so the screen and the file can be
                                        read side by side. */}
                                    <th>{ar.pb_col_acc}</th>
                                    <th>{ar.pb_col_ameen}</th>
                                    <th>{ar.pb_col_amount}</th>
                                    {/* The billing CYCLE's due date — the cycle month
                                        joined to this account's own billing day, both
                                        snapshotted at registration. NOT the legacy
                                        invoice scalar, which is now an internal
                                        column further right. */}
                                    <th>{ar.pb_col_billing_due}</th>
                                    <th>{ar.pb_col_billing_account}</th>
                                    <th>{ar.pb_col_operation}</th>
                                    {/* The cycle being paid for: the month the
                                        provider's own published CURRENT cycle
                                        starts in. Different from شهر التسجيل on
                                        the right, which is where the money is
                                        filed. It was read from the account's
                                        payment ATTEMPT history until that source
                                        was withdrawn. */}
                                    <th>{ar.pb_col_period_month}</th>
                                    <th>{ar.pb_col_account_number}</th>
                                    {/* When the SUPPLIER REGISTERED with LEVANT —
                                        an internal accounting convention, and
                                        deliberately earlier than the Starlink payment
                                        beside it. */}
                                    <th>{ar.pb_col_recorded_at}</th>
                                    <th>{ar.pb_col_supplier_note}</th>
                                    <th>{ar.pb_col_recorded_by}</th>

                                    {/* ---- LEVANT's own, after the manager's ---- */}
                                    <th>{ar.pb_col_provider_paid_at}</th>
                                    <th>{ar.pb_col_paid_on}</th>
                                    {/* The legacy invoice scalar used to sit here
                                        as «استحقاق الفاتورة (قديم)», beside
                                        تاريخ الاستحقاق above. Two columns sharing
                                        the word "استحقاق" and routinely
                                        disagreeing — the legacy one names the
                                        invoice a payment often provably did NOT
                                        settle. There is one operational due date
                                        now; the invoice's own date stays in the
                                        invoice evidence cell, where it reads as
                                        evidence rather than as a rival answer. */}
                                    <th>{ar.pb_col_currency}</th>
                                    {(canCorrect || canDelete) && <th></th>}
                                </tr>
                            </thead>
                            <tbody>
                                {entries.map((entry) => (
                                    <Fragment key={entry.entry_id}>
                                        <tr>
                                            <td className="pb-mono">{entry.acc}</td>
                                            {/* رمز الأمين is a SENSITIVE field: the server
                                                sends null unless the reader holds
                                                `sensitive-fields.view`, which the supplier
                                                deliberately does not. The column stays so
                                                the page has one shape for everybody. */}
                                            <td className="pb-mono">{entry.ameen_code ?? '—'}</td>
                                            <td className="pb-ltr">
                                                <strong>${formatUsdAmount(entry.amount_usd)}</strong>
                                                {entry.is_correction && (
                                                    <span className="badge" style={{ marginInlineStart: '6px' }}>
                                                        {ar.pb_corrected}
                                                    </span>
                                                )}
                                            </td>
                                            <td>
                                                {entry.billing_due_date
                                                    ? arabicDate(entry.billing_due_date)
                                                    : (
                                                        /* No guess. An unresolved cycle has no
                                                           due date, and the badge says which of
                                                           the two it was so an operator is not
                                                           left wondering whether the row is
                                                           simply old. */
                                                        <span
                                                            className="muted"
                                                            /* The server's own sentence, which explains
                                                               WHY rather than naming a code — including
                                                               for historical rows written under the
                                                               withdrawn payment-history rule. */
                                                            title={entry.billing_period_reason_text ?? ar.pb_period_unresolved_hint}
                                                        >
                                                            {entry.billing_period_state === 'unresolved'
                                                                ? ar.pb_period_unresolved
                                                                : '—'}
                                                        </span>
                                                    )}
                                            </td>
                                            <td className="pb-ltr">
                                                {entry.billing_account}
                                                {/* A hand-corrected cycle says so, because a later
                                                    provider observation will NOT overwrite it and
                                                    somebody reading the row should know why. */}
                                                {entry.billing_period_source === 'manual' && (
                                                    <span className="badge" style={{ marginInlineStart: '6px' }}>
                                                        {ar.pb_cycle_source_manual}
                                                    </span>
                                                )}
                                            </td>
                                            {/* A direct account has no mailbox, so the
                                                cell beside this one is legitimately
                                                blank — that is the truthful pairing,
                                                not missing data. */}
                                            <td>{operationLabel(entry.operation_type)}</td>
                                            <td className="pb-ltr">
                                                {entry.billing_period_month
                                                    ? arabicMonth(entry.billing_period_month)
                                                    : <span className="muted">—</span>}
                                            </td>
                                            <td>
                                                {/* The number, and nothing about where it came
                                                    from: whether a LEVANT account stands behind
                                                    it is what the attention line below says, in
                                                    words, when it matters. */}
                                                {entry.account_number ? (
                                                    <strong style={{ direction: 'ltr', display: 'inline-block' }}>
                                                        {entry.account_number}
                                                    </strong>
                                                ) : (
                                                    <span className="muted">{ar.pb_number_missing}</span>
                                                )}
                                            </td>
                                            <td className="pb-ltr">
                                                {entry.recorded_at ? entry.recorded_at.slice(0, 16).replace('T', ' ') : '—'}
                                            </td>
                                            {/* The supplier's own words about this payment. */}
                                            <td className="pb-note-cell" title={entry.supplier_note ?? undefined}>
                                                {entry.supplier_note ?? '—'}
                                            </td>
                                            <td>{entry.recorded_by ?? '—'}</td>

                                            {/* ---- LEVANT's own, after the manager's ---- */}
                                            {/* Starlink's OWN payment instant, when it is
                                                ever known. Labelled apart from تاريخ دفع
                                                المورد above, which is registration: the
                                                supplier registers first and pays half an
                                                hour later, so the two legitimately differ
                                                and must never be read as one. */}
                                            <td className="pb-ltr">
                                                {entry.provider_paid_at
                                                    ? entry.provider_paid_at.slice(0, 16).replace('T', ' ')
                                                    : '—'}
                                            </td>
                                            <td>{entry.provider_paid_on ? arabicDate(entry.provider_paid_on) : '—'}</td>
                                            <td className="pb-ltr">
                                                {entry.provider_currency ?? '—'}
                                                {entry.provider_amount && (
                                                    <span className="muted" style={{ marginInlineStart: '4px' }}>
                                                        {entry.provider_amount}
                                                    </span>
                                                )}
                                            </td>
                                            {(canCorrect || canDelete) && (
                                                <td>
                                                    <div style={{ display: 'flex', gap: '0.35rem' }}>
                                                        {/* A stricter authority than the amount
                                                            correction beside it: restating which
                                                            payment a row IS belongs to Finance and
                                                            Admin, never the supplier. */}
                                                        {canCorrectFully && (
                                                            <button
                                                                className="btn btn-ghost"
                                                                type="button"
                                                                onClick={() => openFullCorrection(entry)}
                                                            >
                                                                {ar.pb_full_correct}
                                                            </button>
                                                        )}
                                                        {canDelete && (
                                                            <button
                                                                className="btn btn-ghost pb-danger"
                                                                type="button"
                                                                onClick={() => openDelete(entry)}
                                                            >
                                                                {ar.pb_delete}
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            )}
                                        </tr>
                                        {/* What this row needs from a person NOW, one server
                                            sentence per reason — the same answer the
                                            «مشاكل تحتاج متابعة» figure counts, so a row can
                                            never read differently from the list it is in. */}
                                        {entry.review_reason_texts.length > 0 && (
                                            <tr className="pb-attention-row">
                                                <td colSpan={LEDGER_COLUMNS + (canCorrect || canDelete ? 1 : 0)}>
                                                    <span className="pb-attention-label">{ar.pb_attention_row}</span>
                                                    <ul className="pb-attention-list">
                                                        {entry.review_reason_texts.map((text) => (
                                                            <li key={text}>{text}</li>
                                                        ))}
                                                    </ul>
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {meta && meta.total > 0 && (
                    <div className="pb-pager">
                        {/* Which slice of the result set is on screen. Computed
                            from the page rather than counted from the rows, so a
                            short last page still reports the right range. */}
                        <span className="pb-pager-range">
                            {ar.pb_range(
                                (meta.current_page - 1) * pageSize + 1,
                                Math.min(meta.current_page * pageSize, meta.total),
                                meta.total,
                            )}
                        </span>

                        {meta.last_page > 1 && (
                            <div className="pb-pages">
                                <button
                                    type="button"
                                    className="pb-page"
                                    disabled={loading || meta.current_page <= 1}
                                    onClick={() => void load(meta.current_page - 1)}
                                    aria-label={ar.pb_prev_page}
                                >
                                    <Icon name="chevron" size={15} />
                                </button>

                                {pageNumbers(meta.current_page, meta.last_page).map((page, i) => (
                                    page === null
                                        // A gap, not a button: there is nothing
                                        // to press and a disabled one invites a
                                        // click that does nothing.
                                        ? <span key={`gap-${i}`} className="pb-page-gap">…</span>
                                        : (
                                            <button
                                                key={page}
                                                type="button"
                                                className={'pb-page' + (page === meta.current_page ? ' pb-page-on' : '')}
                                                disabled={loading || page === meta.current_page}
                                                aria-current={page === meta.current_page ? 'page' : undefined}
                                                onClick={() => void load(page)}
                                            >
                                                {page}
                                            </button>
                                        )
                                ))}

                                <button
                                    type="button"
                                    className="pb-page"
                                    disabled={loading || meta.current_page >= meta.last_page}
                                    onClick={() => void load(meta.current_page + 1)}
                                    aria-label={ar.pb_next_page}
                                    style={{ transform: 'scaleX(-1)' }}
                                >
                                    <Icon name="chevron" size={15} />
                                </button>
                            </div>
                        )}

                        <div className="pb-size">
                            <label htmlFor="pb-size">{ar.pb_page_size}</label>
                            <select
                                id="pb-size"
                                value={pageSize}
                                disabled={loading}
                                onChange={(e) => {
                                    // Back to page 1: the row that was on page 4
                                    // of twenty is not on page 4 of a hundred, so
                                    // holding the page number would land the
                                    // operator somewhere they did not choose.
                                    setPageSize(Number(e.target.value));
                                    void load(1, Number(e.target.value));
                                }}
                            >
                                {PAGE_SIZES.map((size) => (
                                    <option key={size} value={size}>{size}</option>
                                ))}
                            </select>
                        </div>
                    </div>
                )}
            </section>

            {canGenerateInvoices && (
                <section className="card" style={{ marginTop: '1rem' }}>
                    <h2 style={{ marginTop: 0 }}>{ar.pb_inv_title}</h2>
                    <p className="muted">{ar.pb_inv_help}</p>

                    {invError && <div className="alert alert-error">{invError}</div>}

                    {invRejections && invRejections.length > 0 && (
                        <div className="alert alert-error pb-inv-rejections">
                            <p>{ar.pb_inv_incomplete_intro}</p>
                            <ul>
                                {invRejections.map((rej) => (
                                    <li key={rej.entryId}>
                                        <bdi dir="ltr">{rej.accountNumber ?? `#${rej.entryId}`}</bdi>
                                        {' — '}
                                        {invRejectionReason(rej.reason)}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                        <span className="pb-inv-month-pill">{ar.pb_inv_whole_month}</span>

                        {invStatus && (
                            <span className="muted" style={{ direction: 'ltr' }}>
                                {invStatus.period_start} — {invStatus.period_end}
                            </span>
                        )}

                        <button className="btn" type="button" onClick={() => void generateInvoices()} disabled={invBusy}>
                            {invBusy ? ar.pb_inv_generating : ar.pb_inv_generate}
                        </button>
                    </div>

                    <dl style={{ display: 'flex', gap: '1.5rem', flexWrap: 'wrap', marginTop: '1rem' }}>
                        <div>
                            <dt className="muted">{ar.pb_inv_revision}</dt>
                            {/* Null revision is "never generated", which is a
                                different statement from a revision of zero rows. */}
                            <dd>{invStatus?.revision ?? ar.pb_inv_never}</dd>
                        </div>
                        <div>
                            <dt className="muted">{ar.pb_inv_entries}</dt>
                            <dd>{invStatus?.entry_count ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="muted">{ar.pb_inv_files}</dt>
                            <dd>{invStatus?.classification_file_count ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="muted">{ar.pb_inv_total}</dt>
                            <dd style={{ direction: 'ltr' }}>{invStatus?.total_customer_due_usd ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="muted">{ar.pb_inv_unclassified}</dt>
                            <dd>{invStatus?.unclassified_count ?? '—'}</dd>
                        </div>
                        <div>
                            {/* Ledger-wide, and the label says so. */}
                            <dt className="muted">{ar.pb_inv_undated}</dt>
                            <dd>{invStatus?.global_undated_count ?? '—'}</dd>
                        </div>
                    </dl>

                    {/* Read-only finder for already-issued invoices — including
                        the retired half-month (a/b) batches — so Finance can
                        still download an old ZIP without regenerating it. It only
                        reads (`show`), never generates. */}
                    <div style={{ marginTop: '1rem', paddingTop: '1rem', borderTop: '1px solid var(--line)' }}>
                        <h3 style={{ marginTop: 0 }}>{ar.pb_inv_hist_title}</h3>
                        <p className="muted">{ar.pb_inv_hist_help}</p>

                        {histError && <div className="alert alert-error">{histError}</div>}

                        <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                            <label>
                                <span>{ar.pb_inv_hist_month}</span>
                                <input
                                    type="month"
                                    value={histMonth}
                                    onChange={(e) => setHistMonth(e.target.value)}
                                    disabled={histBusy}
                                />
                            </label>
                            <label>
                                <span>{ar.pb_inv_hist_period}</span>
                                <select
                                    value={histPeriod}
                                    onChange={(e) => setHistPeriod(e.target.value as InvoicePeriodIndex)}
                                    disabled={histBusy}
                                >
                                    <option value="m">{ar.pb_inv_whole_month}</option>
                                    <option value="a">{ar.pb_inv_period_a}</option>
                                    <option value="b">{ar.pb_inv_period_b}</option>
                                </select>
                            </label>
                            <button className="btn" type="button" onClick={() => void lookupHistoricalInvoice()} disabled={histBusy || histMonth === ''}>
                                {histBusy ? ar.pb_inv_hist_searching : ar.pb_inv_hist_search}
                            </button>
                        </div>

                        {histSearched && !histBusy && !histError && (
                            histStatus && histStatus.revision !== null && histStatus.batch_id !== null ? (
                                <div style={{ marginTop: '0.75rem' }}>
                                    <p className="muted" style={{ direction: 'ltr' }}>
                                        {histStatus.billing_month} · {histStatus.period_start} — {histStatus.period_end} · {ar.pb_inv_revision} {histStatus.revision} · {histStatus.total_customer_due_usd ?? '—'}
                                    </p>
                                    <a className="btn" href={invoiceDownloadUrl(histStatus.batch_id)}>
                                        {ar.pb_inv_download}
                                    </a>
                                </div>
                            ) : (
                                <p className="muted" style={{ marginTop: '0.75rem' }}>{ar.pb_inv_hist_none}</p>
                            )
                        )}
                    </div>

                    {invResult && (
                        <div style={{ marginTop: '1rem' }}>
                            <p>{invResult.created ? ar.pb_inv_created : ar.pb_inv_reused}</p>

                            {/* A first generation legitimately reports every row
                                as new. Calling that "late additions" would be a
                                statement about a predecessor that never existed. */}
                            {!invResult.has_previous_revision ? (
                                <p className="muted">{ar.pb_inv_first}</p>
                            ) : (
                                <>
                                    <h3>{ar.pb_inv_changes}</h3>
                                    <ul>
                                        <li>{ar.pb_inv_new}: {invResult.diff.new.length}</li>
                                        <li>{ar.pb_inv_removed}: {invResult.diff.removed.length}</li>
                                        <li>{ar.pb_inv_billing_changed}: {invResult.diff.billing_changed.length}</li>
                                        <li>{ar.pb_inv_master_changed}: {invResult.diff.master_data_changed.length}</li>
                                    </ul>
                                </>
                            )}

                            <a className="btn" href={invoiceDownloadUrl(invResult.batch_id)}>
                                {ar.pb_inv_download}
                            </a>
                        </div>
                    )}
                </section>
            )}

            {deleting && (
                <div className="card" style={{ marginTop: '1rem' }}>
                    <h2 style={{ marginTop: 0 }}>{ar.pb_delete_title}</h2>
                    {/* Names the row. A confirmation that does not say WHICH
                        record is about to go is one people click through. */}
                    <p className="muted">{ar.pb_delete_confirm}</p>
                    <p>
                        <strong style={{ direction: 'ltr', display: 'inline-block' }}>{deleting.acc}</strong>
                        <span style={{ marginInlineStart: '10px', direction: 'ltr', display: 'inline-block' }}>
                            {'$'}{formatUsdAmount(deleting.amount_usd)}
                        </span>
                    </p>

                    {deleteError && <div className="alert alert-error">{deleteError}</div>}

                    <label style={{ display: 'block', maxWidth: '420px' }}>
                        <span className="muted" style={{ fontSize: '12px', display: 'block' }}>
                            {ar.pb_delete_reason}
                        </span>
                        <input
                            type="text"
                            value={deleteReason}
                            onChange={(e) => setDeleteReason(e.target.value)}
                            style={{ width: '100%' }}
                        />
                    </label>

                    <div style={{ display: 'flex', gap: '0.5rem', marginBlockStart: '0.75rem' }}>
                        {/* Confirm is NOT a submit inside a form: nothing in this
                            card fires on Enter. */}
                        <button
                            className="btn btn-danger"
                            type="button"
                            disabled={deleteBusy}
                            onClick={() => { void submitDelete(); }}
                        >
                            {ar.pb_delete_submit}
                        </button>
                        <button
                            className="btn btn-ghost"
                            type="button"
                            disabled={deleteBusy}
                            onClick={() => setDeleting(null)}
                        >
                            {ar.pb_delete_cancel}
                        </button>
                    </div>
                </div>
            )}

            {fullCorrecting && (
                <div className="card" style={{ marginTop: '1rem' }}>
                    <h2 style={{ marginTop: 0 }}>{ar.pb_full_correct}</h2>
                    <p className="muted">{ar.pb_full_correct_hint}</p>

                    {fullError && <div className="alert alert-error">{fullError}</div>}

                    <form onSubmit={submitFullCorrection}>
                        <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                            {([
                                ['acc', ar.pb_fc_acc, 'ltr'],
                                ['billing_account', ar.pb_fc_billing_account, 'ltr'],
                                ['amount_usd', ar.pb_fc_amount, 'ltr'],
                                ['supplier_note', ar.pb_fc_note, 'rtl'],
                                ['due_date', ar.pb_fc_due_date, 'ltr'],
                            ] as const).map(([field, label, dir]) => (
                                <label key={field}>
                                    <span className="muted" style={{ fontSize: '12px', display: 'block' }}>{label}</span>
                                    <input
                                        type="text"
                                        value={(fullFields[field] ?? '') as string}
                                        onChange={(e) => setFullFields({ ...fullFields, [field]: e.target.value })}
                                        style={{ direction: dir }}
                                    />
                                </label>
                            ))}

                            <label>
                                <span className="muted" style={{ fontSize: '12px', display: 'block' }}>
                                    {ar.pb_fc_operation}
                                </span>
                                <select
                                    value={(fullFields.operation_type ?? '') as string}
                                    onChange={(e) => setFullFields({ ...fullFields, operation_type: e.target.value })}
                                >
                                    <option value="">—</option>
                                    <option value="billing_account">{ar.pb_op_billing_account}</option>
                                    <option value="new_activation">{ar.pb_op_new_activation}</option>
                                    <option value="transfer_or_renewal">{ar.pb_op_transfer_or_renewal}</option>
                                </select>
                            </label>

                            {/* تاريخ دفع المورد — one of the manager's eleven columns,
                                and a registration timestamp can itself be typed
                                wrongly. Correcting it does NOT refile the money:
                                paid_on below is what the day cards group by. */}
                            <label>
                                <span className="muted" style={{ fontSize: '12px', display: 'block' }}>
                                    {ar.pb_fc_recorded_at}
                                </span>
                                <input
                                    type="text"
                                    value={(fullFields.recorded_at ?? '') as string}
                                    onChange={(e) => setFullFields({ ...fullFields, recorded_at: e.target.value })}
                                    style={{ direction: 'ltr' }}
                                />
                            </label>

                            {/* The day the supplier PAID. The filing month follows it
                                server-side, so the two halves of that fact cannot be
                                made to disagree from here. */}
                            <label title={ar.pb_fc_paid_on_hint}>
                                <span className="muted" style={{ fontSize: '12px', display: 'block' }}>
                                    {ar.pb_fc_paid_on}
                                </span>
                                <input
                                    type="date"
                                    value={(fullFields.paid_on ?? '') as string}
                                    onChange={(e) => setFullFields({ ...fullFields, paid_on: e.target.value })}
                                    style={{ direction: 'ltr' }}
                                />
                            </label>

                            {/* The cycle START. The cycle month is derived from it and
                                the correction is recorded as manual, so a later provider
                                reading will not overwrite it silently. */}
                            <label title={ar.pb_fc_cycle_start_hint}>
                                <span className="muted" style={{ fontSize: '12px', display: 'block' }}>
                                    {ar.pb_fc_cycle_start}
                                </span>
                                <input
                                    type="date"
                                    value={(fullFields.billing_cycle_start ?? '') as string}
                                    onChange={(e) => setFullFields({ ...fullFields, billing_cycle_start: e.target.value })}
                                    style={{ direction: 'ltr' }}
                                />
                            </label>

                            <label style={{ flex: '1 1 240px' }}>
                                <span className="muted" style={{ fontSize: '12px', display: 'block' }}>{ar.pb_reason}</span>
                                <input
                                    type="text"
                                    value={fullReason}
                                    onChange={(e) => setFullReason(e.target.value)}
                                    style={{ width: '100%' }}
                                />
                            </label>

                            <button className="btn" type="submit" disabled={fullBusy}>
                                {fullBusy ? ar.pb_saving : ar.pb_save_correction}
                            </button>
                            <button
                                className="btn btn-ghost"
                                type="button"
                                onClick={() => setFullCorrecting(null)}
                                disabled={fullBusy}
                            >
                                {ar.cancel}
                            </button>
                        </div>
                    </form>
                </div>
            )}

        </AppShell>
    );
}
