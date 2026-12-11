import { api } from './client';
import { bucketQuery, type AmountBucket } from './providerBillingBucketContract';
import { providerBillingExportQuery } from './providerBillingExportContract';

/**
 * The provider billing ledger — what Starlink actually cost us, by month.
 *
 * The amount-only correction used to live here too. It is gone from the SPA:
 * full correction can restate the amount along with everything else, and two
 * correction buttons side by side asked the operator to know which authority
 * they were exercising before they had read either dialog.
 *
 * The SERVER endpoint it called is deliberately still there. The supplier holds
 * `provider-billing.correct` and reaches it through the API inside their own
 * scope, so deleting it as UI cleanup would have withdrawn an authority nobody
 * decided to withdraw.
 */

export type ProviderBillingAttribution =
    | 'attributed' | 'pending' | 'unavailable' | 'conflict' | 'legacy';

/** One Starlink invoice, exactly as the provider stated it. */
export interface ProviderBillingInvoice {
    number: string;
    /** A COMPLETE date. Never a day number — an October invoice is not a September one. */
    due_date: string | null;
    /** Relative to the month the payment was recorded in. */
    period: 'previous' | 'current' | 'later' | null;
    /** The invoice's own total, never a share of the payment. Not for summing. */
    invoice_total: string | null;
    currency: string | null;
}

export interface ProviderBillingEntry {
    entry_id: string;
    /** The ACC as captured, not the account's current one. */
    acc: string;
    /** A decimal string. Never parse it into a number for display or totals. */
    amount_usd: string;
    due_date: string | null;
    /**
     * رمز الأمين — SENSITIVE. Null unless the reader holds
     * `starlink-accounts.sensitive-fields.view`, which the supplier
     * deliberately does not; the column exists for everybody, its value does
     * not.
     */
    ameen_code: string | null;
    /**
     * The billing CYCLE this payment is for: the month the provider's own
     * published CURRENT cycle starts in, read at registration.
     *
     * It came from the account's payment ATTEMPT history once — the oldest
     * failure after the last success — and that source is withdrawn. Rows
     * carrying its reason codes are history and are not repaired.
     *
     * Distinct from `billing_month`, which is the month the money is FILED
     * under, and from `due_date`, the legacy invoice scalar.
     */
    billing_period_month: string | null;
    /** The cycle START date, which is the operational due date. Stored once. */
    billing_due_date: string | null;
    /** `resolved` | `unresolved` — never inferred from a null month. */
    billing_period_state: 'resolved' | 'unresolved' | null;
    billing_period_reason: string | null;
    /**
     * What this row needs from a person NOW, and how to say it.
     *
     * The server's current answer (`ProviderBillingAttention`) — the same one
     * the «مشاكل تحتاج متابعة» figure counts and `needs_review` opens, so a row
     * cannot read differently from the list it is in. One sentence per code,
     * in order, written by the server; the page shows the sentences and never
     * the codes, and never a provider string.
     */
    review_reasons: string[];
    review_reason_texts: string[];
    billing_period_reason_text: string | null;
    /** `provider_cycle` | `manual` | null. A human's answer outranks a later machine one. */
    billing_period_source: string | null;
    billing_day_of_month: number | null;
    /**
     * NULL for a direct capture, which has no mailbox by contract.
     *
     * The type said `string` and was wrong about every direct row. It surfaced
     * with the per-account amount buckets, where the empty-mailbox chip opens
     * exactly those rows.
     */
    billing_account: string | null;
    billing_month: string;
    /**
     * The estate's business number for this ACC — `453`, `M204` — or null.
     * Shown as a number only: whether a LEVANT account stands behind it is
     * what `review_reasons` says, in words.
     */
    account_number: string | null;
    /** Which Starlink invoice(s) this payment settled, and how sure we are. */
    /**
     * The day the SUPPLIER PAID — what the row is filed under and what the day
     * cards group by. `due_date` is the INVOICE's date and may be months
     * earlier; `recorded_at` is when it was typed in. Three different facts.
     */
    provider_paid_on: string | null;
    provider_paid_at: string | null;
    invoice_attribution: ProviderBillingAttribution;
    /** A machine-readable reason from the server's allow-list, or null. */
    invoice_attribution_note: string | null;
    invoices: ProviderBillingInvoice[];
    invoice_count: number;
    /** True when the linked invoices fall on more than one due date. */
    has_multiple_invoice_dates: boolean;
    provider_currency: string | null;
    provider_amount: string | null;
    recorded_at: string | null;
    recorded_by: string | null;
    is_correction: boolean;
    correction_reason: string | null;
    /** Free text the supplier optionally typed with the payment. May be null. */
    supplier_note: string | null;
    /** `billing_account` | `new_activation` | `transfer_or_renewal`, or null for history. */
    operation_type: string | null;
    /** The Starlink login the capture was made from. Audit identity, not a mailbox. */
    provider_login: string | null;
}

