/*
 * «إعادة التفعيل» — the two reactivation paths proven against Starlink, and
 * nothing else.
 *
 * ## The one request (proven twice, 2026-09-27, a human pressing the button)
 *
 *     POST /api/webagg/v1/public/subscriptions/line/{subscriptionReferenceId}
 *          /product/{productId}/update?schedule=false
 *     Content-Type: application/json, body {}
 *     -> 200 {"errors":[],"warnings":[],"information":[],"isValid":true}
 *
 * The reference is the line's own and is unchanged afterwards.
 *
 * **Path 1 — an ENDED line, on the product it already has.** Before: `active`
 * false, not paused / suspended / standby, `canChangeService` true, `endDate`
 * in the past, no pool ID (a `consumeFromPool` flag alone is not one), the
 * current product offered back as one plain variant. After: `active` true,
 * `endDate` null, the same product.
 *
 * **Path 2 — a line the employee put into STANDBY.** When the stopped line is
 * not offered the plan it needs, the employee puts it into Standby by hand in
 * Starlink (that write was never captured, so it is not automated), and the
 * normal plans appear. Standby is what `OPS_LINE_STATE` says it is — the
 * line's `isStandby`, confirmed by its current product's own `isStandby` —
 * never a product id: the first capture's line sat on `cy-standby-mode`,
 * M1696's (2026-10-04) on `gr-standby-mode`, and the id check refused it as
 * «not in Standby» while the panel showed it in Standby. Before: Standby,
 * `isStandbyPending` false, `active` true, `canChangeService` true.
 *
 * The line comes back on the package LEVANT RECORDED for it — Standby never
 * overwrites that (`provider_standby_transitional`) — and nothing else:
 * LEVANT names every offered product with the mapping a sync writes with
 * (`offered_plans`, `ProviderPlanValue`), and the target is the ONE offered
 * product of that package. None, several, or no recorded package is a
 * refusal; Residential and Standby are never a package. Company policy is
 * always «from now» — the one variant with `effectiveTimestamp` null, which
 * Starlink's client sends as `schedule=false`; a product offered only for the
 * next billing date is refused, never scheduled. After: `active` true,
 * `isStandby` false, `endDate` null, the target product.
 *
 * Starlink's own Resume (a PUT on the subscription line) is proven too and is
 * NOT used here: it only cancels a stop that was scheduled and has not
 * happened. An ACTIVE line moved to another plan is «تغيير الباقة», captured
 * on 2026-10-03 and done by plan-change.js through this file's request — not
 * from here.
 *
 * ## Money
 *
 * The price is what change-options says, and the confirmation shows all of
 * it. «From now» carries CREDITS as negative lines (`transactionType` 2) beside
 * the charges — the captured Unlimited was 84.54 charged, 25.36 credited,
 * 59.18 due now — so a credit is valid, kept apart and shown, never dropped.
 * The amount due now is the provider's own `oneTimeAmount`, and it must equal
 * its lines exactly, in whole cents, or nothing is sent. Nothing here decides
 * what LEVANT charges; that is the plan's identity.
 *
 * ## The last word before the write
 *
 * The dialog can stay open for minutes, and the captured Standby proration
 * moved with time. So what the employee confirmed is never the authority for
 * the write: `preflight()` re-runs the same evaluator on a FRESH read taken
 * after Confirm, requires the same line, path, reference and product, and
 * compares every figure the employee saw. A different state is a stop; a
 * different figure is a new confirmation on the new figures.
 *
 * ## Pure
 *
 * No request, no DOM, no clock of its own: the caller passes the provider
 * documents and `now`. Executed under Node by `tests/Support/ops-reactivation.mjs`.
 */
