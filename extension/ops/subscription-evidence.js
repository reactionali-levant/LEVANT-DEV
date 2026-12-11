/*
 * «أدلة الاشتراك» — evidence-based Starlink subscription, data-pool and
 * data-block discovery, derived for ONE service line and attached to the
 * inventory report. Observation and discovery only: nothing here administers a
 * plan, chooses a package, or writes anything.
 *
 * ## Why a base Product ID is not a package
 *
 * A Cyprus capture (2026-10-31) proved the base subscription Product ID does
 * NOT determine the monthly allowance: a "Local Priority 100 GB" line and a
 * "Local Priority 500 GB" line can share the SAME base product, differing only
 * in their recurring data-block reservation (two 50 GB blocks vs one 500 GB
 * block). So the monthly capacity is derived from the recurring BLOCKS the
 * provider actually reserves, never from the product id or its description.
 * These are examples, never hard-coded rules: this module parses what Starlink
 * reports and refuses to invent the rest.
 *
 * ## Pure, and reuses the existing parsers
 *
 * `build(input)` is handed already-fetched payloads (the line's subscription,
 * the data-pool document, optionally the change-options document) and the read
 * STATUS for each — it issues no request and touches no DOM. It reuses
 * `OPS_PROVIDER_SNAPSHOT.dataPoolFrom()` for the pool document and
 * `OPS_PROVIDER_READS` (`plans`, `catalogProducts`, `dataBlockProductsOf`) for
 * the change-options offers, rather than re-parsing either. `ops.js` /
 * `inventory-report.js` own the doors; this file only derives.
 *
 * ## Every derived number keeps its evidence, and unknown stays unknown
 *
 * A failed read is `unavailable`/`error`, never zero allowance and never a
 * fabricated family. A nominal recurring total is emitted only when every
 * block it sums over is complete, valid and non-overflowing (BigInt math,
 * rejected into `nominal_total_status` otherwise). Current-cycle blocks keep
 * their own amounts and a role (`recurring` / `top_up` / `unknown`) decided by
 * the provider's own structure — a one-time top-up is NEVER summed into the
 * recurring allowance. Raw bytes are authoritative; GB is bytes / 1e9 (the
 * decimal convention Starlink's own block sizes follow), provided only for
 * people.
 *
 * Published as one global, like its neighbours, and executed under Node by
 * `tests/Support/ops-subscription-evidence.mjs`.
 */