export interface ProviderBillingPage {
    data: ProviderBillingEntry[];
    meta: { current_page: number; last_page: number; total: number };
}

export interface ProviderBillingSummary {
    total_amount_usd: string;
    entry_count: number;
    /**
     * «مشاكل تحتاج متابعة»: every row that needs a person NOW, counted once
     * however many reasons it carries — exactly the rows `needs_review` opens.
     *
     * The only attention figure. `unmatched_count` and `review_count` counted
     * the capture-time state, never cleared, and were removed (2026-10-14).
     */
    needs_review_count: number;
    /**
     * المبلغ المتبقي للدفع — what LEVANT still owes the supplier this month.
     *
     * Settlement is per DAY, not per entry: a row is outstanding when its own
     * `paid_on` day carries no live settlement, so marking a day paid drops
     * every row on it out of this figure at once. `total_amount_usd` does not
     * move — the money was still recorded.
     *
     * Server-computed in integer cents, deliberately: the day strip sums money
     * the same way, and an operator checks one against the other.
     */
    remaining_amount_usd: string;
    /** The days in the month that carry money, under the same filters. */
    days: ProviderBillingDaySummary[];
    /**
     * The month these figures cover. When the page asks with no month the
     * server answers with the CURRENT business month, and the page adopts it —
     * the ledger's calendar is the server's (`timezone`), never the browser's.
     */
    month: string;
    /** The provider-billing business timezone the days are in. */
    timezone: string;
}

export interface ProviderBillingFilters {
    month: string;
    billing_account?: string;
    acc?: string;
    /**
     * Narrow the TABLE to rows that still need a person.
     *
     * The server reads it on the entries route alone, so the KPIs, the day
     * strip and the manager's XLSX keep describing the whole month even while
     * this is on. Sending it elsewhere is harmless and is not relied on.
     */
    needs_review?: boolean;
    /**
     * WORKSPACE filters: they narrow the KPIs, the day strip and the export
     * along with the table, because they describe which slice of the month the
     * operator is looking at.
     */
    operation_type?: string;
    /**
     * One search box over ACC, the billing mailbox, the login and الرقم — which
     * is resolved rather than stored, so the server reaches both of its
     * approved sources. `acc` above is the older, ACC-only parameter and still
     * works.
     */
    search?: string;
    /**
     * TABLE-ONLY, like `needs_review`: the drilldown behind the remaining
     * card. Sent on the entries request alone, so a card click can never
     * recompute the strip it was clicked from.
     */
    settlement_status?: 'all' | 'unpaid' | 'paid';
    page?: number;
    /** Rows per page. Bounded server-side to the same short list the UI offers. */
    per_page?: number;
    /**
     * Payment days (`YYYY-MM-DD`) the EXPORT is narrowed to. Empty = whole month.
     *
     * Read by `providerBillingExportUrl` and by nothing else — `params()` below
     * deliberately ignores it, so the table and the KPI reads cannot carry it
     * even by accident. Picking days scopes a file, not the page.
     */
    paid_on_dates?: string[];
}

