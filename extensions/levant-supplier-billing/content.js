/**
 * The supplier's panel: one number to type, and an unmissable state.
 *
 * The owner's requirement is that this is hard to forget, and the anti-
 * requirement is that it does not nag. So there is no alert, no toast and no
 * timer — a single fixed panel that is loud when the selected account has not
 * been recorded and quiet when it has.
 *
 * ## What is automatic and what is not
 *
 * Automatic: the selected ACC, the signed-in billing mailbox, the due date, the
 * provider currency. All of it is read from the provider's own API for the
 * exact account the page selected.
 *
 * Manual, and deliberately the only manual field: the USD amount. The supplier
 * pays invoices denominated in several currencies from one login — the capture
 * that produced this feature held ARS, EUR and PHP side by side — so converting
 * a provider amount and calling it our cost would be inventing a number. The
 * person who paid types what LEVANT should record.
 *
 * ## No secret lives here
 *
 * This file ships to a supplier who unzips it. It contains no token, no bot
 * credential and no Starlink cookie. Authorization is a per-person pairing
 * token in `chrome.storage.local`, minted by LEVANT and revocable per person.
 */
(() => {
  'use strict';

  const KEY_BASE = 'levant_base_url';
  const KEY_TOKEN = 'levant_token';

  const S = {
    title: 'تسجيل الفوترة',
    noSelection: 'لم يتم تحديد حساب بعد — افتح حسابًا من القائمة',
    notPaired: 'غير مربوط — افتح إعدادات الإضافة واربطها',
    unrecorded: 'لم يُسجَّل بعد',
    recorded: 'تم التسجيل',
    amount: 'المبلغ بالدولار',
    record: 'تسجيل في LEVANT',
    recording: 'جارٍ التسجيل…',
    acc: 'الحساب',
    dragHint: 'اسحب لتحريك اللوحة',
    operation: 'نوع العملية',
    operationPlaceholder: 'اختر نوع العملية',
    operationNewActivation: 'تفعيل جديد',
    operationTransferOrRenewal: 'نقل أو تجديد',
    needOperation: 'اختر نوع العملية قبل التسجيل',
    accMissing: 'تعذّر قراءة رقم الحساب من الصفحة — افتح الحساب في ستارلينك ثم أعد المحاولة',
    login: 'حساب الدخول',
    billing: 'حساب الفوترة',
    currency: 'عملة الحساب',
    // The month the PAYMENT is filed under, which is the month it is recorded
    // in — not the month the invoice happens to fall due. The due date is shown
    // beside it, on the invoice selector, where it belongs.
    month: 'شهر التسجيل',
    period: 'الفاتورة التي تدفعها الآن',
    // Read by `LSB_DAILY_VIEW.invoiceOptions`, which pairs each with its date.
    /*
     * `periodNext` / `periodPrev` used to live here and offered the supplier a
     * choice between "the upcoming invoice" and "the previous, late one". Both
     * described a relationship to today, neither named a bill, and the answer
     * silently decided which month the money was filed in. Replaced by a dated
     * context line with no verdict.
     */
    invoiceDate: 'تاريخ الفاتورة لدى Starlink',
    note: 'ملاحظة (اختياري)',
    notePlaceholder: 'باقة نادرة، حالة خاصة…',
    recordedTitle: 'تم التسجيل',
    todayTitle: 'ملخص اليوم',
    todayDevices: 'الأجهزة المسجلة',
    todayTotal: 'إجمالي اليوم',
    todayDistinct: 'القيم المختلفة',
    needAmount: 'أدخل مبلغًا صحيحًا بالدولار (رقم صحيح أكبر من صفر)',
    duplicate: 'يوجد تسجيل لهذا الحساب في هذا الشهر — أكِّد لتسجيل مبلغ إضافي',
    confirmDuplicate: 'نعم، سجّل مبلغًا إضافيًا',
    uncertain: 'تعذّر تأكيد النتيجة — أعد المحاولة بالزر نفسه، لن يتكرر التسجيل',
    failed: 'فشل التسجيل',
    forbidden: 'غير مصرّح لهذا الحساب — راجع الإدارة',
    review: 'سُجِّل — يحتاج مطابقة/مراجعة',

    dailyOpen: 'عرض التفاصيل',
    reviewTitle: 'يحتاج مراجعة',
    reviewShow: 'عرض القائمة',
    reviewHide: 'إخفاء القائمة',
    reviewLoading: 'جارٍ التحميل…',
    reviewEmpty: 'لا توجد سجلات تحتاج مراجعة',
    reviewFailed: 'تعذّر تحميل القائمة',
    reviewRecheck: 'إعادة التحقق من ستارلينك',
    reviewRechecking: 'جارٍ القراءة…',
    /*
     * The recheck reads the account the PROVIDER session has selected, so a row
     * for another account is not "broken" — it is not open yet. The sentence
     * says what to do instead of what failed.
     */
    reviewOtherAccount: 'افتح هذا الحساب في ستارلينك ثم أعد التحقق',
    reviewNoSelection: 'افتح الحساب في ستارلينك أولًا',
    reviewNoCycleProblem: 'دورة الفوترة لهذا السجل محددة — وجوده هنا لسبب آخر',
    fallbackTitle: 'ستارلينك لا تعرض دورة فوترة حالية لهذا الحساب.',
    fallbackHint: 'حدد تاريخ بداية دورة الفوترة يدويًا.',
    fallbackDay: 'اليوم',
    fallbackMonth: 'الشهر',
    fallbackYear: 'السنة',
    fallbackChoose: '—',
    fallbackNeeded: 'اختر اليوم والشهر والسنة قبل التسجيل',
    fallbackInvalid: 'هذا التاريخ غير موجود — راجع اليوم والشهر',
    fallbackChosen: 'سيُسجَّل بداية الدورة:',
    cyclePending: 'جارٍ قراءة دورة الفوترة من ستارلينك…',
    reviewCurrent: 'المسجَّل الآن',
    reviewProposed: 'ما تقوله ستارلينك',
    reviewApply: 'تطبيق',
    reviewApplying: 'جارٍ التطبيق…',
    reviewUnresolved: 'ستارلينك لا تنشر دورة حالية لهذا الحساب الآن',
    reviewNoChange: 'لا فرق — السجل مطابق لما تقوله ستارلينك',
    reviewManualStands: 'صُحّح يدويًا — التصحيح اليدوي يبقى، والفرق معروض للاطلاع فقط',
    reviewApplied: 'تم التطبيق',
    reviewApplyFailed: 'تعذّر التطبيق — أعد التحقق',
    /*
     * Deliberately not «فشل». The request may have committed before the
     * connection dropped, and telling somebody a financial write failed when
     * it may have succeeded is how one correction becomes two.
     */
    reviewApplyUnknown: 'انقطع الاتصال قبل تأكيد النتيجة — أُعيد تحميل القائمة، راجع حالة السجل',
    reviewReadFailed: 'تعذّرت القراءة من ستارلينك',
    reviewPrev: 'السابق',
    reviewNext: 'التالي',
    reviewPage: 'صفحة',
    reviewNone: '—',
    dailyHide: 'إخفاء التفاصيل',
    dailyLoading: 'جارٍ الحساب…',
    dailyTotal: 'الإجمالي',
    dailyByAmount: 'حسب القيمة',
    dailyByBilling: 'حسب حساب الفوترة',
    dailyEmpty: 'لا توجد تسجيلات لهذا اليوم بعد',
    rare: 'قيمة قليلة التكرار — للمراجعة',

    evidenceTitle: 'صور فواتير اليوم',
    evidenceCount: 'صورة مرفوعة',
    evidenceNone: 'لم يتم رفع صور فواتير هذا اليوم',
    evidenceUpload: 'رفع صور الفواتير',
    evidenceUploading: 'جارٍ الرفع…',
    evidenceDone: 'تم رفع الصور',
    evidenceDuplicate: 'صور مكررة تم تجاهلها',
    evidenceFailed: 'تعذّر رفع بعض الصور',
    evidenceWrongDay: 'هذا التاريخ لا يخص يوم الفوترة الخاص بك',
  };

  // The pure view module, loaded before this file by the manifest. Absent only
  // if somebody edited the manifest's script order, and the panel degrades to
  // no daily section rather than throwing on every render.
  const VIEW = (typeof globalThis !== 'undefined' && globalThis.LSB_DAILY_VIEW) || null;
  const REVIEW = (typeof globalThis !== 'undefined' && globalThis.LSB_REVIEW) || null;
  const FALLBACK = (typeof globalThis !== 'undefined' && globalThis.LSB_CYCLE_FALLBACK) || null;
  const DATES = (typeof globalThis !== 'undefined' && globalThis.LSB_DATE_FORMAT) || null;
  const POSITION = (typeof globalThis !== 'undefined' && globalThis.LSB_PANEL_POSITION) || null;

  /*
   * Where the supplier last put the panel. Local UI preference, nothing else.
   *
   * Two numbers, per browser, never sent anywhere — no account, no ACC, no
   * provider identity goes into storage for this. `chrome.storage.local` rather
   * than `localStorage` because the host page can read the latter and this is
   * the extension's own state, not the page's.
   */
  const KEY_PANEL_POSITION = 'levant_panel_position';

  /** `2026-09-13` -> `13 سبتمبر 2026`, falling back to the raw date. */
  const humanDate = (iso) => (DATES ? DATES.arabicDate(iso) || iso : iso) || '';

  /** `2026-09` -> `سبتمبر 2026`. The month a payment is filed under. */
  const humanMonth = (ym) => (DATES ? DATES.arabicMonth(ym) || ym : ym) || '';

  // ---- provider reads -----------------------------------------------------

  const providerGet = async (path) => {
    const res = await fetch(path, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res.json();
  };

  /** The signed-in Billing login. `accountId` is its OWN account, not the selection. */
  const readProviderUser = async () => {
    for (const url of ['/api/auth/auth/user', '/api/auth-rp/auth/user']) {
      try {
        const j = await providerGet(url);
        const top = (j && (j.content || j)) || {};
        if (top.email || top.subjectId) {
          return { email: top.email || '', subjectId: top.subjectId || '' };
        }
      } catch { /* try the other spelling */ }
    }
    return { email: '', subjectId: '' };
  };

  /**
   * The account's CURRENT BILLING CYCLE, as Starlink publishes it.
   *
   * ## Why this endpoint and not the account document
   *
   * `/api/accounts/v2/accounts` also carries `previousDueDate` and
   * `nextDueDate`, and for a terminated account it returned a complete,
   * plausible, entirely fictional current cycle — dates and `status: "Active"` —
   * which Starlink's own Billing UI ignored. It is rejected as a cycle source
   * and must not be rehabilitated because it agrees on healthy accounts.
   *
   * ## The ACC is not in the request
   *
   * Starlink scopes this through the selected-account session context, so the
   * response's own `customerAccountId` is the only thing tying an answer to a
   * question. It is forwarded untouched and the SERVER compares it: which
   * fields decide a billing month is a financial rule, and it lives somewhere
   * tested rather than in fifty installed copies of this file.
   *
   * ## It decides nothing here
   *
   * No month, no due date, no state, no validity verdict. This reads and
   * forwards. A `null` boundary is passed along as `null` rather than being
   * treated as an absence, because "the provider says there is no current
   * cycle" is a fact the server needs to see.
   */
  const readCurrentCycle = async (acc) => {
    if (!acc) throw new Error('cycle_no_account_selected');

    const j = await providerGet('/api/webagg/v1/public/subscriptions/query?limit=1');
    const raw = j && j.content;
    const c = Array.isArray(raw) ? raw[0] : raw;
    if (!c) return null;

    return {
      customerAccountId: asText(c.customerAccountId),
      previousDueDate: asText(c.previousDueDate),
      nextDueDate: asText(c.nextDueDate),
      billingDayOfMonth: c.billingDayOfMonth,
    };
  };

  /**
   * A provider string, preserved as `null` when the provider sent nothing.
   *
   * `String(null)` is `'null'`, which would turn an absent boundary into a
   * four-character string the server then fails to parse — reporting an
   * unreadable date where the provider had actually answered "there is no
   * current cycle". The two are different diagnostics and must stay different.
   */
  const asText = (v) => (v === null || v === undefined ? null : String(v));

  /**
   * The selected account, by exact account number.
   *
   * One request naming one account. Never a list, never a page walk, never a
   * first row — the ACC is already known exactly, and asking a broader question
   * would only create an opportunity to answer the wrong one.
   */
  const readSelectedAccount = async (acc) => {
    const j = await providerGet('/api/accounts/v2/accounts?accountNumber=' + encodeURIComponent(acc));
    const c = j && j.content;
    if (!c || c.accountNumber !== acc) return null;
    return {
      acc: c.accountNumber,
      currency: c.currencyCode || '',
      nextDueDate: (c.nextDueDate || '').slice(0, 10),
      previousDueDate: (c.previousDueDate || '').slice(0, 10),
    };
  };

  /**
   * The one operation whose payment exists BEFORE the registration does.
   *
   * Everything else in this panel follows the approved workflow — register in
   * LEVANT, prepare the cards, then pay Starlink — so at Record time the
   * payment being registered has not been made. A new activation is the
   * documented exception: Starlink is paid first and LEVANT is told afterwards,
   * so that payment may genuinely be propagating while the supplier types.
   */
  const NEW_ACTIVATION = 'new_activation';

  /**
   * How long a submission may wait for the provider to publish its payment.
   *
   * ## Why this is a decision and not a constant
   *
   * The schedule was `[0, 2000, 3000, 5000]` for everybody: ten seconds of
   * `sleep()` before a single byte of network time. Measured against the real
   * function, the supplier paid all ten of those seconds in exactly the cases
   * that resolve NOTHING — no history, a declining card's newest failure, a
   * settled payment from last month — and one millisecond in the only case that
   * works, because a visible payment is found on the first attempt.
   *
   * That is the shape of a race nobody can win. Under register-then-pay the
   * payment does not exist yet, so no amount of waiting can reveal it, and the
   * wait was charged per account to a supplier working down a list.
   *
   * For a new activation the same wait is the difference between recording the
   * provider's own payment date and falling back to the capture day, so it
   * stays exactly as it was. The module still owns the schedule; this only
   * decides whether the full schedule applies.
   */
  const paymentRetryDelays = (operation) => {
    if (operation !== NEW_ACTIVATION) return [0];

    const A = globalThis.LSB_INVOICE_ATTRIBUTION;

    // An absent module means no schedule to honour, and the fast answer is the
    // safe one to default to: a capture that waits ten seconds for a module
    // that is not loaded would be slow AND still find nothing.
    return (A && A.retryDelays()) || [0];
  };

  /**
   * Which Starlink invoice the payment just made actually settled.
   *
   * ## Why this exists
   *
   * The panel used to send the account's `nextDueDate` as `due_date` — the
   * invoice coming NEXT, which is the one invoice a payment provably did not
   * settle. That is how a payment made on 9 September came to be filed against
   * an invoice due 9 October.
   *
   * Starlink states the relationship exactly: a payment carries
   * `appliedInvoiceNumbers`, and each entry equals an invoice's
   * `payableEntityReferenceId`. This reads that, and the server verifies it.
   *
   * ## Bounded, and never blocking the money
   *
   * The invoice link appears a short time after the charge, so a couple of
   * quick retries are worth it — and no more. Everything here can fail and the
   * payment is still recorded: the server files it as `pending` and it can be
   * enriched later. A design that waited would trade a known payment for an
   * unknown one.
   *
   * All decisions live in `invoice-attribution.js` and are tested under Node.
   * This function only fetches.
   */
  const readInvoiceAttribution = async (acc, delays) => {
    const A = globalThis.LSB_INVOICE_ATTRIBUTION;
    if (!A || !acc) return { payment: null, note: 'attribution_unavailable' };

    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    try {
      let blocked = A.BLOCKED.NO_HISTORY;
      let payment = null;

      /*
       * The schedule is the CALLER's, because only the caller knows the
       * operation — and the operation is the whole question.
       *
       * Each attempt re-reads the ACCOUNT list first: for a new activation the
       * payment may not have propagated on the first pass, and re-selecting is
       * the only way a later attempt can see it. For every other operation
       * there is exactly one attempt and no sleep, because there is nothing to
       * wait FOR.
       *
       * An absent or empty schedule is one immediate attempt rather than none:
       * a missing policy must not silently stop reading the payment, which
       * would move `paid_on` onto the capture day without anybody deciding it.
       */
      const schedule = (Array.isArray(delays) && delays.length > 0) ? delays : [0];

      for (let attempt = 0; attempt < schedule.length; attempt += 1) {
        if (schedule[attempt] > 0) await sleep(schedule[attempt]);

        // Which payment is the one just made — or why that cannot be known.
        // Both guards live in the module; see `selectCurrentPayment`.
        const account = await providerGet(
          '/api/webagg/v1/public/payments/account/' + encodeURIComponent(acc)
          + '?limit=1&page=0&orderByDesc=true',
        );
        const current = A.selectCurrentPayment(account, Date.now());

        if (current.blocked) {
          blocked = current.blocked;
          // Not yet visible, or the top row is a failed attempt. Both are
          // things a moment might change, so both are worth another pass.
          continue;
        }

        /*
         * Page through the payment history for that exact id.
         *
         * This walk is the defect being fixed: it used to be `page=0` and
         * stop. The observed page 0 holds ten rows of which seven were failed
         * attempts, with `isLastPage: false` — a window of about three
         * successful payments.
         */
        const pages = [];
        for (;;) {
          const plan = A.nextPaymentPage(pages, current.publicId);
          if (!plan.fetch) {
            if (plan.reason !== 'complete') blocked = plan.reason;
            break;
          }

          const page = await providerGet(
            '/api/billing/v1/public/payment/with-invoices'
            + '?limit=10&excludeReversedExternal=true&page=' + plan.page,
          );
          if (!page) break;
          pages.push(page);
        }

        const hit = A.findPaymentAcross(pages, current.publicId);
        if (!hit) continue;

        /*
         * The payment IS the answer now.
         *
         * This used to keep looping while the payment's applied-invoice list
         * was empty — waiting, and sleeping, for an invoice link nobody reads
         * any more. With invoice attribution retired the list cannot change the
         * outcome, so continuing would be paying the retry schedule for a field
         * we are about to discard.
         */
        payment = hit;
        break;
      }

      if (!payment) return { payment: null, note: blocked };

      /*
       * The `balance/order-or-invoice` walk used to run here, pageing the
       * account's invoice history until every number in `appliedInvoiceNumbers`
       * was found — up to twenty-four sequential requests, all of them for the
       * one thing the owner has retired.
       *
       * Nothing replaces it. The payment snapshot is returned alone and the
       * server records the attribution as unresolved, which it already treats
       * as ordinary.
       */
      return { payment: A.paymentSnapshot(payment) };
    } catch {
      /*
       * Silently, and on purpose.
       *
       * Attribution is enrichment. A provider hiccup here must never surface as
       * an error next to a payment the supplier really made, and must never
       * stop the record being written.
       */
      return { payment: null, note: 'attribution_unavailable' };
    }
  };

  // ---- LEVANT calls -------------------------------------------------------

  const settings = async () => {
    const s = await chrome.storage.local.get([KEY_BASE, KEY_TOKEN]);
    return { base: s[KEY_BASE] || '', token: s[KEY_TOKEN] || '' };
  };

  const levent = async (path, body) => {
    const { base, token } = await settings();
    if (!base || !token) return { notPaired: true };

    const res = await fetch(base + path, {
      method: 'POST',
      mode: 'cors',
      cache: 'no-store',
      credentials: 'omit',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        Authorization: 'Bearer ' + token,
      },
      body: JSON.stringify(body),
    });
    const json = await res.json().catch(() => null);
    return { status: res.status, json };
  };

  /**
   * The same bridge, for files.
   *
   * `FormData` sets its own multipart `Content-Type` including the boundary, so
   * this deliberately does NOT set that header — overriding it strips the
   * boundary and the server receives an empty body.
   */
  const leventUpload = async (path, fields, files) => {
    const { base, token } = await settings();
    if (!base || !token) return { notPaired: true };

    const form = new FormData();
    Object.keys(fields).forEach((k) => form.append(k, fields[k]));
    for (const file of files) form.append('images[]', file, file.name);

    const res = await fetch(base + path, {
      method: 'POST',
      mode: 'cors',
      cache: 'no-store',
      credentials: 'omit',
      headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
      body: form,
    });
    const json = await res.json().catch(() => null);
    return { status: res.status, json };
  };

  // ---- state --------------------------------------------------------------

  const state = {
    acc: null,
    provider: null,
    /*
     * The provider's current-cycle response for the selected account, forwarded
     * to LEVANT untouched, and the note explaining its absence when there is
     * none. The panel never interprets either: the server decides the month.
     */
    cycle: null,
    cycleNote: '',

    /**
     * Whether the cycle read for the selected account is still in flight.
     *
     * Between selecting an account and that read returning, `cycle` is null and
     * `cycleNote` is empty — which is byte-for-byte the state of an account the
     * provider answered NOTHING about, and byte-for-byte what the installed
     * 0.8.5 client sends on every capture. Without this flag the panel cannot
     * tell "there is no cycle" from "nobody has asked yet", and a supplier who
     * typed an amount and pressed Record inside that window recorded the
     * payment with no cycle and no manual date — walking straight through the
     * gap this feature exists to close, on speed alone.
     */
    cycleReadPending: false,
    user: null,
    period: 'next',
    context: null,
    /**
     * The idempotency key, minted once per intended payment and kept across
     * retries.
     *
     * A new key per attempt would make a timeout that actually committed look
     * like a failure worth repeating, which is how one payment becomes two. It
     * is cleared only after the server confirms.
     */
    /**
     * Idempotency keys, one per ACC, minted once per intended payment.
     *
     * ## Why this is keyed by account and not a single slot
     *
     * A new key per attempt would make a timeout that actually committed look
     * like a failure worth repeating, which is how one payment becomes two. So
     * a key has to survive until the server confirms.
     *
     * It used to be one `submissionUuid` that an account switch cleared. That
     * lost the key for a submission still in flight: if account A's POST
     * outcome became unknown and the operator had moved to B, A's key was gone
     * and a deliberate retry of A would mint a fresh one — turning the retry
     * into a SECOND financial entry, which is the exact failure the key exists
     * to prevent.
     *
     * Keying by ACC is the smallest shape that holds all three properties at
     * once: A keeps its key while B is on screen, B mints its own and can never
     * inherit A's, and a key is dropped only when the server has confirmed THAT
     * account's payment. No queue and no pending-submission machinery — an
     * object instead of a string, and the reset goes away rather than a
     * mechanism being added.
     */
    submissionUuids: {},
    busy: false,
    error: '',
    acknowledgeDuplicate: false,

    /**
     * The Needs Review queue: the rows this supplier's workspace still owes a
     * person, and what a recheck said about each of them.
     *
     * `proposals` is keyed by `entry_id` and never by ACC. One account can
     * carry several rows needing review, each about a different payment, and a
     * proposal answers about exactly one of them.
     */
    review: null,
    reviewOpen: false,
    reviewBusy: false,
    reviewError: '',
    /**
     * A notice about an ACTION, kept apart from `reviewError`.
     *
     * The unknown-apply message was written and then erased in the same tick:
     * `refreshReview()` blanks `reviewError` as it starts, and the unknown path
     * re-reads the queue immediately — deliberately, because the row's state is
     * no longer something this panel can assert. So the one message the
     * operator actually had to see never survived to be seen.
     *
     * A queue-loading failure and a notice about a write are different facts
     * about different things; sharing one slot meant the newer one always won.
     */
    reviewNotice: '',
    proposals: {},

    // The day's summary and evidence state, refreshed whenever the account or
    // the chosen invoice period changes.
    daily: null,
    dailyOpen: false,
    dailyBusy: false,
    uploadBusy: false,
    uploadMessage: '',

    /**
     * Which operation the supplier says this payment was for.
     *
     * Only meaningful on the direct path, and deliberately unset by default:
     * nothing else in the system knows what a standalone payment was for, so a
     * default would put a guess into financial history.
     */
    operation: '',

    /** Where the panel currently sits, in viewport px. UI only. */
    position: null,

    /** The supplier's optional words about THIS payment. Cleared on success. */
    note: '',

    /**
     * The cycle start the supplier chose, when Starlink publishes none.
     *
     * Three separate controls rather than one date input, because the supplier
     * must make three conscious choices — a single field invites accepting
     * whatever a picker opened on. Nothing is preselected for the same reason.
     *
     * Kept as the RAW control values and composed only at the boundary: a
     * half-finished choice has no date, and there is no partially-valid state
     * for the panel to mistake for a usable one.
     *
     * Cleared on every account switch, exactly like `operation` and `note`.
     * A date chosen while looking at account A must be impossible to submit
     * against account B — it was about A's billing, and nothing about it
     * transfers.
     */
    fallbackDay: '',
    fallbackMonth: '',
    fallbackYear: '',

    /**
     * The last committed capture, kept only to confirm it.
     *
     * `{ amount, acc, due }` — what was recorded, so the panel can say so
     * compactly instead of leaving the supplier to infer it from a cleared form.
     */
    confirmed: null,
  };

  const uuid = () => (crypto.randomUUID ? crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = (Math.random() * 16) | 0;
      return (c === 'x' ? r : ((r & 0x3) | 0x8)).toString(16);
    }));

  /**
   * The invoice date sent as the legacy `due_date` scalar.
   *
   * No longer a CHOICE. The panel used to ask «المستحقة القادمة» or «السابقة
   * المتأخرة», which classified an invoice against today and produced confident
   * "later" labels on ordinary payments — and a future invoice cannot be paid,
   * so the question had no business answer.
   *
   * It also no longer decides anything: the billing cycle is the one the
   * provider PUBLISHES as current, resolved on the server, and تاريخ الاستحقاق
   * is that cycle's start date. It was read from the account's payment ATTEMPT
   * history until Checkpoint 1 withdrew that source. This is evidence, kept
   * because the server's contract still requires it and because the provider's
   * stated date is worth recording.
   */
  const dueDate = () => {
    if (!state.provider) return '';
    return state.provider.nextDueDate || state.provider.previousDueDate || '';
  };

  // ---- panel --------------------------------------------------------------

  let root = null;
  let amountInput = null;
  let noteInput = null;

  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    // textContent, never innerHTML: ACC, mailbox and currency all come from the
    // provider, and one of them ending up parsed as markup is the whole class of
    // bug this avoids.
    if (text !== undefined) n.textContent = text;
    return n;
  };

  /** The panel's own box, for clamping. Falls back to its CSS size pre-layout. */
  const panelBox = () => {
    const rect = root && root.getBoundingClientRect ? root.getBoundingClientRect() : null;

    return {
      width: (rect && rect.width) || 316,
      height: (rect && rect.height) || 420,
    };
  };

  const viewportBox = () => ({
    width: window.innerWidth || 0,
    height: window.innerHeight || 0,
  });

  /**
   * Put the panel at an absolute position, clamped.
   *
   * Inline `left`/`top` with `inset: auto` overriding the stylesheet's
   * bottom-left default — `render()` reassigns `className` on every draw, so a
   * class-based position would be wiped by the next state change, while an
   * inline style survives it.
   */
  const placeAt = (pos) => {
    if (!root || !POSITION) return;

    const clamped = POSITION.clamp(pos, panelBox(), viewportBox());

    root.style.insetInlineStart = 'auto';
    root.style.insetBlockEnd = 'auto';
    root.style.left = clamped.x + 'px';
    root.style.top = clamped.y + 'px';

    state.position = clamped;

    return clamped;
  };

  /** Persist the chosen spot. Failure is silent: a lost preference is not an error. */
  const savePosition = (pos) => {
    try {
      chrome.storage.local.set({ [KEY_PANEL_POSITION]: { x: pos.x, y: pos.y } });
    } catch { /* storage unavailable; the panel still works, it just forgets */ }
  };

  const restorePosition = async () => {
    if (!POSITION || !root) return;

    let stored = null;
    try {
      const bag = await chrome.storage.local.get([KEY_PANEL_POSITION]);
      stored = bag ? bag[KEY_PANEL_POSITION] : null;
    } catch { /* fall through to the default */ }

    /*
     * `resolve` handles null, malformed and off-screen identically: something
     * reachable. A position saved on a wide monitor is off-screen on a laptop,
     * and a panel whose header is off-screen cannot be dragged back — so this
     * never restores without clamping.
     */
    placeAt(POSITION.resolve(stored, panelBox(), viewportBox()));
  };

  /**
   * Drag, from the handle only.
   *
   * Pointer events rather than mouse events so a pen or touch works the same
   * way, and `setPointerCapture` so the panel keeps following the pointer when
   * it crosses one of the host page's own elements mid-drag.
   *
   * Bound to the HANDLE and not to the header, so the badge, and every input and
   * button below it, stay ordinary controls — a supplier selecting an amount
   * must not find they have moved the panel instead.
   */
  const attachDrag = (handle) => {
    if (!POSITION) return;

    let origin = null;

    handle.addEventListener('pointerdown', (event) => {
      // Primary button only; a right-click is a context menu, not a drag.
      if (event.button !== undefined && event.button !== 0) return;

      const rect = root.getBoundingClientRect ? root.getBoundingClientRect() : { left: 0, top: 0 };
      origin = {
        pointerX: event.clientX,
        pointerY: event.clientY,
        panelX: rect.left,
        panelY: rect.top,
      };

      root.classList.add('lsb-dragging');
      if (handle.setPointerCapture && event.pointerId !== undefined) {
        try { handle.setPointerCapture(event.pointerId); } catch { /* not capturable */ }
      }
      // Stops the host page turning the gesture into a text selection.
      if (event.preventDefault) event.preventDefault();
    });

    handle.addEventListener('pointermove', (event) => {
      if (origin === null) return;

      placeAt({
        x: origin.panelX + (event.clientX - origin.pointerX),
        y: origin.panelY + (event.clientY - origin.pointerY),
      });
    });

    const end = () => {
      if (origin === null) return;
      origin = null;
      root.classList.remove('lsb-dragging');
      if (state.position) savePosition(state.position);
    };

    handle.addEventListener('pointerup', end);
    handle.addEventListener('pointercancel', end);
  };

  const mount = () => {
    if (root && document.body.contains(root)) return;
    root = el('div', 'lsb-panel');
    root.setAttribute('dir', 'rtl');
    document.body.appendChild(root);
    void restorePosition();
  };

  const render = () => {
    mount();
    const keptAmount = amountInput ? amountInput.value : '';
    root.textContent = '';
    amountInput = null;
    noteInput = null;

    const recorded = !!(state.context && state.context.already_recorded);
    root.className = 'lsb-panel ' + (
      state.error ? 'lsb-error'
        : !state.acc ? 'lsb-idle'
          : recorded ? 'lsb-done' : 'lsb-warn'
    );

    /*
     * 1. WHO — a compact identity strip, not two more form rows.
     *
     * ACC and the billing mailbox are the context a supplier checks with their
     * eyes before typing; they were competing with the amount for attention
     * because everything was the same weight. They are small, paired and at the
     * top now, and the "already recorded" state is a badge here rather than a
     * message mixed into the form.
     */
    const head = el('div', 'lsb-head');

    /*
     * The grip. Dragging starts here and nowhere else.
     *
     * A separate element rather than the whole header, so the badge beside it
     * and every control below stay ordinary — a supplier tapping into the
     * amount field must not discover they have moved the panel instead.
     */
    const handle = el('span', 'lsb-grip', '⠿');
    handle.setAttribute('title', S.dragHint);
    handle.setAttribute('aria-label', S.dragHint);
    attachDrag(handle);
    head.appendChild(handle);

    head.appendChild(el('strong', 'lsb-title', S.title));
    if (state.acc) {
      head.appendChild(el('span', 'lsb-badge', recorded ? S.recorded : S.unrecorded));
    }
    root.appendChild(head);

    if (!state.acc) {
      root.appendChild(el('div', 'lsb-note', S.noSelection));
      return;
    }

    /*
     * The provider login and the billing account are two different things.
     *
     * This cell used to be labelled حساب الفوترة and filled with the address the
     * extension is signed in as. That was true enough on a Billing login, where
     * `bg-13@…` IS the mailbox — and wrong on an Admin login, where
     * `shamstar.site@…` names no billing account at all and the money belongs
     * to whichever mailbox the selected account carries.
     *
     * So the login is labelled as the login, and the billing account is shown
     * only when the SERVER has resolved one. A supplier entering an amount can
     * then see where it lands, which on an admin login they otherwise could not
     * know.
     */
    const identity = el('div', 'lsb-identity');
    identity.appendChild(identityCell(S.acc, state.acc));
    identity.appendChild(identityCell(S.login, (state.user && state.user.email) || ''));
    if (state.context && state.context.billing_account) {
      identity.appendChild(identityCell(S.billing, state.context.billing_account));
    }
    root.appendChild(identity);

    /*
     * 2. THE PROVIDER'S INVOICE DATE — context, not a question.
     *
     * This was a dropdown offering «المستحقة القادمة» / «السابقة المتأخرة».
     * Both labels described a relationship to today rather than to a bill, the
     * owner could not tell what the control was for, and picking one silently
     * changed which month the money landed in.
     *
     * It is gone. The billing cycle now comes from the cycle Starlink
     * publishes for the account, resolved on the server, so there is nothing
     * here for the supplier to decide — the date is shown because it is worth
     * seeing, with no verdict attached to it.
     */
    const invoiceDate = dueDate();
    if (invoiceDate) {
      const only = el('div', 'lsb-row');
      only.appendChild(el('span', 'lsb-label', S.invoiceDate));
      only.appendChild(el('span', 'lsb-value', humanDate(invoiceDate)));
      root.appendChild(only);
    }

    /*
     * 2b. WHICH OPERATION — direct accounts only.
     *
     * A `bg-*` mailbox capture has exactly one possible operation and the
     * server assigns it, so asking would be a question with one answer. A
     * standalone account is the opposite: LEVANT may never have heard of it,
     * so the supplier is the only source of what the payment was for.
     *
     * `operation_type_required` comes from the server, which derives the mode
     * from the login — the panel never guesses it.
     */
    const needsOperation = !!(state.context && state.context.operation_type_required);
    if (needsOperation) {
      const opField = el('div', 'lsb-field');
      opField.appendChild(el('label', 'lsb-label', S.operation + ' *'));
      const opSelect = el('select', 'lsb-select lsb-select-block');

      // No pre-selection: choosing has to be a deliberate act.
      const placeholder = el('option', null, S.operationPlaceholder);
      placeholder.value = '';
      if (state.operation === '') placeholder.selected = true;
      opSelect.appendChild(placeholder);

      [['new_activation', S.operationNewActivation],
        ['transfer_or_renewal', S.operationTransferOrRenewal]].forEach(([value, label]) => {
        const option = el('option', null, label);
        option.value = value;
        if (state.operation === value) option.selected = true;
        opSelect.appendChild(option);
      });

      opSelect.addEventListener('change', () => { state.operation = opSelect.value; });
      opField.appendChild(opSelect);
      root.appendChild(opField);
    }

    /*
     * 3. THE AMOUNT — the visual centre, because it is the only thing the
     * supplier actually decides.
     */
    const amountField = el('div', 'lsb-amount-field');
    amountField.appendChild(el('label', 'lsb-label', S.amount));
    const amountWrap = el('div', 'lsb-amount-wrap');
    amountWrap.appendChild(el('span', 'lsb-currency-mark', '$'));
    amountInput = el('input', 'lsb-amount');
    amountInput.type = 'text';
    // Whole dollars, so the phone keyboard should not offer a decimal point the
    // server refuses.
    amountInput.inputMode = 'numeric';
    amountInput.pattern = '[0-9]*';
    amountInput.placeholder = '115';
    amountInput.value = keptAmount;
    amountInput.disabled = state.busy;
    amountInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') { e.preventDefault(); void submit(); }
    });
    amountWrap.appendChild(amountInput);
    amountField.appendChild(amountWrap);
    root.appendChild(amountField);

    // 4. THE NOTE — optional, small, never in the way of the amount.
    const noteField = el('div', 'lsb-field');
    noteField.appendChild(el('label', 'lsb-label', S.note));
    noteInput = el('input', 'lsb-input');
    noteInput.type = 'text';
    noteInput.maxLength = 1000;
    noteInput.placeholder = S.notePlaceholder;
    noteInput.value = state.note;
    noteInput.disabled = state.busy;
    noteInput.addEventListener('input', () => { state.note = noteInput.value; });
    noteField.appendChild(noteInput);
    root.appendChild(noteField);

    // Secondary context, deliberately below the decision.
    const meta = el('div', 'lsb-meta');
    /*
     * The server's answer, never computed here.
     *
     * The month is decided by the accepted capture instant on the server, so
     * the panel prints what the server said and does not guess from the
     * browser's clock — a laptop set to another month must not show the
     * supplier a month their payment will not land in.
     */
    if (state.context && state.context.billing_month) {
      meta.appendChild(metaCell(S.month, humanMonth(state.context.billing_month)));
    }
    if (state.provider && state.provider.currency) {
      meta.appendChild(metaCell(S.currency, state.provider.currency));
    }
    if (meta.childNodes.length) root.appendChild(meta);

    if (recorded && state.context.existing && state.context.existing.length) {
      root.appendChild(el('div', 'lsb-note',
        state.context.existing.map((e) => '$' + e.amount_usd).join(' · ')));
    }

    if (state.error) root.appendChild(el('div', 'lsb-note lsb-msg', state.error));

    // 4b. THE SUPPLIER'S CYCLE START — only when Starlink publishes none.
    renderFallback();

    // 5. THE ACTION.
    const blocked = recordBlockedReason();
    const button = el('button', 'lsb-btn lsb-btn-primary',
      state.busy ? S.recording
        : state.acknowledgeDuplicate ? S.confirmDuplicate : S.record);
    button.disabled = state.busy || blocked !== '';
    button.addEventListener('click', submit);
    root.appendChild(button);

    if (blocked !== '') root.appendChild(el('div', 'lsb-note lsb-msg', blocked));

    // 6. WHAT JUST HAPPENED — compact, and only after a real commit.
    if (state.confirmed) {
      const ok = el('div', 'lsb-confirm');
      ok.appendChild(el('strong', null, S.recordedTitle));
      ok.appendChild(el('span', 'lsb-confirm-amount', '$' + state.confirmed.amount));
      ok.appendChild(el('span', 'lsb-confirm-line', state.confirmed.acc));
      ok.appendChild(el('span', 'lsb-confirm-line', humanDate(state.confirmed.due)));
      root.appendChild(ok);
    }

    // 7. TODAY.
    renderDaily();

    // 8. WHAT STILL NEEDS A PERSON, across the whole authorized workspace.
    renderReview();
  };

  /**
   * The manual cycle start, shown ONLY when the provider publishes no cycle.
   *
   * Three explicit controls with nothing preselected. A single date input would
   * open on today and invite the supplier to accept it, and today is almost
   * never the start of a billing cycle — the whole point is a conscious choice
   * about an account whose cycle nobody can read.
   *
   * It is deliberately NOT shown for a read that failed, a response about
   * another account or a date the server cannot read. Those mean "we do not
   * know", and offering the control there would invite the supplier to invent a
   * period for an account that may well have one.
   */
  const renderFallback = () => {
    if (!inFallbackMode()) return;

    const section = el('div', 'lsb-fallback');

    section.appendChild(el('div', 'lsb-fallback-title', S.fallbackTitle));
    section.appendChild(el('div', 'lsb-note', S.fallbackHint));

    const row = el('div', 'lsb-fallback-row');

    /** One labelled select, with an empty first option that stays selectable. */
    const control = (label, value, options, onPick) => {
      const wrap = el('label', 'lsb-fallback-cell');
      wrap.appendChild(el('span', 'lsb-label', label));

      const select = el('select', 'lsb-select');
      const blank = el('option', null, S.fallbackChoose);
      blank.value = '';
      select.appendChild(blank);

      options.forEach((option) => {
        const node = el('option', null, String(option));
        node.value = String(option);
        select.appendChild(node);
      });

      // Set AFTER the options exist, or the browser drops the value silently.
      select.value = value;
      select.addEventListener('change', (e) => { onPick(e.target.value); render(); });
      wrap.appendChild(select);

      return wrap;
    };

    const years = [];
    // A bounded, deliberately small window. A cycle start is a recent fact, and
    // a list that reaches 2100 is a list somebody mis-scrolls.
    const thisYear = new Date().getUTCFullYear();
    for (let y = thisYear - 2; y <= thisYear + 1; y += 1) years.push(y);

    const days = [];
    for (let d = 1; d <= 31; d += 1) days.push(d);

    const months = [];
    for (let m = 1; m <= 12; m += 1) months.push(m);

    row.appendChild(control(S.fallbackDay, state.fallbackDay, days, (v) => { state.fallbackDay = v; }));
    row.appendChild(control(S.fallbackMonth, state.fallbackMonth, months, (v) => { state.fallbackMonth = v; }));
    row.appendChild(control(S.fallbackYear, state.fallbackYear, years, (v) => { state.fallbackYear = v; }));
    section.appendChild(row);

    /*
     * The composed date, echoed back once it is a real day.
     *
     * 31 of a 30-day month stays unechoed and Record stays disabled, so the
     * supplier sees the date they are actually about to file rather than three
     * numbers they have to assemble themselves.
     */
    const chosen = chosenFallbackDate();
    if (chosen !== null) {
      const confirmed = el('div', 'lsb-row');
      confirmed.appendChild(el('span', 'lsb-label', S.fallbackChosen));
      confirmed.appendChild(el('span', 'lsb-value', humanDate(chosen)));
      section.appendChild(confirmed);
    }

    root.appendChild(section);
  };

  /** One `label / value` pair in the identity strip. */
  const identityCell = (label, value) => {
    const cell = el('div', 'lsb-identity-cell');
    cell.appendChild(el('span', 'lsb-label', label));
    cell.appendChild(el('span', 'lsb-identity-value', value || '—'));
    return cell;
  };

  /** One figure in the day's summary strip: a big value over a small label. */
  const stat = (label, value) => {
    const cell = el('div', 'lsb-stat');
    cell.appendChild(el('span', 'lsb-stat-value', value));
    cell.appendChild(el('span', 'lsb-stat-label', label));
    return cell;
  };

  const metaCell = (label, value) => {
    const cell = el('div', 'lsb-meta-cell');
    cell.appendChild(el('span', 'lsb-label', label));
    cell.appendChild(el('span', 'lsb-value', value || '—'));
    return cell;
  };

  const renderDaily = () => {
    if (!VIEW) return;

    const view = state.daily ? VIEW.build(state.daily) : null;
    const section = el('div', 'lsb-daily');

    const head = el('div', 'lsb-daily-head');
    const heading = el('strong', 'lsb-daily-title', S.todayTitle);
    if (view && view.date) {
      heading.appendChild(el('span', 'lsb-daily-date', humanDate(view.date)));
    }
    head.appendChild(heading);
    section.appendChild(head);

    /*
     * The day's three numbers, ALWAYS visible.
     *
     * They were behind the "عرض حسبة اليوم" toggle, which meant the supplier
     * had to already suspect something was wrong before the panel would tell
     * them anything — and the owner's report was that the section did not look
     * like it did anything at all. A running total is the whole reason to
     * reconcile a day, so it is stated, and only the per-amount BREAKDOWN is
     * behind the toggle now.
     *
     * Every figure below is a string the server computed. Nothing here adds.
     */
    if (view && view.entryCount > 0) {
      const stats = el('div', 'lsb-stats');
      stats.appendChild(stat(S.todayDevices, String(view.entryCount)));
      stats.appendChild(stat(S.todayTotal, '$' + view.grandTotal));
      stats.appendChild(stat(S.todayDistinct, String(view.distinctAmountCount)));
      section.appendChild(stats);
    } else if (view) {
      section.appendChild(el('div', 'lsb-note', S.dailyEmpty));
    } else if (state.dailyBusy) {
      section.appendChild(el('div', 'lsb-note', S.dailyLoading));
    }

    /*
     * The evidence line is visible whether the calculator is open or not.
     *
     * It is the thing the owner asked to be hard to forget, and putting it
     * behind a toggle is how it gets forgotten. It is a line of state rather
     * than an alert: no timer, no popup, no repetition.
     */
    if (view) {
      const ev = view.evidence;
      const tone = ev.missing ? ' lsb-evidence-missing' : ev.satisfied ? ' lsb-evidence-ok' : '';
      const line = el('div', 'lsb-evidence' + tone);
      line.appendChild(el('span', 'lsb-label', S.evidenceTitle));
      line.appendChild(el('span', 'lsb-value',
        ev.missing ? S.evidenceNone : ev.count + ' ' + S.evidenceCount));
      section.appendChild(line);

      if (ev.uploadable) {
        const picker = el('input', 'lsb-file');
        picker.type = 'file';
        picker.accept = 'image/jpeg,image/png,image/webp';
        picker.multiple = true;
        picker.disabled = state.uploadBusy;
        picker.addEventListener('change', () => {
          const files = Array.from(picker.files || []);
          if (files.length) void uploadEvidence(files);
        });

        const pick = el('button', 'lsb-btn lsb-btn-soft',
          state.uploadBusy ? S.evidenceUploading : S.evidenceUpload);
        pick.disabled = state.uploadBusy;
        pick.addEventListener('click', () => picker.click());

        section.appendChild(picker);
        section.appendChild(pick);
      }

      if (state.uploadMessage) {
        section.appendChild(el('div', 'lsb-note lsb-msg', state.uploadMessage));
      }
    }

    // The breakdown is the detail behind the three numbers above, so the toggle
    // only appears once there is a day to break down.
    if (view && view.entryCount > 0) {
      const toggle = el('button', 'lsb-link', state.dailyOpen ? S.dailyHide : S.dailyOpen);
      toggle.disabled = state.dailyBusy;
      toggle.addEventListener('click', () => {
        state.dailyOpen = !state.dailyOpen;
        render();
      });
      section.appendChild(toggle);
    }

    if (state.dailyOpen && view && !state.dailyBusy && view.entryCount > 0) {
      {
        section.appendChild(el('div', 'lsb-sub', S.dailyByAmount));
        view.amounts.forEach((row) => {
          const r = el('div', 'lsb-row' + (row.isRare ? ' lsb-rare' : ''));
          // Every value here is a STRING the server computed. Nothing in this
          // file multiplies, adds or reformats a number.
          r.appendChild(el('span', 'lsb-label', '$' + row.amount + ' x ' + row.count));
          r.appendChild(el('span', 'lsb-value', '$' + row.subtotal));
          section.appendChild(r);
          if (row.isRare) section.appendChild(el('div', 'lsb-note lsb-rare-note', S.rare));
        });

        section.appendChild(el('div', 'lsb-sub', S.dailyByBilling));
        view.mailboxes.forEach((group) => {
          const g = el('div', 'lsb-row lsb-group');
          g.appendChild(el('span', 'lsb-label', group.billingAccount));
          g.appendChild(el('span', 'lsb-value', '$' + group.subtotal));
          section.appendChild(g);
          group.amounts.forEach((row) => {
            const r = el('div', 'lsb-row lsb-indent');
            r.appendChild(el('span', 'lsb-label', '$' + row.amount + ' x ' + row.count));
            r.appendChild(el('span', 'lsb-value', '$' + row.subtotal));
            section.appendChild(r);
          });
        });

        const grand = el('div', 'lsb-row lsb-grand');
        grand.appendChild(el('span', 'lsb-label', S.dailyTotal));
        grand.appendChild(el('span', 'lsb-value', '$' + view.grandTotal));
        section.appendChild(grand);
      }
    }

    root.appendChild(section);
  };

  /**
   * One review row: what it is, why it is here, and the one action it offers.
   *
   * Deliberately keyed and actioned by `entry_id`. Two rows on one ACC render
   * as two items with two buttons — there is no "fix this account", because a
   * cycle read today is evidence about today and cannot speak for a payment
   * recorded three months ago.
   */
  const renderReviewRow = (row) => {
    const item = el('div', 'lsb-review-row');

    const head = el('div', 'lsb-review-head');
    head.appendChild(el('span', 'lsb-review-acc', row.acc || S.reviewNone));
    if (row.amount) head.appendChild(el('span', 'lsb-review-amount', '$' + row.amount));
    item.appendChild(head);

    /*
     * The server's sentence, not a code and not our own wording. It already
     * explains historical rows written under the withdrawn payment-history rule,
     * and re-phrasing it here would give the supplier and the website two
     * different explanations of one row.
     */
    /*
     * EVERY reason, each in the server's own sentence.
     *
     * This rendered only the cycle sentence, which the server sends only when
     * the cycle is unresolved — so a row queued for an unmatched ACC showed an
     * account number, an amount and nothing else, and a row carrying two
     * reasons showed one and hid the other. The hidden one is the job that gets
     * forgotten.
     */
    row.reasonTexts.forEach((text) => item.appendChild(el('div', 'lsb-note', text)));

    const held = state.proposals[row.id] || null;
    const ability = REVIEW.recheckability(row, state.acc);

    const recheck = el('button', 'lsb-link',
      held && held.busy ? S.reviewRechecking : S.reviewRecheck);
    recheck.disabled = ability !== 'ready' || !!(held && held.busy);
    recheck.addEventListener('click', () => { recheckRow(row); });
    item.appendChild(recheck);

    /*
     * Why the button is off, rather than a button that simply does nothing.
     * The provider scopes the cycle read by its own selected account, so this
     * is "not open yet" and never "broken".
     */
    if (ability === 'other_account') {
      item.appendChild(el('div', 'lsb-note', S.reviewOtherAccount));
    } else if (ability === 'no_selection') {
      item.appendChild(el('div', 'lsb-note', S.reviewNoSelection));
    } else if (ability === 'no_cycle_problem') {
      /*
       * The row belongs in the queue and this button is not its answer. Said
       * plainly, because a disabled control with no explanation reads as a
       * broken one — and "open the account" would be advice leading nowhere.
       */
      item.appendChild(el('div', 'lsb-note', S.reviewNoCycleProblem));
    }

    if (held && held.error) {
      item.appendChild(el('div', 'lsb-note lsb-msg', held.error));
    }

    /*
     * Rendered only while the row is still ASKING the question this proposal
     * answers. Otherwise the panel would show a difference against a cycle that
     * has since been decided, with an Apply the server would refuse.
     */
    if (held && held.proposal && REVIEW.hasCycleProblem(row)) {
      item.appendChild(renderProposal(row, held));
    }

    return item;
  };

  /**
   * The difference, and only sometimes a way to act on it.
   *
   * Every branch below except the first is a refusal to offer Apply, and each
   * says why. A button that is present but would be refused teaches the
   * operator that this panel does not work.
   */
  const renderProposal = (row, held) => {
    const box = el('div', 'lsb-review-proposal');
    const proposal = held.proposal;
    const verdict = REVIEW.applyability(proposal);

    const current = proposal.current || {};
    const proposed = proposal.proposed || null;

    const line = (label, cycle) => {
      const r = el('div', 'lsb-row');
      r.appendChild(el('span', 'lsb-label', label));
      r.appendChild(el('span', 'lsb-value', cycle && cycle.billing_due_date
        ? humanDate(cycle.billing_due_date)
        : S.reviewNone));
      return r;
    };

    box.appendChild(line(S.reviewCurrent, current));
    if (proposed) box.appendChild(line(S.reviewProposed, proposed));

    if (verdict === 'unresolved') {
      // The server's refusal reason when it has one; otherwise the general
      // sentence. Never an invented explanation of the provider's state.
      box.appendChild(el('div', 'lsb-note', S.reviewUnresolved));

      return box;
    }

    if (verdict === 'manual_stands') {
      box.appendChild(el('div', 'lsb-note', S.reviewManualStands));

      return box;
    }

    if (verdict === 'no_change') {
      box.appendChild(el('div', 'lsb-note', S.reviewNoChange));

      return box;
    }

    const apply = el('button', 'lsb-record', held.busy ? S.reviewApplying : S.reviewApply);
    apply.disabled = !!held.busy;
    apply.addEventListener('click', () => { applyProposal(row); });
    box.appendChild(apply);

    return box;
  };

  /**
   * The queue itself: collapsed by default, paged by the server.
   *
   * Collapsed because the panel's job is the payment in front of the supplier,
   * and a list of other people's outstanding rows must not push the amount box
   * off the screen. Opening it is what fetches — there is no background poll
   * and no automatic recheck anywhere in this file.
   */
  const renderReview = () => {
    if (!REVIEW) return;

    const section = el('div', 'lsb-review');

    const head = el('div', 'lsb-daily-head');
    head.appendChild(el('strong', 'lsb-daily-title', S.reviewTitle));
    section.appendChild(head);

    const toggle = el('button', 'lsb-link', state.reviewOpen ? S.reviewHide : S.reviewShow);
    toggle.addEventListener('click', () => {
      state.reviewOpen = !state.reviewOpen;
      render();
      // Fetched on OPEN, and only then. A queue nobody is looking at is not
      // worth a request, and polling one is explicitly out of scope.
      if (state.reviewOpen && !state.review && !state.reviewBusy) refreshReview(1);
    });
    section.appendChild(toggle);

    if (state.reviewNotice) {
      section.appendChild(el('div', 'lsb-note lsb-msg', state.reviewNotice));
    }

    if (state.reviewOpen) {
      if (state.reviewError) {
        section.appendChild(el('div', 'lsb-note lsb-msg', state.reviewError));
      } else if (state.reviewBusy && !state.review) {
        section.appendChild(el('div', 'lsb-note', S.reviewLoading));
      } else if (state.review) {
        const rows = REVIEW.rows(state.review);
        const paging = REVIEW.paging(state.review);

        if (rows.length === 0) {
          section.appendChild(el('div', 'lsb-note', S.reviewEmpty));
        } else {
          rows.forEach((row) => section.appendChild(renderReviewRow(row)));

          /*
           * Paging comes from the server's own meta. A queue that assumed page
           * one was everything is the defect this endpoint was repaginated to
           * fix, and inferring "there is more" from the row count would put it
           * straight back one layer up.
           */
          if (paging.hasPrev || paging.hasNext) {
            const nav = el('div', 'lsb-review-nav');

            const prev = el('button', 'lsb-link', S.reviewPrev);
            prev.disabled = !paging.hasPrev || state.reviewBusy;
            prev.addEventListener('click', () => { refreshReview(paging.page - 1); });
            nav.appendChild(prev);

            nav.appendChild(el('span', 'lsb-value',
              S.reviewPage + ' ' + paging.page + '/' + paging.last));

            const next = el('button', 'lsb-link', S.reviewNext);
            next.disabled = !paging.hasNext || state.reviewBusy;
            next.addEventListener('click', () => { refreshReview(paging.page + 1); });
            nav.appendChild(next);

            section.appendChild(nav);
          }
        }
      }
    }

    root.appendChild(section);
  };

  /*
   * `stillCurrent` defaults to "yes" so the callers that are not part of an
   * account selection — a period change, a manual refresh — keep working
   * unchanged. When a selection passes its guard in, the write is abandoned
   * instead of overwriting a newer account's figures.
   */
  const refreshDaily = async (stillCurrent = () => true) => {
    const due = dueDate();
    if (!due || !state.user || !state.user.email) return;

    state.dailyBusy = true;
    render();

    const out = await levent('/api/starlink/provider-billing/daily-summary', {
      due_date: due,
      provider_billing_email: state.user.email,
    });

    // Checked HERE, immediately after the await and before any write — not by
    // the caller after this returns, which is too late: by then the day's
    // figures for the previous account are already on the panel.
    if (!stillCurrent()) return;

    state.dailyBusy = false;
    state.daily = (out.status === 200 && out.json) ? out.json : null;
    render();
  };

  const uploadEvidence = async (files) => {
    const due = dueDate();
    if (!due || state.uploadBusy) return;

    state.uploadBusy = true;
    state.uploadMessage = '';
    render();

    let out;
    try {
      out = await leventUpload('/api/starlink/provider-billing/evidence', {
        evidence_date: due,
        provider_billing_email: (state.user && state.user.email) || '',
      }, files);
    } catch {
      // The same rule a capture follows: an unknown outcome is not a failure.
      // Re-sending the same images is safe, because the server deduplicates by
      // content digest rather than by request.
      state.uploadBusy = false;
      state.uploadMessage = S.uncertain;
      render();
      return;
    }

    state.uploadBusy = false;

    if (out.notPaired) {
      state.uploadMessage = S.notPaired;
    } else if (out.status === 403 && out.json && out.json.code === 'evidence_date_outside_billing_day') {
      state.uploadMessage = S.evidenceWrongDay;
    } else if (out.status === 403) {
      state.uploadMessage = S.forbidden;
    } else if (out.status !== 201) {
      state.uploadMessage = S.evidenceFailed;
    } else {
      const failed = (out.json && Array.isArray(out.json.failed)) ? out.json.failed.length : 0;
      const dup = (out.json && out.json.duplicates) || 0;
      state.uploadMessage = failed > 0 ? S.evidenceFailed
        : dup > 0 ? S.evidenceDuplicate : S.evidenceDone;
    }

    render();
    await refreshDaily();
  };

  // ---- flow ---------------------------------------------------------------

  /*
   * Guarded for a sharper reason than the daily figures: `state.context`
   * carries `operation_type_required`, which decides whether the next capture
   * must name an operation. A stale context does not just look wrong, it
   * changes the capture flow for the account now on screen.
   */
  const refreshContext = async (stillCurrent = () => true) => {
    state.context = null;
    state.error = '';
    render();

    const due = dueDate();
    if (!state.acc || !due) return;

    // The login goes with the ACC so the server can say which mailbox this
    // capture would land in — on an admin login the ACC is the only thing that
    // determines it. The server resolves it again at capture time; nothing
    // echoed back here is trusted.
    const out = await levent('/api/starlink/provider-billing/context',
      { acc: state.acc, due_date: due, provider_billing_email: (state.user && state.user.email) || '' });

    // Before ANY post-await write, including the error branches — a stale
    // failure would put the wrong account's error on the panel just as surely
    // as a stale success.
    if (!stillCurrent()) return;

    if (out.notPaired) { state.error = S.notPaired; render(); return; }
    if (out.status === 403) { state.error = S.forbidden; render(); return; }
    if (out.status !== 200 || !out.json) { state.error = S.failed; render(); return; }

    state.context = out.json;
    render();
  };

  /**
   * Which account selection the panel is currently serving.
   *
   * ## The race this closes
   *
   * `onAccountSelected` awaits provider reads. Switching accounts while one is
   * in flight leaves two invocations alive, and whichever RESOLVES last writes
   * `state.provider` — so account A's document could land after `state.acc` had
   * already become B, and the panel reads `state.provider` for the mailbox, the
   * currency and the due date that reach the capture payload. A fast switch
   * could therefore file account A's details against account B's payment.
   *
   * Per-response identity checking was already present and correct, and could
   * not fix this: each response was about the account its own request named.
   * What was missing is that the ANSWER arrived after the question changed.
   *
   * Every await now carries the generation it started in and abandons its
   * writes if the panel has moved on. Cheap, local, and it needs no request
   * cancellation — a stale response is simply not allowed to commit.
   */
  let selectionGeneration = 0;

  // ---- the Needs Review queue ---------------------------------------------

  /**
   * The queue's own generation, separate from the account selection's.
   *
   * A queue read is not about the selected account — it is the whole authorized
   * workspace — so tying it to `selectionGeneration` would abandon a perfectly
   * good page every time somebody opened a different account. It still needs a
   * guard of its own: pressing «التالي» twice quickly leaves two reads alive,
   * and the slower one must not repaint page one over page two.
   */
  let reviewGeneration = 0;

  const refreshReview = async (page = 1) => {
    if (!REVIEW) return;

    const generation = ++reviewGeneration;
    state.reviewBusy = true;
    state.reviewError = '';
    render();

    /*
     * `levent` is `fetch`, and `fetch` REJECTS on a dropped connection rather
     * than resolving with a status. Without this, a supplier whose Wi-Fi
     * blinked mid-read sat on «جارٍ التحميل…» until they reloaded the page.
     */
    let out;
    try {
      out = await levent('/api/starlink/provider-billing/review', { per_page: 20, page });
    } catch {
      out = null;
    }

    /*
     * Checked immediately after the await and before any write, which is where
     * the Checkpoint 2 races were lost. A newer read owns the busy flag now, so
     * this one must not clear it either — clearing somebody else's spinner is
     * the same class of bug as writing their data.
     */
    if (generation !== reviewGeneration) return;

    state.reviewBusy = false;

    if (!out) { state.reviewError = S.reviewFailed; render(); return; }
    if (out.notPaired) { state.reviewError = S.notPaired; render(); return; }
    if (out.status !== 200 || !out.json) { state.reviewError = S.reviewFailed; render(); return; }

    state.review = out.json;
    render();
  };

  /**
   * Read the provider's current cycle for ONE row and ask LEVANT what it means.
   *
   * ## Why this refuses a row that is not the selected account
   *
   * `readCurrentCycle` takes an ACC and does NOT send it: the provider scopes
   * `/subscriptions/query` by its own session selection. Reading it for a row
   * whose account is not open therefore answers about a DIFFERENT account, and
   * the server would refuse the echoed ACC — correct, and useless as a user
   * experience, because every such row would report a mismatch instead of
   * saying "open this account first".
   *
   * ## The race this guards
   *
   * The read and the proposal are two awaits, and the operator can switch
   * accounts across either. The evidence belongs to the account that was
   * selected when the read STARTED, so both the selection generation and the
   * ACC are pinned, and a response arriving after the panel moved on is
   * abandoned rather than written against whatever is on screen now. This is
   * the Checkpoint 2 family, guarded the same way.
   */
  const recheckRow = async (row) => {
    if (!REVIEW || !row || !row.id) return;
    if (REVIEW.recheckability(row, state.acc) !== 'ready') return;

    const generation = selectionGeneration;
    const acc = state.acc;
    const id = row.id;

    /*
     * The slot's OWN identity, and what makes a spinner cleanable.
     *
     * The first version pinned only the generation and the ACC, so an abandoned
     * recheck returned without touching `busy` — leaving «جارٍ القراءة…» on the
     * row until a reload. Worse, my own harness asserted that stuck state as if
     * it were the correct outcome, which is how a check that pins a bug reads
     * exactly like a check that prevents one.
     *
     * An object identity rather than a counter: the slot is replaced wholesale
     * on every action, so `state.proposals[id] === token` answers "am I still
     * the operation that owns this row" without a second bookkeeping value to
     * keep in step.
     */
    const token = { busy: true, proposal: null, error: '', evidence: null };
    state.proposals[id] = token;
    // A fresh action supersedes the previous one's notice; nothing else clears
    // it, so it stays on screen until the operator acts again.
    state.reviewNotice = '';
    render();

    /** Still the current operation for THIS row, and still the same account. */
    const ours = () => state.proposals[id] === token
      && generation === selectionGeneration
      && acc === state.acc;

    /*
     * Abandonment still has to clean up after itself.
     *
     * When the panel has moved to another account the RESULT is dropped — it is
     * about an account nobody is looking at — but the row must not keep
     * spinning. It goes back to having no proposal at all, which is exactly
     * where it was before the button was pressed.
     */
    const settle = (next) => {
      if (state.proposals[id] !== token) return;

      if (generation !== selectionGeneration || acc !== state.acc) {
        delete state.proposals[id];
        render();

        return;
      }

      state.proposals[id] = next;
      render();
    };

    let cycle = null;
    try {
      cycle = await readCurrentCycle(acc);
    } catch {
      settle({ busy: false, proposal: null, error: S.reviewReadFailed, evidence: null });

      return;
    }

    if (!ours()) { settle(null); return; }

    let out;
    try {
      out = await levent(
        '/api/starlink/provider-billing/entries/' + encodeURIComponent(id) + '/cycle-proposal',
        { provider_current_cycle: cycle },
      );
    } catch {
      // A read that never reached LEVANT. Nothing was written anywhere, so the
      // row simply goes back to offering the button.
      settle({ busy: false, proposal: null, error: S.reviewFailed, evidence: null });

      return;
    }

    if (!ours()) { settle(null); return; }

    if (!out || out.status !== 200 || !out.json || !out.json.proposal) {
      settle({ busy: false, proposal: null, error: S.reviewFailed, evidence: null });

      return;
    }

    /*
     * The evidence is kept BESIDE the proposal, because the apply re-sends it
     * and the server re-runs the resolver over it. Re-reading the provider at
     * apply time would let the operator approve one cycle and commit another.
     */
    settle({ busy: false, proposal: out.json.proposal, error: '', evidence: cycle });
  };

  /**
   * Apply a proposal the operator explicitly accepted.
   *
   * The `expected` snapshot is the COMPLETE row state the proposal was formed
   * against, built by the module so a null month cannot be dropped into an
   * absent key — the server refuses an incomplete snapshot precisely because
   * "missing" must never be able to mean "matches".
   *
   * ## The queue is re-read, and the row is not removed locally
   *
   * A cycle correction resolves ONE reason. The row may still need review for
   * an unmatched ACC or a contradicted invoice attribution, and only the server
   * knows — `ProviderBillingReviewReasons` is the single authority. Dropping the
   * item on a 200 would hide work that is still outstanding.
   */
  const applyProposal = async (row) => {
    if (!REVIEW || !row || !row.id) return;

    const held = state.proposals[row.id];
    if (!held || !held.proposal || !held.evidence) return;
    if (REVIEW.applyability(held.proposal) !== 'apply') return;

    /*
     * The proposal describes a question the row may no longer be asking.
     *
     * Proposals live in their own slot and survive a queue refresh, so a row
     * whose cycle was resolved in between — by another operator, or by this
     * one's earlier apply — could still be sitting under a stale Apply button.
     * The server refuses it now, and this refuses to ask.
     */
    if (!REVIEW.hasCycleProblem(row)) return;

    const id = row.id;
    const token = Object.assign({}, held, { busy: true, error: '' });
    state.proposals[id] = token;
    state.reviewNotice = '';
    render();

    let out;
    let reached = true;
    try {
      out = await levent(
        '/api/starlink/provider-billing/entries/' + encodeURIComponent(id) + '/cycle-corrections',
        {
          provider_current_cycle: held.evidence,
          expected: REVIEW.expectedFrom(held.proposal),
        },
      );
    } catch {
      // The POST may have COMMITTED before the connection died. This is the
      // one place in the panel where "it failed" would be a guess.
      reached = false;
    }

    // Somebody acted on this row again while the write was in flight; that
    // operation owns the slot now.
    if (state.proposals[id] !== token) return;

    /*
     * An UNKNOWN outcome is not a failure and must not be replayed.
     *
     * The proposal is dropped rather than re-offered: re-enabling Apply after a
     * write that may have landed invites a second identical correction, and the
     * row's own state is no longer something this panel can assert. The queue is
     * re-read instead, and whatever the server says is what the operator sees.
     */
    if (!reached) {
      delete state.proposals[id];
      /*
       * Set on the NOTICE rather than the error, and it has to outlive the
       * refresh below — which is the whole point of the message. Re-reading the
       * queue is what makes the row truthful again; the notice is what tells
       * the operator why it may have changed under them.
       */
      state.reviewNotice = S.reviewApplyUnknown;
      render();
      await refreshReview(REVIEW.paging(state.review).page);

      return;
    }

    if (!out || out.status !== 200) {
      // A refusal the server STATED. Nothing was written, so the proposal stays
      // on screen with its reason.
      state.proposals[id] = Object.assign({}, held, { busy: false, error: S.reviewApplyFailed });
      render();

      return;
    }

    // The proposal is spent: it described a row that has since changed, and
    // leaving it on screen would offer Apply a second time.
    delete state.proposals[id];

    await refreshReview(REVIEW.paging(state.review).page);
  };


  const onAccountSelected = async (acc) => {
    if (acc === state.acc) return;
    const generation = ++selectionGeneration;
    const current = () => generation === selectionGeneration;

    state.acc = acc;
    state.provider = null;
    state.cycle = null;
    state.cycleNote = '';
    /*
     * Raised BEFORE the first render, so no frame of this selection is ever
     * drawn in the ambiguous state. An abandoned selection deliberately does
     * NOT lower it: a newer selection has already raised it and owns it, and
     * lowering somebody else's flag is the same class of bug as writing their
     * data.
     */
    state.cycleReadPending = true;
    state.context = null;
    /*
     * A different account is a different payment: the key, the note and the
     * previous confirmation all belong to the one before it.
     *
     * `period` resets too, and that one is not cosmetic. It used to persist, so
     * a supplier who settled ONE late invoice left the panel on "السابقة
     * المتأخرة" and every account they opened afterwards defaulted to the
     * previous due date — which the server turns into a billing month, so the
     * money would land in the wrong month's ledger. The upcoming invoice is the
     * safe default, and the selector now names the date it resolved to, so a
     * genuinely late payment is one visible click away.
     */
    /*
     * The keys are deliberately NOT cleared here.
     *
     * They are held per ACC, so moving to B neither disturbs A's key nor lets B
     * see it — and if A's submission is still in flight, or ended with an
     * unknown outcome, its key has to survive this switch or a deliberate retry
     * of A becomes a second payment.
     */
    state.acknowledgeDuplicate = false;
    state.error = '';
    state.note = '';
    state.operation = '';
    /*
     * A's manual cycle start never reaches B.
     *
     * Cleared here rather than filtered at submit time, because the panel also
     * RENDERS these values — leaving them would show B's operator a date
     * chosen for A and let them record it by pressing the button they were
     * already looking at.
     */
    state.fallbackDay = '';
    state.fallbackMonth = '';
    state.fallbackYear = '';
    state.confirmed = null;
    if (amountInput) amountInput.value = '';
    render();

    let provider = null;
    try {
      provider = await readSelectedAccount(acc);
    } catch {
      provider = null;
    }
    if (!current()) return;
    state.provider = provider;

    /*
     * The billing cycle, read once per account selection.
     *
     * A thrown read and a provider that published no cycle are recorded as
     * DIFFERENT notes. Collapsing them is the defect that let a `ReferenceError`
     * survive three releases looking exactly like an account with no history,
     * and both still fail closed to the same Needs Review outcome on the server.
     */
    let cycle = null;
    let cycleNote = '';
    try {
      cycle = await readCurrentCycle(acc);
      if (!cycle) cycleNote = 'cycle_absent';
    } catch (error) {
      cycle = null;
      cycleNote = 'cycle_read_failed:' + String((error && error.message) || 'unknown').slice(0, 24);
    }
    if (!current()) return;
    state.cycle = cycle;
    state.cycleNote = cycleNote;
    /*
     * Lowered for EVERY outcome — a published cycle, an absence, and a read
     * that threw. A failed read is not a reason to keep the panel blocked: it
     * is not eligible for the manual fallback either, so the ordinary
     * fail-closed capture must stay available exactly as it is today.
     */
    state.cycleReadPending = false;

    if (!state.user) {
      const user = await readProviderUser();
      if (!current()) return;
      state.user = user;
    }

    render();
    await refreshContext(current);
    if (!current()) return;
    await refreshDaily(current);
  };

  /**
   * Is the panel in supplier-fallback mode for the account on screen?
   *
   * Asked by the render (whether to show the controls) and by the submit
   * (whether a date may be sent at all), so the two cannot disagree about the
   * same account — which is how a control appears for a capture that then
   * refuses, or a date reaches a payload the panel never offered.
   */
  const inFallbackMode = () => !!FALLBACK
    && !!state.acc
    && FALLBACK.isEligible(state.cycle, state.cycleNote, state.acc);

  /** The chosen start as one date, or null while it is not a real day. */
  const chosenFallbackDate = () => (FALLBACK
    ? FALLBACK.composeDate(state.fallbackDay, state.fallbackMonth, state.fallbackYear)
    : null);

  /**
   * Whether Record may fire.
   *
   * In fallback mode the date is REQUIRED locally — the server would accept
   * the capture without it and leave the row unresolved, which is precisely the
   * gap the supplier opened this panel to close. Blocking here is a UX
   * decision, not a safety one.
   */
  const recordBlockedReason = () => {
    /*
     * Asked before anything else, because during the read the panel does not
     * yet know whether this is a fallback account at all — and "I do not know"
     * must never render as "no date is needed".
     */
    if (state.cycleReadPending) return S.cyclePending;

    if (!inFallbackMode()) return '';
    if (chosenFallbackDate() !== null) return '';

    const started = state.fallbackDay !== '' || state.fallbackMonth !== '' || state.fallbackYear !== '';
    const complete = state.fallbackDay !== '' && state.fallbackMonth !== '' && state.fallbackYear !== '';

    // An impossible date and an unfinished one are different mistakes and read
    // differently on screen: one is "you are not done", the other is "that day
    // does not exist".
    return started && complete ? S.fallbackInvalid : S.fallbackNeeded;
  };

  const submit = async () => {
    if (state.busy) return;

    /*
     * The same guard the button renders from, re-asked here.
     *
     * A disabled button is a rendering fact and `submit()` is reachable without
     * it — a keypress, a re-entrant call, a render that has not run yet. Two
     * places deciding one rule is how the rule becomes decorative, so both ask
     * the same function and the message the operator sees is the one that
     * actually stopped them.
     */
    const blocked = recordBlockedReason();
    if (blocked !== '') {
      state.error = blocked;
      render();

      return;
    }

    /*
     * The account this submission is FOR, pinned before the first await.
     *
     * `submit()` makes two provider reads and then POSTs. The selection guard
     * added for `onAccountSelected` does not reach an already-running submit,
     * so without this the sequence
     *
     *     attribution request for A starts
     *     operator switches to B
     *     selection state becomes B
     *     the old submit resumes
     *
     * lets one payload mix evidence read from A with `state.acc` now naming B —
     * a cross-account financial record, which is the worst thing this file could
     * produce.
     *
     * The reads below use `submitAcc` rather than `state.acc`, and the
     * submission is abandoned if the panel has moved. Deliberately ABANDONED
     * rather than completed against A: finishing a payment the operator has
     * visibly navigated away from would commit money on their behalf without
     * their attention on it. They can submit again, on purpose.
     */
    const submitGeneration = selectionGeneration;
    const submitAcc = state.acc;
    const submitIsCurrent = () => submitGeneration === selectionGeneration && state.acc === submitAcc;

    const amount = (amountInput && amountInput.value || '').trim();

    /*
     * Whole dollars, checked as a STRING.
     *
     * `Number(amount) <= 0` was the obvious spelling and is the one thing this
     * file must not do: coercing money to a JavaScript number, even to compare
     * it. The contract is integer syntax — `115`, never `115.00` and never
     * `115.5` — so `^\d+$` says all of it, and "not all zeros" is the rest.
     * The server applies exactly this rule again in `UsdAmount`; this is a
     * courtesy so the supplier learns before the round trip.
     */
    if (!/^\d{1,6}$/.test(amount) || /^0+$/.test(amount)) {
      state.error = S.needAmount;
      render();
      return;
    }
    const due = dueDate();
    /*
     * The ACC is read off the provider's own page and is never typed.
     *
     * If the page has not told us which account is selected we do not guess and
     * we do not offer a text box — a hand-entered ACC is the one field nobody
     * can check, and it becomes an immutable financial snapshot. Better to say
     * so and let the supplier open the account.
     */
    if (!state.acc) {
      state.error = S.accMissing;
      render();

      return;
    }

    if (!due) return;

    /*
     * Direct mode only. The server refuses a missing operation anyway; failing
     * here means the supplier is told before the round trip, and the panel
     * never guesses the mode — `operation_type_required` came from the server.
     */
    if (state.context && state.context.operation_type_required && !state.operation) {
      state.error = S.needOperation;
      render();

      return;
    }

    /*
     * The operation this submission is FOR, pinned like `submitAcc` and for the
     * same reason.
     *
     * The select is rebuilt on every render and is not disabled while a
     * submission is in flight, so the supplier can change it during the payment
     * read. Reading `state.operation` afterwards would let a submission be
     * recorded under one operation having waited under another's policy — and
     * on a mailbox login, where the server assigns the operation, there is no
     * operation at all and the answer is the ordinary one.
     *
     * Pinned AFTER the validation above, so the value carried here is the
     * validated one.
     */
    const submitOperation = (state.context && state.context.operation_type_required)
      ? state.operation
      : '';
    const submitDelays = paymentRetryDelays(submitOperation);

    /*
     * Read the note ONCE, here, and send that captured value.
     *
     * `render()` runs before the request and rebuilds the field, so reading it
     * afterwards would read a fresh empty input and silently drop what the
     * supplier typed. The captured value is also what a retry sends, which is
     * the point of the idempotency key: one submission means one payment, note
     * included.
     */
    const note = (noteInput && noteInput.value || '').trim().slice(0, 1000);

    // Minted once per ACC and reused until the server confirms THAT account's
    // payment. See `state.submissionUuids`.
    if (!state.submissionUuids[submitAcc]) state.submissionUuids[submitAcc] = uuid();
    const submissionUuid = state.submissionUuids[submitAcc];

    state.busy = true;
    state.error = '';
    render();

    // Read BEFORE the submission, so the payment and its invoices travel
    // together and the server decides once. It cannot fail the capture.
    const attribution = await readInvoiceAttribution(submitAcc, submitDelays);
    if (!submitIsCurrent()) { state.busy = false; render(); return; }

    /*
     * The last gate before money is recorded.
     *
     * Checked again here rather than only after the read: the payment lookup
     * above is awaited, so the operator can switch accounts between it and this
     * line. Nothing has been sent yet, so abandoning costs nothing —
     * and the account's key is untouched, so if they come back and submit the
     * same payment it is still the same submission rather than a second one.
     */
    if (!submitIsCurrent()) { state.busy = false; render(); return; }

    let out;
    try {
      out = await levent('/api/starlink/provider-billing/entries', {
        submission_uuid: submissionUuid,
        // The account pinned at the start, never the panel's current one.
        acc: submitAcc,
        provider_billing_email: (state.user && state.user.email) || '',
        provider_subject_id: (state.user && state.user.subjectId) || '',
        amount_usd: amount,
        due_date: due,
        provider_currency: (state.provider && state.provider.currency) || null,
        // Absent, not empty: the server distinguishes "no note" from a note, and
        // an empty string is neither of them.
        supplier_note: note || undefined,
        // Absent on the mailbox path, where the server assigns it and a client
        // that sent one would be describing a different workflow.
        // The pinned value, not the live select — see `submitOperation`.
        operation_type: submitOperation || undefined,
        acknowledge_duplicate: state.acknowledgeDuplicate || undefined,
        /*
         * The provider's own record of the payment, when one was identified.
         *
         * Evidence, never a conclusion. The server turns a VERIFIED payment
         * into `paid_on`, `billing_month`, `provider_paid_at` and the payment
         * public id, which is why this read survived the invoice retirement
         * that removed everything around it: the day a payment is filed under
         * is not an invoice question.
         *
         * `provider_invoices` is no longer sent. The owner retired the invoice
         * linkage, so there is nothing for the server to attach and a capture
         * simply records its attribution as unresolved — already the ordinary
         * outcome under register-then-pay.
         */
        provider_payment: attribution.payment || undefined,
        /*
         * WHY attribution did not resolve, when it did not.
         *
         * Diagnostic only: the server derives the STATE from the evidence and
         * validates this against its own allow-list, so a client cannot assert
         * an outcome by writing a note. It exists because every extension-side
         * failure used to collapse into one server-side string and there was no
         * way to tell "not propagated yet" from "not on page 0".
         */
        provider_attribution_note: attribution.note || undefined,
        /*
         * The billing CYCLE, as the provider published it for this account.
         *
         * Forwarded raw and deliberately without a verdict: no month, no due
         * date, no state. Which field decides a billing month is a financial
         * rule, and it belongs on the server where it is tested and can be
         * corrected without fifty people reinstalling anything.
         *
         * `subscriptionNumber` is NOT sent. The server resolves nothing with it
         * — it has always equalled the ACC, so it is one signal rather than two
         * — and carrying evidence nobody reads is noise on a financial path.
         * `billingDayOfMonth` IS sent, because the server still snapshots it.
         */
        provider_current_cycle: state.cycle || undefined,
        /*
         * WHY there is no cycle, when there is none.
         *
         * Allow-listed on the server, which derives the STATE from the evidence
         * — so this reports what was seen and can never assert an outcome. A
         * provider that published no cycle and a read that THREW are different
         * notes: collapsing those two is what let a `ReferenceError` survive
         * three releases looking exactly like an ordinary absence.
         */
        provider_current_cycle_note: state.cycle ? undefined : (state.cycleNote || undefined),

        /*
         * The supplier's chosen cycle start, and ONLY in fallback mode.
         *
         * Both conditions matter. The mode check means a date left over from a
         * panel state that has since changed is never sent; composing to null
         * means an unfinished or impossible choice is never sent. The server
         * refuses an assertion its own evidence does not support, so sending
         * one outside this narrow case would turn a capture into a 422 and lose
         * the supplier their payment for no reason.
         */
        supplier_cycle_start: inFallbackMode() ? (chosenFallbackDate() || undefined) : undefined,

        /*
         * ---- the transition payload is gone --------------------------------
         *
         * `provider_payment_history`, `provider_history_note` and the top-level
         * `billing_day_of_month` were sent so one build could work against both
         * the old payment-attempt server and the new cycle one. That server
         * landed, `BillingPeriodResolver` was deleted with it, and a grep of the
         * backend finds no reader for any of the three.
         *
         * They cost up to ten sequential provider requests on every Record, for
         * data nothing consumes. The server still ACCEPTS them, so an older
         * installed extension is unaffected.
         *
         * The account's billing day still reaches the server — inside
         * `provider_current_cycle`, from the cycle document, which is the field
         * the column has always been snapshotted from.
         */
      });
    } catch {
      /*
       * The outcome is UNKNOWN, not failed.
       *
       * The request may have committed and lost its response. Saying "failed"
       * here invites the supplier to type the amount again, and a second entry
       * is a second cost. The key is kept under this ACC, so coming back to it
       * and pressing the same button is safe — the server answers with the
       * entry it already has.
       */
      state.busy = false;
      // The uncertainty belongs to A. If the panel has moved to B, say nothing:
      // B did not submit anything and must not be told a payment is in doubt.
      if (submitIsCurrent()) {
        state.error = S.uncertain;
        render();
      }
      return;
    }

    /*
     * The last window, and the one a pre-POST guard cannot close.
     *
     * The account can change while `/entries` is IN FLIGHT. Everything below
     * writes to the panel — the busy flag, the errors, the confirmation, the
     * cleared inputs — and the panel now belongs to B. A's answer may not
     * touch it.
     *
     * What still has to happen regardless is anything that is a fact about A:
     * its key is dropped on a confirmed success below, because otherwise a
     * committed payment would keep a live key and a later visit to A could
     * replay it.
     */
    const landedOnItsOwnAccount = submitIsCurrent();

    state.busy = false;

    if (out.notPaired) {
        if (landedOnItsOwnAccount) { state.error = S.notPaired; render(); }

        return;
    }

    if (out.status === 409 && out.json && out.json.code === 'provider_billing_duplicate_exists') {
      /*
       * `acknowledgeDuplicate` arms the NEXT submission to say "yes, really a
       * second payment". Setting it while B is on screen would arm B's
       * submission on the strength of A's duplicate — the panel would then wave
       * through a genuine duplicate for a different account.
       */
      if (landedOnItsOwnAccount) {
        state.acknowledgeDuplicate = true;
        state.error = S.duplicate;
        render();
      }

      return;
    }
    if (out.status === 403) {
        if (landedOnItsOwnAccount) { state.error = S.forbidden; render(); }

        return;
    }
    if (out.status !== 200 && out.status !== 201) {
      // Errors stay on screen until the state changes. No auto-dismiss: a
      // financial failure that fades is a failure nobody acted on. But A's
      // failure is not B's, and showing it under B would have somebody chasing
      // a problem on the wrong account.
      if (landedOnItsOwnAccount) {
        state.error = S.failed + (out.json && out.json.code ? ' — ' + out.json.code : '');
        render();
      }

      return;
    }

    /*
     * Committed — and THIS part runs whichever account is on screen.
     *
     * The key belongs to the ACC that was paid, and its job is done: leaving it
     * alive would let a later visit to that account replay a payment the server
     * has already recorded. Dropping it is a fact about A, not a UI update, so
     * it is not behind the panel guard.
     */
    delete state.submissionUuids[submitAcc];

    /*
     * Everything from here IS a UI update for the account that submitted. If
     * the operator has moved on, A's success must not clear B's amount field,
     * empty B's note, or print a confirmation over B's panel — the money is
     * recorded either way and the ledger is the record of it.
     */
    if (!landedOnItsOwnAccount) return;

    state.acknowledgeDuplicate = false;
    if (amountInput) amountInput.value = '';
    // Cleared with it: the next account is a different payment, and a note or
    // an operation carried over silently would describe the wrong one.
    state.note = '';
    state.operation = '';
    if (noteInput) noteInput.value = '';
    /*
     * Confirm what was committed, taking the amount from the SERVER's answer.
     *
     * The supplier's next act is to move to another account, and a form that
     * simply empties itself is indistinguishable from one that lost the entry.
     * Echoing the recorded amount means a `200` replay confirms the ORIGINAL —
     * exactly the fact somebody needs when they are unsure whether they already
     * did this one.
     */
    state.confirmed = {
      amount: (out.json && out.json.entry && out.json.entry.amount_usd) || amount,
      // The account that was actually PAID, not whichever one the panel is
      // showing. Even reached only when the two agree, live `state.acc` would
      // be the wrong thing to record: the committed fact is the pinned one.
      acc: submitAcc,
      due,
    };
    state.error = (out.json && out.json.match_state && out.json.match_state !== 'matched')
      ? S.review : '';
    await refreshContext(submitIsCurrent);
    // A recorded payment changes the day's totals, and can turn the evidence
    // line from "nothing to warn about" into "no invoices for today yet".
    await refreshDaily(submitIsCurrent);
  };

  // ---- wiring -------------------------------------------------------------

  window.addEventListener('message', (event) => {
    // Same-window, same-origin, and our own marker. A message failing any of
    // the three is another page talking, not the account switcher.
    if (event.source !== window) return;
    if (event.origin !== window.location.origin) return;
    const d = event.data;
    if (!d || d.source !== 'levant-supplier-billing' || d.type !== 'acc') return;
    if (typeof d.acc !== 'string') return;
    onAccountSelected(d.acc);
  });

  // The panel exists from the first paint, saying "no account selected", so the
  // supplier never wonders whether the tool loaded.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', render, { once: true });
  } else {
    render();
  }

  /*
   * A smaller window must not strand the panel.
   *
   * Re-clamped rather than reset: the supplier's chosen corner is kept when it
   * still fits, and only pulled inward when it no longer does. Not persisted —
   * shrinking a window is not a decision about where the panel lives, and
   * saving it would mean a laptop session permanently rewrote the position
   * chosen on a monitor.
   */
  window.addEventListener('resize', () => {
    if (root && state.position) placeAt(state.position);
  });

  // The host page is a SPA that replaces large parts of the DOM. One cheap
  // check keeps the panel mounted without watching every mutation.
  setInterval(() => { if (!root || !document.body.contains(root)) render(); }, 2000);
})();