(() => {
  const REFERENCE = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const PRODUCT = /^[a-z0-9][a-z0-9-]{0,127}$/;
  const SERVICE_LINE = /^SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/;
  const CODE = /^[A-Za-z0-9_.:-]{1,64}$/;

  const PACKAGES = new Set(['100gb', 'unlimited']);

  /** Credits come as negative lines of this transaction type. */
  const CREDIT_TRANSACTION = 2;

  /*
   * There is no product table here, and none may come back. Until 0.10.7
   * this file held captured `cy-` ids — `PLAN_PACKAGES` (which package a
   * product is), `SUPPORTED_PLANS` (its name) and `STANDBY_PRODUCT_ID` —
   * and every account on Starlink's `gr-` catalogue was refused by them:
   * as «not in Standby» here, as an unsupported plan in «تغيير الباقة». A
   * product's LEVANT package is the SERVER's word for the read
   * (`provider_plan`, `offered_plans` — `ProviderPlanValue`), and Standby is
   * `OPS_LINE_STATE`'s answer from Starlink's own flags.
   *
   * Recognised is not trusted (owner, 2026-10-04; 0.10.8). The server says
   * HOW it knows a product's package: `known_product_id` (an id it has seen)
   * or `description` (Starlink's words alone). Both are shown and compared;
   * a provider write — this Standby reactivation, «تغيير الباقة» — goes only
   * to a product the server knows by id. A new catalogue is read from its
   * words, refused for a write, and becomes writable when its id is added
   * to the SERVER's map after a read-only capture: no extension release.
   */
  const TRUSTED_PLAN_SOURCE = 'known_product_id';

  /**
   * LEVANT's naming of one offered product — its own key only, never an
   * inherited one — as `{package, source}`, or null.
   */
  function offeredPlanOf(offered, productId) {
    if (!offered || typeof offered !== 'object' || typeof productId !== 'string') return null;
    if (!Object.prototype.hasOwnProperty.call(offered, productId)) return null;
    const plan = offered[productId];
    return plan && typeof plan === 'object' ? plan : null;
  }

  /** The one rule for a provider write: the server named this product by an id it knows. */
  const isTrustedForProviderWrite = (plan) => !!plan && plan.source === TRUSTED_PLAN_SOURCE;

  const PATH_ENDED_LINE = 'ended_line';
  const PATH_STANDBY = 'standby';

  const R = {
    // Starlink holds the ACCOUNT for an unpaid bill (`PastDueBillingSuspension`):
    // nothing is reactivated until it is paid.
    BILLING_SUSPENDED: 'billing_suspended',
    NO_SUBSCRIPTION: 'no_subscription',
    STATE_UNREADABLE: 'state_unreadable',
    ALREADY_ACTIVE: 'already_active',
    PAUSED: 'paused',
    SUSPENDED: 'suspended',
    STANDBY: 'standby',
    NOT_STANDBY: 'not_standby',
    STANDBY_PENDING: 'standby_pending',
    STANDBY_NOT_ACTIVE: 'standby_not_active',
    PENDING_ACTIVATION: 'pending_activation',
    RESUME_PATH: 'resume_path',
    CANNOT_CHANGE: 'cannot_change_service',
    NOT_ENDED: 'not_ended',
    DATA_POOL: 'data_pool',
    DELAYED_PRODUCT: 'delayed_product',
    NO_REFERENCE: 'no_reference',
    NO_PRODUCT: 'no_product',
    OPTIONS_UNREADABLE: 'options_unreadable',
    PENDING_PRODUCT: 'pending_product',
    CURRENT_PRODUCT_MISMATCH: 'current_product_mismatch',
    PRODUCT_DEPRECATED: 'product_deprecated',
    NOT_OFFERED: 'not_offered',
    // The Standby target, decided by LEVANT's recorded package.
    LEVANT_ACCOUNT_UNMATCHED: 'levant_account_unmatched',
    LEVANT_PLAN_UNAVAILABLE: 'levant_plan_unavailable',
    LEVANT_RECORD_HIDDEN: 'levant_record_hidden',
    DEVICE_NOT_RECORDED: 'device_not_recorded',
    STORED_PACKAGE_UNKNOWN: 'stored_package_unknown',
    PACKAGE_NOT_OFFERED: 'package_not_offered',
    AMBIGUOUS_TARGET: 'ambiguous_target',
    // LEVANT recognises the target only from Starlink's words: shown, never written to.
    PROVIDER_PRODUCT_NOT_TRUSTED: 'provider_product_not_trusted',
    UNSUPPORTED_OPTION: 'unsupported_option',
    SCHEDULED_OPTION: 'scheduled_option',
    NO_IMMEDIATE_VARIANT: 'no_immediate_variant',
    AMBIGUOUS_IMMEDIATE_VARIANT: 'ambiguous_immediate_variant',
    PRICING_UNREADABLE: 'pricing_unreadable',
    SURCHARGE_UNREADABLE: 'surcharge_unreadable',
    NO_PAYMENT_METHOD: 'no_payment_method',
    // Only after Confirm, when the fresh read no longer matches the dialog.
    SERVICE_LINE_CHANGED: 'service_line_changed',
    ACCOUNT_CHANGED: 'account_changed',
    PATH_CHANGED: 'path_changed',
    REFERENCE_CHANGED: 'reference_changed',
    PRODUCT_CHANGED: 'product_changed',
    TARGET_WITHDRAWN: 'target_withdrawn',
  };

  /** The refusals an employee can clear by putting the line into Standby first. */
  const STANDBY_WOULD_HELP = [R.NOT_OFFERED, R.PRODUCT_DEPRECATED];

  const content = (doc) => (doc && typeof doc === 'object' && doc.content && typeof doc.content === 'object' ? doc.content : null);
  const present = (v) => v !== null && v !== undefined && v !== '' && !(Array.isArray(v) && v.length === 0);
  const currency = (v) => (typeof v === 'string' && /^[A-Z]{3}$/.test(v.trim()) ? v.trim() : null);

  /** Whole cents, or null for anything that is not a finite number. */
  const cents = (v) => (typeof v === 'number' && Number.isFinite(v) ? Math.round(v * 100) : null);
  const amount = (c) => c / 100;

  /** A provider instant, or null when it is not one. */
  function instant(v) {
    if (typeof v !== 'string' || v.trim() === '') return null;
    const t = Date.parse(v);
    return Number.isFinite(t) ? t : null;
  }

  /** YYYY-MM-DD of a provider instant as the provider wrote it — no timezone shift. */
  function calendarDay(v) {
    if (typeof v !== 'string') return null;
    const m = /^(\d{4}-\d{2}-\d{2})/.exec(v.trim());
    return m ? m[1] : null;
  }

  const subscriptionOf = (serviceLine) => {
    const line = content(serviceLine);
    return line && line.subscription && typeof line.subscription === 'object' ? line.subscription : null;
  };

  /**
   * What one variant costs, or why it cannot be read.
   *
   * Charges are non-negative lines; credits are negative lines of transaction
   * type 2. Any other combination is a structure this code has not seen and
   * is refused. The amount due now is `oneTimeAmount`, which must EQUAL the
   * lines' sum in whole cents. This allowed a one-cent difference until the
   * final review: the documented rule was always "to the cent", and there is
   * no provider evidence of a rounding gap that would need a tolerance.
   *
   * @returns {{ok: true, recurring: object, dueNow: object} | {ok: false, reason: string}}
   */
  function priceVariant(variant, current) {
    const refuse = { ok: false, reason: R.PRICING_UNREADABLE };

    const recurringCents = cents(variant.recurringAmount);
    const recurringCharges = Array.isArray(variant.recurringCharges) ? variant.recurringCharges : null;
    if (recurringCents === null || recurringCents < 0 || !recurringCharges) return refuse;
    const recurringCurrency = currency(recurringCharges[0] && recurringCharges[0].isoCurrencyCode)
      || currency(current && current.isoCurrencyCode);
    if (!recurringCurrency) return refuse;
    if (recurringCharges.some((c) => !c || currency(c.isoCurrencyCode) !== recurringCurrency)) return refuse;

    const lines = Array.isArray(variant.immediateCharges) ? variant.immediateCharges : null;
    const oneTime = cents(variant.oneTimeAmount);
    if (!lines || oneTime === null || oneTime < 0) return refuse;

    const chargeCents = [];
    const creditCents = [];
    let dueCurrency = null;
    for (const line of lines) {
      const c = cents(line && line.amount);
      const cur = currency(line && line.isoCurrencyCode);
      if (c === null || !cur) return refuse;
      if (dueCurrency !== null && cur !== dueCurrency) return refuse;
      dueCurrency = cur;
      if (c === 0) continue;
      if (c > 0 && line.transactionType !== CREDIT_TRANSACTION) chargeCents.push(c);
      else if (c < 0 && line.transactionType === CREDIT_TRANSACTION) creditCents.push(c);
      else return refuse;
    }

    const total = [...chargeCents, ...creditCents].reduce((sum, c) => sum + c, 0);
    if (total !== oneTime) return refuse;

    return {
      ok: true,
      recurring: {
        amount: amount(recurringCents),
        currency: recurringCurrency,
        effectiveDate: calendarDay(recurringCharges[0] && recurringCharges[0].effectiveTimestamp),
      },
      dueNow: {
        amount: amount(oneTime),
        currency: dueCurrency || recurringCurrency,
        charges: chargeCents.map(amount),
        credits: creditCents.map(amount),
      },
    };
  }

  /**
   * One offered product, priced — or why it cannot be.
   *
   * The plan-selection half of any plan update, deliberately independent of
   * WHICH product: reactivation asks it for the line's own product (path 1)
   * or the plan the employee chose (path 2), and «تغيير الباقة» asks it for
   * the approved request's target (plan-change.js).
   *
   * Selection is explicit: an immediate variant has a null effective time;
   * the next-cycle variant has one non-null effective time. No fallback from
   * one timing to the other is allowed.
   *
   * @returns {{ok: true, variant: object, recurring: object, dueNow: object} | {ok: false, reason: string}}
   */
  function selectOption(changeOptions, productId, { singleVariant = true, timing = 'immediate' } = {}) {
    const options = content(changeOptions);
    if (!options || !Array.isArray(options.changeOptions)) return { ok: false, reason: R.OPTIONS_UNREADABLE };

    const matching = options.changeOptions.filter((o) => o && o.productResponse && o.productResponse.productId === productId);
    if (matching.length === 0) return { ok: false, reason: R.NOT_OFFERED };
    if (matching.length > 1) return { ok: false, reason: R.UNSUPPORTED_OPTION };

    const option = matching[0];
    const variants = option.variants;
    if (!Array.isArray(variants) || variants.length === 0 || (singleVariant && variants.length !== 1)) {
      return { ok: false, reason: R.UNSUPPORTED_OPTION };
    }

    const matches = variants.filter((v) => v && (timing === 'immediate' ? v.effectiveTimestamp === null : typeof v.effectiveTimestamp === 'string' && v.effectiveTimestamp !== ''));
    if (matches.length === 0) return { ok: false, reason: timing === 'immediate' ? (singleVariant ? R.SCHEDULED_OPTION : R.NO_IMMEDIATE_VARIANT) : R.SCHEDULED_OPTION };
    if (matches.length > 1) return { ok: false, reason: timing === 'immediate' ? R.AMBIGUOUS_IMMEDIATE_VARIANT : R.UNSUPPORTED_OPTION };
    const variant = matches[0];

    // `{}` is the whole body this extension will ever send. An option whose
    // update would need data blocks or a data pool is not one.
    if (present(variant.dataBlocks) || present(variant.dataPoolId) || present(option.productResponse.dataPoolId)) {
      return { ok: false, reason: R.UNSUPPORTED_OPTION };
    }

    const current = options.currentProduct && typeof options.currentProduct === 'object' ? options.currentProduct : null;
    const priced = priceVariant(variant, current);
    if (!priced.ok) return priced;

    return { ok: true, variant, recurring: priced.recurring, dueNow: priced.dueNow };
  }

  /** The demand surcharge, or null when it cannot be read. */
  function surchargeOf(doc) {
    const c = content(doc);
    const price = c && c.price;
    const value = price ? cents(price.value) : null;
    const cur = price && price.currencyCode ? currency(price.currencyCode.isoString) : null;
    if (!doc || doc.isValid !== true || value === null || value < 0 || !cur) return null;
    return { amount: amount(value), currency: cur };
  }

  /** Starlink requires a payment method only when something is charged now. */
  function paymentMissing(input, dueNow, surcharge) {
    const charged = (dueNow && dueNow.amount > 0) || (surcharge && surcharge.amount > 0);
    const method = content(input.paymentMethod);
    return charged && (input.paymentMethodFailed || !method || typeof method.type !== 'string' || method.type.trim() === '');
  }

  function flagsReadable(sub, keys) {
    return keys.every((key) => typeof sub[key] === 'boolean');
  }

  /**
   * Path 1: may this ENDED line be reactivated on its own plan, and at what price?
   *
   * @param {{serviceLine: object, changeOptions: object, demandSurcharge: object,
   *          paymentMethod: (object|null), paymentMethodFailed: boolean, now: number}} input
   * @returns {{ok: true, plan: object} | {ok: false, reasons: string[], standbyWouldHelp: boolean}}
   */
  function evaluate(input) {
    const reasons = [];
    const refuse = (reason) => { if (!reasons.includes(reason)) reasons.push(reason); };

    if (input.billingSuspended === true) refuse(R.BILLING_SUSPENDED);
    const sub = subscriptionOf(input.serviceLine);
    if (!sub) return { ok: false, reasons: [...reasons, R.NO_SUBSCRIPTION], standbyWouldHelp: false };

    // Each flag must be READ as the exact boolean the proven state had. A
    // missing flag is not "false"; it is a state nobody can vouch for.
    if (!flagsReadable(sub, ['active', 'isPaused', 'isSuspended', 'canChangeService'])) refuse(R.STATE_UNREADABLE);
    if (sub.active === true) refuse(R.ALREADY_ACTIVE);
    if (sub.isPaused === true) refuse(R.PAUSED);
    if (sub.isSuspended === true) refuse(R.SUSPENDED);
    if (sub.isStandby === true || sub.isStandbyPending === true) refuse(R.STANDBY);
    if (sub.pendingActivation === true) refuse(R.PENDING_ACTIVATION);
    // A resumable line has a stop SCHEDULED and has not stopped: there is
    // nothing to reactivate, and cancelling the stop is Starlink's own button.
    if (sub.canResumeService === true) refuse(R.RESUME_PATH);
    if (sub.canChangeService === false) refuse(R.CANNOT_CHANGE);
    // A pool is a pool ID, on the line or delayed onto it. `consumeFromPool`
    // alone is not one: this also refused on `consumeFromPool: true`, and the
    // live ended line SL-DF-9862480-53118-63 (2026-09-28) carried exactly that
    // with both pool IDs null and its own product offered as one plain
    // immediate variant — refused as a "data pool" it was not in. The proven
    // Standby line had the same flag with no pool and `{}` succeeded, which is
    // why evaluateStandby() below never read the flag. An offered option that
    // needs a pool or data blocks is still refused by selectOption().
    if (present(sub.dataPoolId) || present(sub.delayedDataPoolId)) refuse(R.DATA_POOL);
    if (present(sub.delayedProductId)) refuse(R.DELAYED_PRODUCT);

    const ended = instant(sub.endDate);
    if (ended === null || ended > input.now) refuse(R.NOT_ENDED);

    const reference = typeof sub.subscriptionReferenceId === 'string' && REFERENCE.test(sub.subscriptionReferenceId)
      ? sub.subscriptionReferenceId : null;
    if (!reference) refuse(R.NO_REFERENCE);
    const productId = typeof sub.productId === 'string' && PRODUCT.test(sub.productId) ? sub.productId : null;
    if (!productId) refuse(R.NO_PRODUCT);

    const options = content(input.changeOptions);
    let priced = null;
    if (!options || !Array.isArray(options.changeOptions) || !options.currentProduct || typeof options.currentProduct !== 'object') {
      refuse(R.OPTIONS_UNREADABLE);
    } else {
      const current = options.currentProduct;
      if (present(options.pendingProduct)) refuse(R.PENDING_PRODUCT);
      if (productId && current.productId !== productId) refuse(R.CURRENT_PRODUCT_MISMATCH);
      if (present(current.deprecatedInFavorOfProductReferenceId)) refuse(R.PRODUCT_DEPRECATED);
      if (current.isStandby === true) refuse(R.STANDBY);

      // The SAME product the line has. Never another one.
      if (productId) {
        const selected = selectOption(input.changeOptions, productId);
        if (selected.ok) priced = selected;
        else refuse(selected.reason);
      }
    }

    const surcharge = surchargeOf(input.demandSurcharge);
    if (!surcharge) refuse(R.SURCHARGE_UNREADABLE);
    if (priced && paymentMissing(input, priced.dueNow, surcharge)) refuse(R.NO_PAYMENT_METHOD);

    if (reasons.length > 0) {
      // Standby clears an offer problem, never an unpaid bill: a billing hold
      // is said as itself, not as "put it into Standby".
      const standbyWouldHelp = !reasons.includes(R.BILLING_SUSPENDED) && reasons.some((r) => STANDBY_WOULD_HELP.includes(r));
      return { ok: false, reasons, standbyWouldHelp };
    }

    return {
      ok: true,
      plan: {
        path: PATH_ENDED_LINE,
        subscriptionReferenceId: reference,
        productId,
        planName: typeof sub.productDescription === 'string' && sub.productDescription.trim() !== ''
          ? sub.productDescription.trim() : productId,
        endedOn: calendarDay(sub.endDate),
        recurring: priced.recurring,
        dueNow: priced.dueNow,
        surcharge,
      },
    };
  }

  /**
   * Path 2: may this STANDBY line be brought back on the package LEVANT
   * recorded, and on which product?
   *
   * `input.packages` is LEVANT's answer for the page: `stored`, the package
   * LEVANT recorded for the account (`details.plan.package` — what Standby
   * never overwrites), whether the reader may see that record (`visible`)
   * and whether this line's dish is the one it describes (`sameDevice`), and
   * `offered`, the package each offered product IS (`offered_plans`,
   * `ProviderPlanValue`). The target is the one offered,
   * non-Standby product of the stored package, priced «from now». The
   * employee never chooses: a choice was how a 100 GB line could come back
   * Unlimited.
   *
   * @returns {{ok: true, line: object, target: object, targets: object[], storedPackage: string}
   *          | {ok: false, reasons: string[]}}
   */
  function evaluateStandby(input) {
    const reasons = [];
    const refuse = (reason) => { if (!reasons.includes(reason)) reasons.push(reason); };
    const L = globalThis.OPS_LINE_STATE;

    if (input.billingSuspended === true) refuse(R.BILLING_SUSPENDED);
    const sub = subscriptionOf(input.serviceLine);
    if (!sub) return { ok: false, reasons: [...reasons, R.NO_SUBSCRIPTION] };

    if (!flagsReadable(sub, ['active', 'isPaused', 'isSuspended', 'isStandby', 'isStandbyPending', 'canChangeService'])) {
      refuse(R.STATE_UNREADABLE);
    }
    const options = content(input.changeOptions);
    const current = options && options.currentProduct && typeof options.currentProduct === 'object' ? options.currentProduct : null;
    const state = L.fromProvider(sub, input.changeOptions);
    if (state === L.STATE.STANDBY_PENDING) refuse(R.STANDBY_PENDING);
    else if (state !== L.STATE.STANDBY) refuse(R.NOT_STANDBY);
    // The line's flag alone is one field; its current product — the line's
    // own — must say Standby too. Two structured fields, never an id.
    if (current && current.productId !== sub.productId) refuse(R.CURRENT_PRODUCT_MISMATCH);
    if (current && current.isStandby !== true) refuse(R.NOT_STANDBY);
    if (sub.active !== true) refuse(R.STANDBY_NOT_ACTIVE);
    if (sub.isPaused === true) refuse(R.PAUSED);
    if (sub.isSuspended === true) refuse(R.SUSPENDED);
    if (sub.pendingActivation === true) refuse(R.PENDING_ACTIVATION);
    if (sub.canChangeService !== true) refuse(R.CANNOT_CHANGE);
    // `consumeFromPool` alone is ordinary here — the captured Standby line
    // had it with no pool, and `{}` was the body. A pool ID is not.
    if (present(sub.dataPoolId) || present(sub.delayedDataPoolId)) refuse(R.DATA_POOL);
    if (present(sub.delayedProductId)) refuse(R.DELAYED_PRODUCT);

    const reference = typeof sub.subscriptionReferenceId === 'string' && REFERENCE.test(sub.subscriptionReferenceId)
      ? sub.subscriptionReferenceId : null;
    if (!reference) refuse(R.NO_REFERENCE);

    const surcharge = surchargeOf(input.demandSurcharge);
    if (!surcharge) refuse(R.SURCHARGE_UNREADABLE);

    // LEVANT's word on the packages, or nothing is decided — each missing
    // piece refused by its own name, in the order a person would fix them.
    const packages = input.packages && typeof input.packages === 'object' ? input.packages : null;
    const offered = packages && packages.offered && typeof packages.offered === 'object' ? packages.offered : null;
    const stored = packages && PACKAGES.has(packages.stored) ? packages.stored : null;
    if (packages && packages.unmatched === true) refuse(R.LEVANT_ACCOUNT_UNMATCHED);
    else if (!offered) refuse(R.LEVANT_PLAN_UNAVAILABLE);
    else if (packages.visible !== true) refuse(R.LEVANT_RECORD_HIDDEN);
    // The login names the account; another dish under it is not the line
    // that record describes, and its package is not this line's.
    else if (packages.sameDevice !== true) refuse(R.DEVICE_NOT_RECORDED);
    else if (!stored) refuse(R.STORED_PACKAGE_UNKNOWN);

    let target = null;
    if (!options || !Array.isArray(options.changeOptions) || !current) {
      refuse(R.OPTIONS_UNREADABLE);
    } else {
      if (present(options.pendingProduct)) refuse(R.PENDING_PRODUCT);
      if (offered && stored) {
        const candidates = options.changeOptions.filter((option) => {
          const response = option && option.productResponse;
          const productId = response && response.productId;
          return typeof productId === 'string' && PRODUCT.test(productId) && productId !== sub.productId
            && response.isStandby !== true && (offeredPlanOf(offered, productId) || {}).package === stored;
        });
        if (candidates.length === 0) refuse(R.PACKAGE_NOT_OFFERED);
        else if (candidates.length > 1) refuse(R.AMBIGUOUS_TARGET);
        // The one product of the recorded package — named by an id the server
        // knows, or nothing is written to it.
        else if (!isTrustedForProviderWrite(offeredPlanOf(offered, candidates[0].productResponse.productId))) refuse(R.PROVIDER_PRODUCT_NOT_TRUSTED);
        else {
          const response = candidates[0].productResponse;
          const selected = selectOption(input.changeOptions, response.productId, { singleVariant: false });
          if (!selected.ok) refuse(selected.reason);
          else if (surcharge && paymentMissing(input, selected.dueNow, surcharge)) refuse(R.NO_PAYMENT_METHOD);
          else {
            const providerName = [response.description, response.name].find((n) => typeof n === 'string' && n.trim() !== '');
            target = {
              productId: response.productId,
              package: stored,
              planName: providerName ? providerName.trim() : response.productId,
              recurring: selected.recurring,
              dueNow: selected.dueNow,
              surcharge,
            };
          }
        }
      }
    }

    if (reasons.length > 0) return { ok: false, reasons };

    return {
      ok: true,
      line: { path: PATH_STANDBY, subscriptionReferenceId: reference, productId: sub.productId },
      target,
      targets: [target],
      storedPackage: stored,
    };
  }

  /**
   * The one request this extension sends to reactivate, and its body.
   *
   * The reference and product are re-checked here, so a caller cannot route
   * anything else through it; `schedule=false` and `{}` are constants.
   */
  function buildUpdateRequest(subscriptionReferenceId, productId) {
    if (typeof subscriptionReferenceId !== 'string' || !REFERENCE.test(subscriptionReferenceId)) return null;
    if (typeof productId !== 'string' || !PRODUCT.test(productId)) return null;
    return {
      path: '/api/webagg/v1/public/subscriptions/line/' + encodeURIComponent(subscriptionReferenceId)
        + '/product/' + encodeURIComponent(productId) + '/update?schedule=false',
      body: '{}',
    };
  }

  /** The Plan Change flow has its own explicit timing gate; reactivation never schedules. */
  function buildPlanChangeUpdateRequest(subscriptionReferenceId, productId, timing) {
    if (typeof subscriptionReferenceId !== 'string' || !REFERENCE.test(subscriptionReferenceId)) return null;
    if (typeof productId !== 'string' || !PRODUCT.test(productId)) return null;
    if (timing !== 'immediate' && timing !== 'next_cycle') return null;
    return {
      path: '/api/webagg/v1/public/subscriptions/line/' + encodeURIComponent(subscriptionReferenceId)
        + '/product/' + encodeURIComponent(productId) + '/update?schedule=' + (timing === 'next_cycle' ? 'true' : 'false'),
      body: '{}',
    };
  }

  /** Short, safe codes from a provider `errors` list — never a message. */
  function errorCodes(json) {
    const errors = json && Array.isArray(json.errors) ? json.errors : [];
    const out = [];
    for (const e of errors.slice(0, 5)) {
      const code = e && (e.errorCode || e.code);
      if (typeof code === 'string' && CODE.test(code)) out.push(code);
    }
    return out;
  }

  /**
   * Did Starlink accept it? HTTP 200 AND `isValid === true` AND no errors —
   * all three, as the proven answers had them.
   */
  function interpretUpdateResponse(status, json) {
    const accepted = status === 200 && !!json && json.isValid === true && Array.isArray(json.errors) && json.errors.length === 0;
    return { accepted, errorCodes: errorCodes(json) };
  }

  /**
   * The read-back: active, out of Standby, no end date, the expected product,
   * the same reference. A line brought back from Standby must say
   * `isStandby` false in so many words; an ended line may omit the flag.
   */
  function verify(serviceLine, subscriptionReferenceId, productId, { fromStandby = false } = {}) {
    const sub = subscriptionOf(serviceLine);
    if (!sub) return { verified: false, reason: 'unreadable' };
    if (sub.active !== true) return { verified: false, reason: 'not_active' };
    // Out of Standby by the one classifier — and, from Standby, in so many words.
    const state = globalThis.OPS_LINE_STATE.fromProvider(sub);
    if (globalThis.OPS_LINE_STATE.isStandbyState(state) || (fromStandby && sub.isStandby !== false)) {
      return { verified: false, reason: 'still_standby' };
    }
    if (sub.endDate !== null) return { verified: false, reason: 'still_ending' };
    if (sub.productId !== productId) return { verified: false, reason: 'product_changed' };
    if (typeof sub.subscriptionReferenceId === 'string' && sub.subscriptionReferenceId !== subscriptionReferenceId) {
      return { verified: false, reason: 'reference_changed' };
    }
    return { verified: true, reason: null };
  }

  /**
   * Which path a line is on — Standby (or on its way into it), or everything
   * else (path 1 decides) — by the one classifier, from the line and, when
   * read, its change options. Never a product id.
   */
  function isStandbyLine(serviceLine, changeOptions) {
    const sub = subscriptionOf(serviceLine);
    const L = globalThis.OPS_LINE_STATE;
    return !!sub && L.isStandbyState(L.fromProvider(sub, changeOptions));
  }

  /** The ACC the line document names, or null. Compared, never resolved. */
  function accountReferenceOf(serviceLine) {
    const line = content(serviceLine);
    return line && typeof line.accountReferenceId === 'string' ? line.accountReferenceId : null;
  }

  /**
   * Every figure the confirmation dialog showed, in whole cents.
   *
   * The display amounts were produced from whole cents, so converting back is
   * exact. Charges and credits keep the provider's order: a line that moved is
   * a dialog that would have read differently.
   */
  function confirmationFacts(choice) {
    const c = (a) => Math.round(a * 100);
    const due = choice.dueNow;
    return {
      product: choice.productId,
      recurring_amount: c(choice.recurring.amount),
      recurring_currency: choice.recurring.currency,
      recurring_effective_date: choice.recurring.effectiveDate,
      due_now_amount: c(due.amount),
      due_now_currency: due.currency,
      charges: due.charges.map(c).join(','),
      credits: due.credits.map(c).join(','),
      surcharge_amount: c(choice.surcharge.amount),
      surcharge_currency: choice.surcharge.currency,
      payment_required: due.amount > 0 || choice.surcharge.amount > 0,
    };
  }

  /** The names of the confirmed facts a fresh price no longer has. Empty means identical. */
  function changedFacts(confirmed, fresh) {
    const before = confirmationFacts(confirmed);
    const after = confirmationFacts(fresh);
    return Object.keys(before).filter((key) => before[key] !== after[key]);
  }

  /**
   * The gate in front of the one write, run on a read taken AFTER Confirm.
   *
   * `pending` is what the employee confirmed: the path, the line's ACC and
   * reference, the product, and the priced choice. `fresh` is a new read of
   * the same four documents. The path is decided again from the fresh line and
   * the same evaluator runs on it, so a line another operator already brought
   * back, one that left Standby, or one that gained a pending change is
   * refused here exactly as it would have been before the dialog. A stale
   * Reactivate is never turned into some other update.
   *
   * @returns {{ok: true, choice: object, request: object}
   *         | {ok: false, kind: 'state_changed', reasons: string[]}
   *         | {ok: false, kind: 'price_changed', choice: object, changed: string[]}}
   */
  function preflight(pending, fresh, now) {
    const stateChanged = (reasons) => ({ ok: false, kind: 'state_changed', reasons });

    if (!subscriptionOf(fresh && fresh.serviceLine)) return stateChanged([R.NO_SUBSCRIPTION]);
    if (accountReferenceOf(fresh.serviceLine) !== pending.accountReferenceId) return stateChanged([R.ACCOUNT_CHANGED]);
    if (isStandbyLine(fresh.serviceLine, fresh.changeOptions) !== (pending.path === PATH_STANDBY)) return stateChanged([R.PATH_CHANGED]);

    let reference;
    let choice;
    if (pending.path === PATH_STANDBY) {
      const evaluation = evaluateStandby({ ...fresh, now });
      if (!evaluation.ok) return stateChanged(evaluation.reasons);
      reference = evaluation.line.subscriptionReferenceId;
      // LEVANT's package decides the target afresh; a different one is not
      // the reactivation the employee confirmed.
      if (evaluation.target.productId !== pending.productId) return stateChanged([R.TARGET_WITHDRAWN]);
      choice = evaluation.target;
    } else {
      const evaluation = evaluate({ ...fresh, now });
      if (!evaluation.ok) return stateChanged(evaluation.reasons);
      reference = evaluation.plan.subscriptionReferenceId;
      if (evaluation.plan.productId !== pending.productId) return stateChanged([R.PRODUCT_CHANGED]);
      choice = evaluation.plan;
    }
    if (reference !== pending.subscriptionReferenceId) return stateChanged([R.REFERENCE_CHANGED]);

    const changed = changedFacts(pending.confirmed, choice);
    if (changed.length > 0) return { ok: false, kind: 'price_changed', choice, changed };

    const request = buildUpdateRequest(reference, choice.productId);
    if (!request) return stateChanged([R.NO_REFERENCE]);
    return { ok: true, choice, request };
  }

  const isServiceLine = (v) => typeof v === 'string' && SERVICE_LINE.test(v);

  globalThis.OPS_REACTIVATION = {
    REASONS: R,
    PATH_ENDED_LINE,
    PATH_STANDBY,
    evaluate,
    evaluateStandby,
    isStandbyLine,
    accountReferenceOf,
    confirmationFacts,
    changedFacts,
    preflight,
    selectOption,
    priceVariant,
    offeredPlanOf,
    isTrustedForProviderWrite,
    buildUpdateRequest,
    buildPlanChangeUpdateRequest,
    interpretUpdateResponse,
    verify,
    errorCodes,
    isServiceLine,
  };
})();