const params = (filters: ProviderBillingFilters): Record<string, string | number> => {
    // An empty month is sent as nothing: the server then names the current
    // business month itself (summary only — every other call carries one).
    const out: Record<string, string | number> = filters.month === '' ? {} : { month: filters.month };
    if (filters.billing_account) out.billing_account = filters.billing_account;
    if (filters.acc) out.acc = filters.acc;
    if (filters.operation_type) out.operation_type = filters.operation_type;
    if (filters.search) out.search = filters.search;
    if (filters.page) out.page = filters.page;
    if (filters.per_page) out.per_page = filters.per_page;
    return out;
};

export async function fetchProviderBillingEntries(
    filters: ProviderBillingFilters,
): Promise<ProviderBillingPage> {
    /*
     * The queue drilldowns are added HERE and not in `params()`, which the
     * summary and the export also use — the same split the server makes, for
     * the same reason. `paid_on_dates` is kept out of both already.
     *
     * `needs_review` joined them: it was in `params()`, so the summary and the
     * XLSX were sent a parameter neither endpoint reads. Harmless while the
     * server keeps the split structurally, and exactly the sort of thing that
     * stops being harmless the day somebody moves one key in `filters()`.
     */
    const query: Record<string, string | number> = { ...params(filters) };
    // Only ever '1'. The server tests for exactly that, so a stray value
    // cannot half-enable the queue.
    if (filters.needs_review) query.needs_review = '1';
    if (filters.settlement_status && filters.settlement_status !== 'all') {
        query.settlement_status = filters.settlement_status;
    }

    const { data } = await api.get<ProviderBillingPage>('/api/accounts/provider-billing/entries', {
        params: query,
    });
    return data;
}

export async function fetchProviderBillingSummary(
    filters: ProviderBillingFilters,
): Promise<ProviderBillingSummary> {
    const { data } = await api.get<ProviderBillingSummary>('/api/accounts/provider-billing/summary', {
        params: params(filters),
    });
    return data;
}


/** The business fields a full correction may change. */
export interface ProviderBillingCorrectableFields {
    acc?: string;
    billing_account?: string | null;
    operation_type?: string | null;
    amount_usd?: string;
    supplier_note?: string | null;
    recorded_at?: string;
    paid_on?: string;
    due_date?: string;
    /** The cycle START date. The month is derived server-side, never sent. */
    billing_cycle_start?: string;
}

/**
 * تصحيح كامل — correct a row's business fields.
 *
 * A different endpoint from the amount correction above because it carries a
 * different authority: `provider-billing.correct` AND an unrestricted view
 * scope AND fresh 2FA. Only the fields being changed are sent.
 *
 * `billing_month` and `billing_period_month` are absent from the payload by
 * design: they are derived from `paid_on` and the cycle start, so the two
 * halves of each fact cannot be made to disagree from here.
 */
export async function fullyCorrectProviderBillingEntry(
    entryId: string,
    changes: ProviderBillingCorrectableFields,
    reason: string,
): Promise<void> {
    await api.post(`/api/accounts/provider-billing/entries/${entryId}/full-corrections`, {
        changes,
        reason,
    });
}

/**
 * Remove one entry from the active ledger.
 *
 * Genuinely gone from every product surface — the table, the monthly and daily
 * totals, and the export. The server keeps the row marked with who removed it
 * and why, because a financial record that vanished would take its own audit
 * trail with it; nothing about that is the caller's business here.
 */
export async function deleteProviderBillingEntry(
    entryId: string,
    reason: string,
): Promise<void> {
    await api.delete(`/api/accounts/provider-billing/entries/${entryId}`, {
        data: { reason },
    });
}

/**
 * The export URL, for a plain navigation rather than an XHR.
 *
 * The response is a streamed .xlsx; fetching it through axios would buffer the
 * whole file in memory and then need a synthetic anchor to save it. Letting the
 * browser follow the link keeps the download native, and the session cookie
 * carries the authorization exactly as it does for every other page.
 */
export function providerBillingExportUrl(filters: ProviderBillingFilters): string {
    const query = providerBillingExportQuery(params(filters), filters.paid_on_dates ?? []);

    return `/api/accounts/provider-billing/export?${query}`;
}

/* -------------------------------------------------------------------------
 * The day: حسبة اليوم, and the invoices proving it
 * ---------------------------------------------------------------------- */