(() => {
  /** Decimal GB, the convention Starlink's own 50 GB / 500 GB blocks follow (50 GB = 50 000 000 000 bytes). */
  const BYTES_PER_GB = 1e9;

  /**
   * Read/evidence statuses, the same vocabulary the inventory report and the
   * snapshot use, plus the two this feature needs: `not_applicable` (the source
   * is provably irrelevant — a line with no data pool), and `not_collected`
   * (an optional source was deliberately not read, e.g. change-options off).
   */
  const STATUS = Object.freeze({
    OK: 'ok',
    EMPTY: 'empty',
    UNAVAILABLE: 'unavailable',
    ERROR: 'error',
    UNREADABLE: 'unreadable',
    NOT_APPLICABLE: 'not_applicable',
    NOT_COLLECTED: 'not_collected',
  });

  const FAMILY = Object.freeze({ ROAM: 'roam', LOCAL: 'local_priority', GLOBAL: 'global_priority', UNKNOWN: 'unknown' });

  const DATA_POOL_ID = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const PRODUCT_ID = /^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/;

  const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
  const str = (v, max = 255) => {
    if (typeof v !== 'string') return null;
    const t = v.trim();
    return t === '' || t.length > max ? null : t;
  };
  const flag = (v) => (typeof v === 'boolean' ? v : null);

  /** A GB number for people, from authoritative bytes — rounded to 0.01 GB, never the source of truth. */
  const gb = (bytes) => (Number.isSafeInteger(bytes) && bytes >= 0 ? Math.round((bytes / BYTES_PER_GB) * 100) / 100 : null);

  /**
   * The ONE pool-id rule, shared by extraction and presence so they can never
   * disagree: trim the value, then validate the trimmed form, and return the
   * trimmed id (or null). A padded-but-valid id normalizes to its trimmed form
   * rather than being rejected by one path and accepted by the other.
   */
  function normalizePoolId(value) {
    if (typeof value !== 'string') return null;
    const t = value.trim();
    return t !== '' && DATA_POOL_ID.test(t) ? t : null;
  }

  /** The pool id a line names, normalized — or null (no pool / not a pool id). */
  function poolIdOf(subscription) {
    return isObject(subscription) ? normalizePoolId(subscription.dataPoolId) : null;
  }

  /**
   * Whether the subscription NAMES a data pool, and whether that name is usable,
   * using the SAME normalization as `poolIdOf` (trim then validate):
   *   absent    — no dataPoolId at all (key missing, null, or blank/whitespace):
   *               the line has no pool, so pool evidence is not applicable;
   *   malformed — a nonempty value is present but normalizes to no valid id (a
   *               bad string, or a non-string): a pool WAS named and we cannot
   *               read it. This is NOT the same as "no pool", and it must never
   *               cause a read to be issued against an invalid id;
   *   valid     — a well-formed pool id (padding tolerated, as in `poolIdOf`).
   * Keeping this on the shared rule prevents the split where a padded id reads as
   * `valid` here but null in extraction, falling back to a false `no_data_pool`.
   */
  function dataPoolIdPresence(subscription) {
    if (!isObject(subscription) || !('dataPoolId' in subscription)) return 'absent';
    const raw = subscription.dataPoolId;
    if (raw === null || raw === undefined) return 'absent';
    if (typeof raw !== 'string') return 'malformed';
    if (raw.trim() === '') return 'absent';
    return normalizePoolId(raw) ? 'valid' : 'malformed';
  }

  /**
   * The raw presence/shape of the pool's CURRENT-cycle `dataBlocks`, read from
   * the raw payload to distinguish absent, malformed and explicit empty lists.
   * A mixed list is marked present_with_malformed; the shared parser refuses
   * the whole current collection, never passing a trusted partial subset.
   * Archived block objects are legitimate exclusions, not malformed entries.
   */
  function currentBlocksPresence(poolContent) {
    if (!isObject(poolContent) || !('dataBlocks' in poolContent)) return 'absent';
    const raw = poolContent.dataBlocks;
    if (raw === null || raw === undefined) return 'absent';
    if (!Array.isArray(raw)) return 'malformed';
    if (raw.length === 0) return 'empty';
    return raw.some((b) => !isObject(b)) ? 'present_with_malformed' : 'present';
  }

  /**
   * The nominal recurring monthly allocation, from the pool's recurring
   * reservations. Each reservation is `units × unit_bytes`; the total is their
   * sum. BigInt throughout, so a malformed or hostile count can neither
   * overflow silently nor lose precision — the result is emitted only when it
   * fits a safe integer and every block was complete.
   *
   * `status`:
   *   derived    — every block complete and the total within a safe integer;
   *   incomplete — at least one block missing product, units or unit bytes;
   *   unknown    — recurring collection absent or unreadable (no total);
   *   overflow   — a total beyond Number.MAX_SAFE_INTEGER (no total);
   *   empty      — the pool reserves nothing recurring.
   */
  function deriveNominalRecurring(recurring) {
    if (!Array.isArray(recurring)) return { blocks: [], block_count: null, nominal_total_bytes: null, nominal_total_gb: null, status: 'unknown' };
    const blocks = recurring;
    const shaped = blocks.map((b) => {
      const units = Number.isSafeInteger(b && b.units) && b.units >= 0 ? b.units : null;
      const unitBytes = Number.isSafeInteger(b && b.unit_bytes) && b.unit_bytes >= 0 ? b.unit_bytes : null;
      const blockBytes = units !== null && unitBytes !== null ? BigInt(units) * BigInt(unitBytes) : null;
      return {
        product_id: typeof (b && b.product_id) === 'string' && PRODUCT_ID.test(b.product_id) ? b.product_id : null,
        units,
        unit_bytes: unitBytes,
        block_nominal_bytes: blockBytes !== null && blockBytes <= BigInt(Number.MAX_SAFE_INTEGER) ? Number(blockBytes) : null,
        block_nominal_gb: blockBytes !== null && blockBytes <= BigInt(Number.MAX_SAFE_INTEGER) ? gb(Number(blockBytes)) : null,
      };
    });
    if (shaped.length === 0) {
      return { blocks: shaped, block_count: 0, nominal_total_bytes: null, nominal_total_gb: null, status: STATUS.EMPTY };
    }
    const incomplete = shaped.some((b) => b.product_id === null || b.units === null || b.unit_bytes === null);
    if (incomplete) {
      return { blocks: shaped, block_count: shaped.length, nominal_total_bytes: null, nominal_total_gb: null, status: 'incomplete' };
    }
    let total = 0n;
    for (const b of shaped) total += BigInt(b.units) * BigInt(b.unit_bytes);
    if (total > BigInt(Number.MAX_SAFE_INTEGER)) {
      return { blocks: shaped, block_count: shaped.length, nominal_total_bytes: null, nominal_total_gb: null, status: 'overflow' };
    }
    const totalBytes = Number(total);
    return { blocks: shaped, block_count: shaped.length, nominal_total_bytes: totalBytes, nominal_total_gb: gb(totalBytes), status: 'derived' };
  }

  /**
   * The current billing cycle's blocks, each kept with its OWN amount and a
   * role decided by the provider's structure, never by size:
   *   recurring — Starlink typed it `RecurringPerBillingCycle`: it renews;
   *   one_time  — typed `OneTimePurchase`: bought for this cycle only, even
   *               when its product id is a recurring block's (observed
   *               2026-11-10: «add to current cycle» bought a second
   *               `…-50gb-data-block` as a one-off beside the recurring one);
   *   top_up    — the subscription's overage top-up product (known only when
   *               change-options was read), typed one-off or not typed at all;
   *   expired   — its expiry was already past when the line was read (a
   *               previous cycle's block left unarchived); preserved, never summed;
   *   unknown   — no type, or a type nobody has seen; preserved, never summed.
   * The TYPE decides; the product id only names the top-up among one-offs (or
   * an untyped block), and never makes a block recurring on its own.
   *
   * Three facts are kept apart, never added into one another:
   *   recurring_cycle_*  what renews this cycle;
   *   one_time_cycle_*   what this cycle holds on top of it, once;
   *   cycle_total_bytes  everything this cycle holds (Starlink's own
   *                      `usage_limit_bytes` sits beside it on the pool);
   * and `monthly_change_pending` says whether the reserved configuration
   * (next cycle) differs from what renews now — null when unknown.
   */
  function classifyCycleBlocks(current, topUpProductId, reservedRaw, observedAt) {
    const P = globalThis.OPS_PROVIDER_SNAPSHOT;
    const T = P.BLOCK_TYPE;
    const blocks = Array.isArray(current) ? current : [];
    const topUp = typeof topUpProductId === 'string' ? topUpProductId : null;
    const at = typeof observedAt === 'string' ? Date.parse(observedAt) : NaN;
    const shaped = blocks.map((b) => {
      const pid = typeof (b && b.product_id) === 'string' ? b.product_id : null;
      const type = typeof (b && b.type) === 'string' ? b.type : null;
      const isTopUp = !!pid && !!topUp && pid === topUp;
      const expires = typeof (b && b.expires_at) === 'string' ? Date.parse(b.expires_at) : NaN;
      // Starlink's type is the authority; the top-up id only names a one-off.
      // A block that had expired by the read is no part of this cycle (the
      // same rule cycleOf applies), kept as provenance, never summed.
      let role = 'unknown';
      if (!Number.isNaN(at) && !Number.isNaN(expires) && expires <= at) role = 'expired';
      else if (type === T.RECURRING) role = 'recurring';
      else if (type === T.ONE_TIME) role = isTopUp ? 'top_up' : 'one_time';
      else if (type === null && isTopUp) role = 'top_up';
      return {
        product_id: pid,
        type,
        count: Number.isInteger(b && b.count) ? b.count : null,
        bytes: Number.isSafeInteger(b && b.bytes) ? b.bytes : null,
        gb: Number.isSafeInteger(b && b.bytes) ? gb(b.bytes) : null,
        starts_at: str(b && b.starts_at, 40),
        expires_at: str(b && b.expires_at, 40),
        role,
      };
    });
    const sum = (roles) => {
      const picked = shaped.filter((b) => roles.includes(b.role));
      if (picked.length === 0) return null;
      if (picked.some((b) => b.bytes === null)) return null;
      const total = picked.reduce((n, b) => n + b.bytes, 0);
      return Number.isSafeInteger(total) ? total : null;
    };
    const unitsOf = (roles) => {
      const out = {};
      for (const b of shaped) {
        if (!roles.includes(b.role) || !b.product_id || !(b.count > 0)) continue;
        out[b.product_id] = (out[b.product_id] || 0) + b.count;
      }
      return Object.fromEntries(Object.keys(out).sort().map((k) => [k, out[k]]));
    };
    const recurringBytes = sum(['recurring']);
    const oneTimeBytes = sum(['one_time', 'top_up']);
    const live = shaped.filter((b) => b.role !== 'expired');
    const totalBytes = live.length > 0 && live.every((b) => b.bytes !== null) ? live.reduce((n, b) => n + b.bytes, 0) : null;
    return {
      blocks: shaped,
      block_count: shaped.length,
      recurring_cycle_bytes: recurringBytes,
      recurring_cycle_gb: recurringBytes === null ? null : gb(recurringBytes),
      recurring_cycle_units: unitsOf(['recurring']),
      one_time_cycle_bytes: oneTimeBytes,
      one_time_cycle_gb: oneTimeBytes === null ? null : gb(oneTimeBytes),
      one_time_cycle_units: unitsOf(['one_time', 'top_up']),
      cycle_total_bytes: Number.isSafeInteger(totalBytes) ? totalBytes : null,
      cycle_total_gb: Number.isSafeInteger(totalBytes) ? gb(totalBytes) : null,
      // The one rule (OPS_PROVIDER_SNAPSHOT.cycleOf), never a second copy:
      // null when the reservation was not read, a block is unknown, or nothing
      // renews this cycle.
      monthly_change_pending: P.cycleOf(current, reservedRaw, observedAt).change_pending,
      has_unknown_role: shaped.some((b) => b.role === 'unknown'),
    };
  }

  const FAMILY_TOKENS = [
    [FAMILY.LOCAL, /local[\s_-]*priority/i],
    [FAMILY.GLOBAL, /global[\s_-]*priority/i],
    [FAMILY.ROAM, /\broam(ing)?\b/i],
  ];

  /**
   * The provider-reported plan family, from SUPPORTING evidence only — the
   * subscription's description, its class, and the pool's data-product type.
   * Names and descriptions are supporting evidence, never definitive proof of a
   * monthly allowance, so the confidence here is at most `inferred`; one clear
   * family across the signals gives it, conflicting or absent signals give
   * `unknown`. Never fabricated.
   */
  function classifyFamily({ productDescription = null, subscriptionClass = null, dataProductType = null } = {}) {
    const signals = [];
    const hay = [productDescription, subscriptionClass, dataProductType].filter((s) => typeof s === 'string');
    const found = new Set();
    for (const text of hay) {
      for (const [family, re] of FAMILY_TOKENS) {
        if (re.test(text)) { found.add(family); signals.push({ family, from: text.slice(0, 80) }); }
      }
    }
    if (found.size === 1) {
      return { value: [...found][0], confidence: 'inferred', basis: signals };
    }
    return { value: FAMILY.UNKNOWN, confidence: 'unknown', basis: signals, reason: found.size > 1 ? 'conflicting_signals' : 'no_signal' };
  }

  /**
   * The account registration country — set ONLY from an authoritative
   * account-level provider field passed in as `authoritative`. It is never
   * inferred from the service address, the current region, a roam region, the
   * billing currency, or a Product ID country prefix; those are different facts
   * and are kept elsewhere. No such authoritative field has been proven in the
   * current read set, so in practice this stays `unknown` until one is
   * identified — which is the honest answer, not a guess.
   */
  function registrationCountry(authoritative) {
    const code = str(authoritative && authoritative.code, 8);
    if (code && /^[A-Za-z]{2,3}$/.test(code)) {
      return { value: code.toUpperCase(), source: str(authoritative.source, 60) || 'provider_account_field', status: STATUS.OK };
    }
    return { value: null, source: null, status: 'unknown', reason: 'no_authoritative_registration_field' };
  }

  /**
   * The change-options document, bound to THIS line and told apart by WHICH of
   * the line's products its `currentProduct` is:
   *   - `active`  — it is the line's ACTIVE product; its name and its top-up may
   *                 describe the current subscription;
   *   - `delayed` — it is only the line's SCHEDULED (delayed) product; its name
   *                 and top-up belong to the scheduled change, NEVER to the
   *                 active current-subscription fields (kept as `scheduled_product`);
   *   - mismatch  — it is neither → the document is for another line, refused.
   * A missing line product id or a missing document current id cannot be bound,
   * so the evidence is `unverified` — never a trusted `ok` that would present
   * another line's offers or a name as this line's.
   */
  function changeOptionsEvidence(payload, { currentProductId = null, delayedProductId = null } = {}) {
    const reads = globalThis.OPS_PROVIDER_READS;
    const content = isObject(payload) ? payload.content : null;
    if (!isObject(content)) return { status: STATUS.UNREADABLE, reason: 'unreadable' };
    const current = isObject(content.currentProduct) ? content.currentProduct : null;
    const currentId = current && typeof current.productId === 'string' ? current.productId : null;

    // Binding needs BOTH the line's active product id and the document's current
    // product id. Missing either, the document cannot be tied to this line: its
    // offers and name stay out of the evidence as `unverified`, never `ok`.
    if (!currentProductId || !currentId) {
      return { status: 'unverified', reason: currentId ? 'line_product_unknown' : 'change_options_current_unknown' };
    }

    // A scheduled reconfiguration may retain the base SKU. Product equality
    // alone then cannot tell whether this document describes now or next cycle.
    if (currentId === currentProductId && currentId === delayedProductId) {
      return { status: 'unverified', reason: 'change_options_current_delayed_ambiguous' };
    }
    const activeMatch = currentId === currentProductId;
    const delayedMatch = ! activeMatch && delayedProductId !== null && currentId === delayedProductId;
    if (! activeMatch && ! delayedMatch) {
      return { status: STATUS.ERROR, reason: 'change_options_identity_mismatch' };
    }

    const offers = reads && typeof reads.catalogProducts === 'function' ? reads.catalogProducts(payload) : null;
    const named = { product_id: currentId, name: str(current.name, 120) || str(current.orderButton, 120) };
    const topUp = (() => {
      if (!reads || typeof reads.dataBlockProductsOf !== 'function') return null;
      const blocks = reads.dataBlockProductsOf(current);
      return blocks && blocks.topUp ? blocks.topUp.productId : null;
    })();

    return {
      status: STATUS.OK,
      source: 'change_options',
      matched: activeMatch ? 'active' : 'delayed',
      // The ACTIVE subscription's name and top-up only when the document's
      // current product IS the active one; a delayed-only match keeps them as
      // the SCHEDULED product, off the active fields.
      current_product: activeMatch ? named : null,
      top_up_product_id: activeMatch ? topUp : null,
      scheduled_product: delayedMatch ? named : null,
      offers: Array.isArray(offers) ? offers : [],
    };
  }

  /**
   * Build one line's subscription evidence. `input`:
   *   subscription        the RAW `content.subscription` of the line detail;
   *   dataPoolPayload      the raw data-pool GET payload, or null (not read);
   *   dataPoolStatus       {status, reason} when the pool read FAILED (else null);
   *   poolId               the pool id that was requested (for binding);
   *   changeOptionsPayload the raw change-options GET payload, or null;
   *   changeOptionsStatus  {status, reason} for that read (e.g. not_collected);
   *   observedAt           ISO string, carried as provenance;
   *   registration         {code, source} ONLY from an authoritative field.
   */
  function build(input) {
    const o = isObject(input) ? input : {};
    const sub = isObject(o.subscription) ? o.subscription : null;
    const observedAt = typeof o.observedAt === 'string' ? o.observedAt : null;
    const poolId = typeof o.poolId === 'string' && DATA_POOL_ID.test(o.poolId) ? o.poolId : poolIdOf(sub);

    // A line with no subscription at all — nothing to enrich.
    if (!sub) {
      return { enrichment_status: STATUS.NOT_APPLICABLE, reason: 'no_subscription', observed_at: observedAt };
    }

    const rawMeta = {
      product_id: str(sub.productId, 128),
      product_description: str(sub.productDescription, 255),
      subscription_class: str(sub.subscriptionClass, 40),
      subscription_reference_id: str(sub.subscriptionReferenceId, 64),
      data_pool_id: poolIdOf(sub),
      delayed_product_id: typeof sub.delayedProductId === 'string' && PRODUCT_ID.test(sub.delayedProductId) ? sub.delayedProductId : null,
      delayed_data_pool_id: typeof sub.delayedDataPoolId === 'string' && DATA_POOL_ID.test(sub.delayedDataPoolId) ? sub.delayedDataPoolId : null,
      consume_from_pool: flag(sub.consumeFromPool),
    };

    // (G) change-options OFFERS — optional, bound to this line.
    let changeOptions;
    if (o.changeOptionsPayload) {
      // Defensive: a malformed offers document is unreadable evidence, never a
      // thrown error that would fail the whole inventory report.
      try { changeOptions = changeOptionsEvidence(o.changeOptionsPayload, { currentProductId: rawMeta.product_id, delayedProductId: rawMeta.delayed_product_id }); }
      catch { changeOptions = { status: STATUS.UNREADABLE, reason: 'unreadable' }; }
    } else {
      const s = isObject(o.changeOptionsStatus) ? o.changeOptionsStatus : { status: STATUS.NOT_COLLECTED };
      changeOptions = { status: s.status || STATUS.NOT_COLLECTED, ...(s.reason ? { reason: s.reason } : {}) };
    }
    const productName = changeOptions.current_product ? changeOptions.current_product.name : null;
    const topUpProductId = changeOptions.top_up_product_id || null;

    // (D) data pool + recurring monthly allocation, reusing dataPoolFrom.
    let dataPool;
    if (!poolId) {
      // A nonempty but malformed dataPoolId means a pool WAS named and could not
      // be read — never report that as "this line has no pool". Only a genuinely
      // absent/empty id is `not_applicable`.
      dataPool = dataPoolIdPresence(sub) === 'malformed'
        ? { status: STATUS.UNREADABLE, reason: 'malformed_data_pool_id' }
        : { status: STATUS.NOT_APPLICABLE, reason: 'no_data_pool' };
    } else if (o.dataPoolStatus && o.dataPoolStatus.status && o.dataPoolStatus.status !== STATUS.OK) {
      dataPool = { status: o.dataPoolStatus.status, ...(o.dataPoolStatus.reason ? { reason: o.dataPoolStatus.reason } : {}), data_pool_id: poolId };
    } else {
      const snap = globalThis.OPS_PROVIDER_SNAPSHOT;
      try {
        // A cached/requested pool from another account or line is not current
        // evidence merely because its response matches the requested URL.
        if (poolId !== poolIdOf(sub)) throw { reasonCode: 'data_pool_mismatch' };
        const parsed = snap.dataPoolFrom(o.dataPoolPayload, poolId);
        const recurring = deriveNominalRecurring(parsed.recurring);
        // The shared parser omits unreadable collections, never inventing [].
        // Keep raw presence as provenance alongside the independent facts.
        const poolContent = isObject(o.dataPoolPayload) ? o.dataPoolPayload.content : null;
        const rawReserved = isObject(poolContent) ? poolContent.reservedDataBlocks : undefined;
        const reservedPresence = ! isObject(poolContent) || ! ('reservedDataBlocks' in poolContent) ? 'absent'
          : (Array.isArray(rawReserved) ? (rawReserved.length === 0 ? 'empty' : 'present') : 'malformed');
        dataPool = {
          status: Array.isArray(parsed.recurring) ? STATUS.OK : STATUS.UNREADABLE,
          ...(parsed.recurring ? {} : { reason: 'recurring_blocks_unreadable' }),
          source: 'data_pool',
          data_pool_id: parsed.data_pool_id,
          base_product_id: parsed.base_product_id,
          data_product_type: parsed.data_product_type,
          usage_limit_bytes: parsed.usage_limit_bytes,
          automatic_top_up: parsed.automatic_top_up,
          recurring_blocks: recurring.blocks,
          recurring_block_count: recurring.block_count,
          reserved_blocks_presence: reservedPresence,
          nominal_recurring_total_bytes: recurring.nominal_total_bytes,
          nominal_recurring_total_gb: recurring.nominal_total_gb,
          nominal_total_status: recurring.status,
          _current: parsed.current_cycle,
          // The reserved configuration as parsed — null when it was unread,
          // never the empty list a derivation of nothing would give.
          _reserved: Array.isArray(parsed.recurring) ? parsed.recurring : null,
        };
      } catch (err) {
        const reason = err && typeof err.reasonCode === 'string' ? err.reasonCode : 'unreadable';
        const status = reason === 'data_pool_mismatch' ? STATUS.ERROR : STATUS.UNREADABLE;
        dataPool = { status, reason, data_pool_id: poolId };
      }
    }

    // (E) current-cycle blocks, classified against the recurring ids + top-up.
    // Current-cycle validity is independent of recurring capacity. A rejected
    // collection is unknown, never an apparently complete subset.
    let currentCycle;
    if ('_current' in dataPool) {
      const poolContent = isObject(o.dataPoolPayload) ? o.dataPoolPayload.content : null;
      const presence = currentBlocksPresence(poolContent);
      if (!Array.isArray(dataPool._current)) {
        currentCycle = { status: 'unknown', reason: 'current_blocks_unreadable', current_blocks_presence: presence };
      } else {
        const classified = classifyCycleBlocks(dataPool._current, topUpProductId, dataPool._reserved, observedAt);
        currentCycle = {
          status: STATUS.OK,
          source: 'data_pool',
          current_blocks_presence: presence,
          ...classified,
        };
      }
      delete dataPool._current;
      delete dataPool._reserved;
    } else {
      currentCycle = { status: dataPool.status, ...(dataPool.reason ? { reason: dataPool.reason } : {}) };
    }

    // (C) plan family — supporting evidence only.
    const planFamily = classifyFamily({
      productDescription: rawMeta.product_description,
      subscriptionClass: rawMeta.subscription_class,
      dataProductType: dataPool.status === STATUS.OK ? dataPool.data_product_type : null,
    });

    // (F) scheduled next-cycle change — current and future kept apart. A
    // delayed-only change-options match names the SCHEDULED product here (never
    // the active current-subscription fields above), so active-vs-scheduled
    // provenance stays explicit.
    // A missing/malformed future ID is unknown, not proof of no pending
    // change. Either valid ID proves a schedule, even if its SKU is unchanged;
    // absence requires BOTH provider fields to explicitly report none.
    const explicitNone = (value) => value === null || value === '';
    const hasScheduled = rawMeta.delayed_product_id || rawMeta.delayed_data_pool_id ? true
      : explicitNone(sub.delayedProductId) && explicitNone(sub.delayedDataPoolId) ? false : null;
    const scheduledName = changeOptions.scheduled_product ? changeOptions.scheduled_product.name : null;
    const scheduledChange = {
      has_scheduled_change: hasScheduled,
      status: hasScheduled === null ? 'unknown' : STATUS.OK,
      delayed_product_id: rawMeta.delayed_product_id,
      delayed_product_name: scheduledName,
      delayed_product_name_source: scheduledName ? 'change_options' : null,
      delayed_data_pool_id: rawMeta.delayed_data_pool_id,
      // A scheduled product is known, but its future block configuration is NOT
      // read here, and no effective date is inferred without provider evidence.
      future_capacity_status: hasScheduled === false ? STATUS.NOT_APPLICABLE : 'unknown',
      effective_at: null,
    };

    return {
      enrichment_status: 'collected',
      observed_at: observedAt,
      // (A) current subscription
      current: {
        product_id: rawMeta.product_id,
        product_name: productName,
        product_description: rawMeta.product_description,
        subscription_reference_id: rawMeta.subscription_reference_id,
        state: {
          active: flag(sub.active),
          is_paused: flag(sub.isPaused),
          is_suspended: flag(sub.isSuspended),
          is_standby: flag(sub.isStandby),
          is_standby_pending: flag(sub.isStandbyPending),
        },
        product_name_source: productName ? 'change_options' : null,
      },
      // (B) registration country — authoritative or unknown, never guessed
      registration_country: registrationCountry(o.registration),
      // (C) plan family
      plan_family: planFamily,
      raw_subscription_metadata: rawMeta,
      // (D) data pool + recurring allocation
      data_pool: dataPool,
      // (E) current billing-cycle blocks
      current_cycle_blocks: currentCycle,
      // (F) scheduled next-cycle change
      scheduled_change: scheduledChange,
      // (G) change-options offers
      change_options: changeOptions,
    };
  }

  /**
   * An offline aggregation over inventory reports — the downstream contract for
   * future commercial analytics. Legacy v1 reports (no evidence) and enriched
   * reports aggregate together without fabricating absent evidence: an
   * un-enriched or unknown line is COUNTED in its own bucket, never dropped
   * from the denominator. A 100 GB and a 500 GB configuration sharing one base
   * product id are distinct keys (base id + block product identities, quantities and bytes).
   */
  function aggregate(reports) {
    const list = Array.isArray(reports) ? reports : [];
    const out = {
      lines_total: 0,
      enrichment: { collected: 0, not_collected: 0, not_applicable: 0 },
      by_plan_family: {},
      by_base_product_id: {},
      by_configuration: {},
      registration_country: { known: 0, unknown: 0 },
      nominal_total_status: {},
    };
    const bump = (obj, key) => { const k = key == null ? 'unknown' : String(key); obj[k] = (obj[k] || 0) + 1; };
    for (const report of list) {
      const lines = report && Array.isArray(report.service_lines) ? report.service_lines : [];
      for (const line of lines) {
        out.lines_total++;
        const ev = line && line.subscription_evidence;
        if (!ev || ev.enrichment_status !== 'collected') {
          // Legacy or not-collected: counted, never guessed.
          bump(out.enrichment, ev && ev.enrichment_status === STATUS.NOT_APPLICABLE ? 'not_applicable' : 'not_collected');
          bump(out.by_plan_family, 'unknown');
          bump(out.registration_country, 'unknown');
          continue;
        }
        out.enrichment.collected++;
        bump(out.by_plan_family, ev.plan_family ? ev.plan_family.value : 'unknown');
        bump(out.registration_country, ev.registration_country && ev.registration_country.value ? 'known' : 'unknown');
        const pool = ev.data_pool || {};
        bump(out.by_base_product_id, pool.base_product_id || (ev.current && ev.current.product_id) || 'unknown');
        bump(out.nominal_total_status, pool.nominal_total_status || 'unknown');
        const base = pool.base_product_id || (ev.current && ev.current.product_id) || 'unknown';
        // Equal GB totals are not equal configurations. Normalize duplicate
        // SKU/byte rows by quantity, preserving raw identity and byte amounts.
        const groups = new Map();
        const complete = pool.status === STATUS.OK && Array.isArray(pool.recurring_blocks)
          && pool.recurring_blocks.every((b) => b.product_id && Number.isSafeInteger(b.units) && Number.isSafeInteger(b.unit_bytes));
        if (complete) for (const b of pool.recurring_blocks) {
          const key = JSON.stringify([b.product_id, b.unit_bytes]);
          groups.set(key, (groups.get(key) || 0n) + BigInt(b.units));
        }
        const configuration = complete ? JSON.stringify([...groups].sort(([a], [b]) => a.localeCompare(b)).map(([key, units]) => [JSON.parse(key), String(units)])) : 'unknown';
        bump(out.by_configuration, `${base}|${configuration}`);
      }
    }
    return out;
  }

  globalThis.OPS_SUBSCRIPTION_EVIDENCE = {
    BYTES_PER_GB,
    STATUS,
    FAMILY,
    poolIdOf,
    dataPoolIdPresence,
    currentBlocksPresence,
    deriveNominalRecurring,
    classifyCycleBlocks,
    classifyFamily,
    registrationCountry,
    changeOptionsEvidence,
    build,
    aggregate,
  };
})();