/**
 * Every money field below is a STRING and stays one.
 *
 * The server computes these in integer cents and formats them exactly. Parsing
 * one into a JavaScript number to add or display it reintroduces binary
 * floating point into a ledger — `115.00 * 100` is not always 11500 — so the
 * types say `string` and nothing here does arithmetic.
 */
export interface ProviderBillingAmountRow {
    amount_usd: string;
    count: number;
    subtotal_usd: string;
    /** A review hint from the server. Never computed here, never a rejection. */
    is_rare: boolean;
}

export interface ProviderBillingMailboxRow {
    /** The historical snapshot the entry was captured under. */
    billing_account: string;
    entry_count: number;
    subtotal_usd: string;
    amounts: Omit<ProviderBillingAmountRow, 'is_rare'>[];
}

export interface ProviderBillingEvidenceItem {
    evidence_id: string;
    original_name: string;
    mime: string;
    bytes: number;
    sha256: string;
    uploaded_at: string | null;
    uploaded_by: string | null;
}

export interface ProviderBillingDay {
    date: string;
    entry_count: number;
    distinct_amount_count: number;
    grand_total_usd: string;
    amounts: ProviderBillingAmountRow[];
    billing_accounts: ProviderBillingMailboxRow[];
    evidence: { count: number; items: ProviderBillingEvidenceItem[] };
    settlement: ProviderBillingDaySettlement;
}

/** One row of the month's day list, from the summary endpoint. */
export interface ProviderBillingDaySummary {
    date: string;
    entry_count: number;
    total_usd: string;
    /** Has LEVANT paid the SUPPLIER for this day? Not a Starlink payment. */
    is_paid: boolean;
}

/**
 * LEVANT's settlement with the supplier for one day.
 *
 * Deliberately not near any provider field. `is_paid` is `null` — neither true
 * nor false — when the caller may not be told: a day holding no rows they can
 * see is a day whose settlement would confirm somebody else's billing.
 */
export interface ProviderBillingDaySettlement {
    is_paid: boolean | null;
    paid_at: string | null;
    paid_by: string | null;
}

export async function fetchProviderBillingDay(
    date: string,
    filters: Omit<ProviderBillingFilters, 'month' | 'page'>,
): Promise<ProviderBillingDay> {
    const params: Record<string, string> = { date };
    if (filters.billing_account) params.billing_account = filters.billing_account;
    // Workspace filters: the day strip describes the same slice as the table.
    if (filters.operation_type) params.operation_type = filters.operation_type;
    if (filters.search) params.search = filters.search;
    if (filters.acc) params.acc = filters.acc;

    const { data } = await api.get<ProviderBillingDay>('/api/accounts/provider-billing/daily', { params });
    return data;
}

/**
 * The rows behind one amount bucket of one Billing Account, on the open day.
 *
 * A server read, not a filter over the loaded table: the ledger is paginated,
 * so a mailbox holding sixty-six entries would otherwise be "explained" from
 * whichever twenty-five rows happened to be in memory.
 *
 * `billing_account` is always SENT, even empty — that is the direct-capture
 * bucket, and the server tells an empty value apart from an absent one.
 */
export async function fetchProviderBillingBucket(
    date: string,
    bucket: AmountBucket,
    filters: {
        operation_type?: string;
        search?: string;
        acc?: string;
        page?: number;
        per_page?: number;
    },
): Promise<ProviderBillingBucketPage> {
    const { data } = await api.get<ProviderBillingBucketPage>(
        `/api/accounts/provider-billing/daily/entries?${bucketQuery(date, bucket, filters)}`,
    );
    return data;
}

export interface ProviderBillingBucketPage {
    data: ProviderBillingEntry[];
    meta: {
        current_page: number;
        last_page: number;
        total: number;
        /** What the server resolved, canonically — the amount as the chip prints it. */
        bucket: { billing_account: string | null; amount_usd: string };
    };
}

/**
 * Declare that LEVANT has paid the supplier for this day, or undo it.
 *
 * The client sends only the DATE. The total and count shown in the confirmation
 * are not sent and would not be read — the server settles its own authoritative
 * day, and a browser-supplied figure is not settlement evidence.
 */
export async function settleProviderBillingDay(
    date: string,
    paid: boolean,
): Promise<ProviderBillingDaySettlement> {
    const suffix = paid ? '' : '/revert';
    const { data } = await api.post<{ settlement: ProviderBillingDaySettlement }>(
        `/api/accounts/provider-billing/days/${date}/settlement${suffix}`,
    );
    return data.settlement;
}

export async function withdrawProviderBillingEvidence(evidenceId: string, reason: string): Promise<void> {
    await api.post(`/api/accounts/provider-billing/evidence/${evidenceId}/withdraw`, { reason });
}

/**
 * The image itself, as a URL the browser fetches with the session cookie.
 *
 * A plain `<img src>` rather than an XHR into a blob: the bytes are private and
 * authorised per request by the same session that loaded the page, and pulling
 * a megabyte of JPEG through axios to build an object URL buys nothing.
 */
export function providerBillingEvidenceUrl(evidenceId: string, download = false): string {
    const suffix = download ? '?download=1' : '';
    return `/api/accounts/provider-billing/evidence/${evidenceId}/file${suffix}`;
}

/** The day's images as one ZIP — a navigation, so the browser saves it natively. */
export function providerBillingArchiveUrl(date: string): string {
    return `/api/accounts/provider-billing/evidence-archive?date=${encodeURIComponent(date)}`;
}

export interface ProviderBillingEvidenceUploadResult {
    date: string;
    outcome: 'uploaded' | 'failed';
    /** How many images were accepted and written — a COUNT, not the rows. */
    stored: number;
    /** Bytes already held for this date; the same file twice is one row, not an error. */
    duplicates: number;
    /** Per-file refusals, by position in the batch. There is no `message`: the
        code is the contract and the Arabic wording belongs to the client. */
    failed: Array<{ index: number; code: string }>;
    /** The date's full list after the upload — a flat list, not a paged envelope. */
    evidence: ProviderBillingEvidenceItem[];
}

/**
 * Finance's own upload of a day's invoice images.
 *
 * The supplier's extension writes the same rows through its own capture route;
 * this exists because the supplier is not the only person who ever holds a
 * screenshot, and asking finance to log into the extension to file one would
 * mean issuing them a supplier credential.
 *
 * `multipart/form-data`, deliberately unset here: the browser has to add the
 * boundary itself, and naming the header without one produces a body no server
 * can parse.
 */
export async function uploadProviderBillingEvidence(
    date: string,
    files: File[],
): Promise<ProviderBillingEvidenceUploadResult> {
    const body = new FormData();
    body.append('evidence_date', date);
    files.forEach((file) => body.append('images[]', file));

    const { data } = await api.post<ProviderBillingEvidenceUploadResult>(
        '/api/accounts/provider-billing/evidence',
        body,
    );
    return data;
}

/**
 * A billing period: one of the two legacy halves (`a` / `b`) of a month, or
 * the whole month (`m`). New exports use `m`; `a`/`b` remain so the already
 * generated half-month invoices stay downloadable.
 */
export type InvoicePeriodIndex = 'a' | 'b' | 'm';

/**
 * One account the whole-month export refused to price, with why.
 *
 * The month-end ratio invoice rejects the ENTIRE ZIP when any non-free,
 * applicable row cannot be priced (no supplier baseline, no sell price, a
 * negative or unresolved supplier amount, an unresolved plan, a configuration
 * account). Finance fixes the named accounts and exports again — a partial
 * invoice is never issued.
 */
export interface InvoicePopulationRejection {
    entryId: number;
    accountNumber: string | null;
    reason: string;
}

/**
 * What changed since the previous revision, kept in four buckets.
 *
 * Finance acts differently on each, which is why the server does not collapse
 * them into "something changed": a NEW row is a late supplier payment, BILLING
 * CHANGED is a conversation with the supplier about money, and MASTER DATA
 * CHANGED is an ownership question for whoever moved the device — the money did
 * not move at all.
 */
export interface InvoiceDiffSummary {
    new: number[];
    removed: number[];
    billing_changed: number[];
    master_data_changed: number[];
    total_changes: number;
}

export interface InvoiceGenerationResult {
    created: boolean;
    /**
     * False on a first generation.
     *
     * With no predecessor every row is legitimately "new", so a page that
     * rendered the diff as late additions would be announcing them against an
     * invoice that has never existed.
     */
    has_previous_revision: boolean;
    batch_id: number;
    billing_month: string;
    period_index: InvoicePeriodIndex;
    period_start: string;
    period_end: string;
    split_day_used: number;
    revision: number;
    entry_count: number;
    unclassified_count: number;
    classification_file_count: number;
    total_customer_due_usd: string;
    zip_sha256: string;
    /** Ledger-wide, NOT this month's. See the server for why. */
    global_undated_count: number;
    diff: InvoiceDiffSummary;
}

/** Null revision means the period has never been generated, not that it is empty. */
export interface InvoicePeriodStatus {
    billing_month: string;
    period_index: InvoicePeriodIndex;
    period_start: string;
    period_end: string;
    split_day: number;
    /** The latest batch's id for this period, for download; null if never generated. */
    batch_id: number | null;
    revision: number | null;
    generated_at: string | null;
    entry_count: number | null;
    unclassified_count: number | null;
    classification_file_count: number | null;
    total_customer_due_usd: string | null;
    global_undated_count: number;
}

/**
 * The latest revision of a period, without generating one.
 *
 * With no arguments it reads the CURRENT business month's whole-month status
 * (the server pins the month). An explicit month + index reads a historical
 * batch — including the retired a/b halves — for the download panel, never
 * regenerating it.
 */
export async function fetchInvoicePeriodStatus(
    billingMonth?: string,
    periodIndex?: InvoicePeriodIndex,
): Promise<InvoicePeriodStatus> {
    const params: Record<string, string> = {};
    if (billingMonth !== undefined) params.billing_month = billingMonth;
    if (periodIndex !== undefined) params.period_index = periodIndex;
    const { data } = await api.get<InvoicePeriodStatus>('/api/accounts/provider-billing/invoices', { params });

    return data;
}

/**
 * Generate the CURRENT business month's whole-month invoices.
 *
 * The action takes NO inputs: the server pins the month (Europe/Istanbul) at
 * request start and the period is always the whole month. It deliberately sends
 * no `billing_month` / `period_index` — the server refuses them by name — so a
 * stale tab's ledger month or an old half-month picker can never generate an
 * old month or a half-month invoice.
 */
export async function generateCurrentMonthInvoices(): Promise<InvoiceGenerationResult> {
    const { data } = await api.post<InvoiceGenerationResult>('/api/accounts/provider-billing/invoices', {});

    return data;
}

/** The archive lives on a private disk; this is the only way to it. */
export function invoiceDownloadUrl(batchId: number): string {
    return `/api/accounts/provider-billing/invoices/${batchId}/download`;
}

/**
 * The split policy, and when a change to it starts applying.
 *
 * `next_effective_month` is returned explicitly because the one thing an
 * operator gets wrong here is the timing: a change made on the 20th governs the
 * month AFTER this one, never the one they are looking at.
 */
export interface InvoiceSettings {
    current_month: string;
    current_split_day: number;
    next_effective_month: string;
    next_split_day: number;
    /** Next month has been generated, so its boundary is fixed and uneditable. */
    next_month_anchored: boolean;
}

export async function fetchInvoiceSettings(): Promise<InvoiceSettings> {
    const { data } = await api.get<InvoiceSettings>('/api/accounts/provider-billing/invoice-settings');

    return data;
}

/**
 * No month is sent, and there is no parameter for one.
 *
 * The server derives it from its own clock. A client able to name it could
 * schedule an arbitrary future policy, or redefine a month somebody is already
 * invoicing.
 */
export async function updateInvoiceSettings(splitDay: number): Promise<InvoiceSettings> {
    const { data } = await api.post<InvoiceSettings>('/api/accounts/provider-billing/invoice-settings', {
        split_day: splitDay,
    });

    return data;
}
