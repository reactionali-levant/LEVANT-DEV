/*
 * What a LEVANT sync answer means to the person who pressed the button.
 *
 * The server answers in structure — `outcome`, `changes`, `task`, `warnings`,
 * `next_action` — so nothing here parses a sentence to decide what happened.
 * This turns that structure into Arabic that says which account, what changed,
 * what did NOT, and what to do next. Machine codes, HTTP statuses and database
 * words never reach the operator.
 *
 * Also the two decisions around a sync that are easy to get wrong:
 *
 *   - `pendingFor` — whether an earlier attempt's operation id should be
 *     re-sent. Only for the same service line, only briefly, and only when the
 *     previous answer never arrived: re-sending the SAME id and snapshot is
 *     what makes a retry safe, and a stale snapshot sent later is not.
 *   - `executeAllState` — Execute All's final state, where the provider
 *     operations, the sync and the report are separate outcomes and the
 *     message must never tell somebody to repeat work that already landed.
 *
 * Pure, one global, executed under Node by `tests/Support/ops-sync-result.mjs`.
 */
(() => {
  const S = () => globalThis.EXT_STRINGS;

  /** How long an unanswered attempt may be re-sent as itself. */
  const PENDING_TTL_MS = 10 * 60 * 1000;

  const CLEAN = ['exact_match', 'safe_provider_update'];

  /** Failures after which nobody knows whether LEVANT received the request. */
  const UNCERTAIN = ['network', 'provider_sync_in_progress', 'bridge_unavailable', 'no_response'];

  const fill = (template, values) =>
    String(template).replace(/\{(\w+)\}/g, (_, key) => (values[key] == null || values[key] === '' ? '—' : String(values[key])));

  const fieldLabel = (field) => S()['ops_sync_field_' + field] || field;

  const deviceTypeLabel = (value) =>
    value === 'mini' ? S().ops_sync_device_type_mini : value === 'standard' ? S().ops_sync_device_type_standard : value;

  const BINDING_FIELDS = new Set(['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id']);

  function changeLine(change) {
    const label = fieldLabel(change.field);
    // Internal binding identifiers are not plan names or customer prices.
    if (BINDING_FIELDS.has(change.field)) return `${label}: ${S().ops_sync_updated}`;
    if (!('from' in change) && !('to' in change)) return `${label}: ${S().ops_sync_updated}`;
    // The previous value is withheld when the account is outside the person's
    // website scope; the new one is what they just read from Starlink.
    if (!('from' in change)) return fill(S().ops_sync_change_to, { field: label, to: change.to });
    const from = change.from == null || change.from === '' ? '—' : change.from;
    const to = change.to == null || change.to === '' ? '—' : change.to;
    // Words, not an arrow: between two Latin values the bidi algorithm lays
    // an arrow out left-to-right, and it then points at the OLD value.
    return fill(S().ops_sync_change, { field: label, from, to });
  }

  // This is provider service termination, not proof of a particular pause
  // operation. Reaching its timestamp does not confirm the provider stopped it.
  function serviceEndScheduleText(schedule) {
    if (!schedule || typeof schedule !== 'object' || Array.isArray(schedule)
      || schedule.kind !== 'provider_service_end'
      || !['scheduled', 'due_unverified', 'cancelled', 'fulfilled'].includes(schedule.state)) {
      return S().ops_sync_service_end_unknown;
    }
    if (schedule.state === 'cancelled') return S().ops_sync_service_end_cancelled;
    if (schedule.state === 'fulfilled') return S().ops_sync_service_end_fulfilled;
    // Require a timezone-bearing ISO timestamp; never silently use this
    // employee's computer timezone for the provider's effective instant.
    const value = schedule.effective_at;
    if (typeof value !== 'string'
      || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/.test(value)
      || !Number.isFinite(Date.parse(value))) return S().ops_sync_service_end_unknown;
    const date = new Date(value).toISOString().slice(0, 19).replace('T', ' ') + ' UTC';
    return fill(S()['ops_sync_service_end_' + schedule.state], { date });
  }

  function pauseAccepted(effectiveAt, now = Date.now()) {
    const timestamp = typeof effectiveAt === 'string' && /(?:Z|[+-]\d{2}:\d{2})$/.test(effectiveAt)
      ? Date.parse(effectiveAt) : NaN;
    return Number.isFinite(timestamp) && timestamp > now
      ? fill(S().ops_pause_request_scheduled, { date: new Date(timestamp).toISOString().slice(0, 19).replace('T', ' ') + ' UTC' })
      : S().ops_pause_request_accepted;
  }

  function findingText(result) {
    const conflict = result.conflict || {};
    const values = {
      number: result.provider_account_number,
      numbers: Array.isArray(conflict.candidate_numbers) ? conflict.candidate_numbers.join('، ') : '',
      detected: deviceTypeLabel(conflict.detected_device_type),
      stored: deviceTypeLabel(conflict.stored_device_type),
    };
    const template = S()['ops_sync_' + result.outcome] || S().ops_sync_failed;
    return fill(template, values);
  }

  /**
   * A sync the server ANSWERED — a success or a finding.
   *
   * @returns {{ok: boolean, text: string}}
   */
  function describe(result) {
    if (!result || typeof result !== 'object') return { ok: false, text: S().ops_sync_failed };

    const ok = CLEAN.includes(result.outcome);
    const shadow = result.mode === 'shadow';
    const lines = [];
    const hasBinding = Object.prototype.hasOwnProperty.call(result, 'fixed_plan_binding');
    const binding = result.fixed_plan_binding;
    const bindingStates = ['applied', 'unchanged', 'shadow', 'held', 'unknown', 'unmatched', 'ambiguous', 'disabled'];
    // A malformed/future result cannot make a clean provider result promise
    // that the fixed offer was bound. No reason code or identifier is shown.
    const bindingState = binding && bindingStates.includes(binding.state)
      && (binding.state !== 'applied' || binding.applied === true) ? binding.state : 'unknown';
    const bindingSettled = !hasBinding || bindingState === 'applied' || bindingState === 'unchanged';

    if (ok) {
      const changes = Array.isArray(result.changes) ? result.changes : [];
      if (changes.length === 0) {
        if (bindingSettled) lines.push(S().ops_sync_up_to_date);
      } else {
        lines.push(shadow ? S().ops_sync_shadow_would : S().ops_sync_success);
        for (const change of changes) lines.push('• ' + changeLine(change));
      }
    } else {
      lines.push(findingText(result));
      const others = result.conflict && Array.isArray(result.conflict.accounts) ? result.conflict.accounts : [];
      // Named only when the server decided this person may know it.
      for (const other of others) {
        if (other && other.account_number) lines.push(`${S().ops_sync_other_account}: ${other.account_number}`);
      }
    }

    if (hasBinding) {
      lines.push(S()['ops_sync_binding_' + bindingState]);
      // Why, when the reason is one the employee can use — only through the
      // strings table, so an unknown reason adds nothing and no code shows.
      // "Proven now" is said only for a binding that was APPLIED.
      const reason = binding && typeof binding.reason === 'string' && /^[a-z_]{1,64}$/.test(binding.reason) ? binding.reason : null;
      const why = reason && (reason !== 'current_cycle_upgrade_proven' || bindingState === 'applied')
        ? S()['ops_sync_binding_reason_' + reason] : null;
      if (why) lines.push(why);
    }

    if (ok && !shadow && Object.prototype.hasOwnProperty.call(result, 'service_end_schedule')) {
      lines.push(serviceEndScheduleText(result.service_end_schedule));
    }

    const account = result.account && result.account.account_number;
    if (account) lines.unshift(`${S().ops_sync_account}: ${account}`);

    if (result.task === 'completed') lines.push(S().ops_sync_task_completed);
    else if (result.task === 'would_complete') lines.push(S().ops_sync_task_would_complete);
    else if (result.task === 'left_pending') lines.push(S().ops_sync_task_left_pending);

    const warnings = Array.isArray(result.warnings) ? result.warnings : [];
    // LEVANT sends «تعذّرت قراءة حالة الخدمة» beside an unconfirmed suspension
    // for an extension that cannot word the suspension (0.22.0 and older drop
    // a code they do not know). This one can, and says it once.
    const fallbackOnly = warnings.includes('provider_suspension_unconfirmed') ? 'service_state_unreadable' : null;
    for (const warning of warnings) {
      if (warning === fallbackOnly) continue;
      const line = S()['ops_sync_warn_' + warning];
      if (line) lines.push('• ' + line);
    }

    const text = lines.join('\n');
    return { ok, text: shadow ? S().ops_sync_shadow_prefix + text : text };
  }

  /**
   * A sync the server did NOT answer with a result — refused before it ran,
   * or never reached.
   *
   * @returns {{ok: false, text: string}}
   */
  function describeFailure(response) {
    const code = response && response.error;
    const table = {
      provider_sync_disabled: S().ops_sync_disabled,
      provider_sync_in_progress: S().ops_sync_in_progress,
      provider_sync_operation_reused: S().ops_sync_operation_reused,
      provider_sync_snapshot_unsupported: S().ops_sync_unsupported,
    };
    return { ok: false, text: table[code] || (response && response.message) || S().ops_sync_failed };
  }

  /** Could the request have reached LEVANT without its answer reaching us? */
  function isUncertain(response) {
    if (!response) return true;
    return UNCERTAIN.includes(response.error) || response.retryable === true;
  }

  /**
   * The earlier attempt to re-send, or null to read Starlink afresh.
   *
   * @param {{key: string, savedAt: number, snapshot: object}|null} record
   */
  function pendingFor(record, key, nowMs) {
    if (!record || typeof record !== 'object' || !record.snapshot) return null;
    if (record.key !== key) return null;
    if (typeof record.savedAt !== 'number' || nowMs - record.savedAt > PENDING_TTL_MS || nowMs < record.savedAt) return null;
    return record;
  }

  /**
   * Execute All's final state.
   *
   *   partial          a provider operation failed
   *   sync_failed      the operations landed; LEVANT did not answer — retry the
   *                    SYNC alone, never Execute All
   *   sync_finding     the operations landed; LEVANT answered that it may not
   *                    be written — nothing to retry, somebody reviews
   *   delivery_failed  operations and sync landed; only the report did not
   *   success
   *
   * @param {{opsDone: boolean, sync: string, telegram: string}} input
   *   sync: ok | finding | failed | skipped ; telegram: sent | failed | disabled | skipped
   */
  function executeAllState({ opsDone, sync, telegram }) {
    if (!opsDone) return 'partial';
    if (sync === 'failed') return 'sync_failed';
    // Kept and retried by itself: the operations are done, nothing to repeat.
    if (sync === 'queued') return 'sync_queued';
    if (sync === 'finding') return 'sync_finding';
    if (telegram === 'failed') return 'delivery_failed';
    return 'success';
  }

  /** A server-authored review, not a client-derived plan or write authority. */
  function reviewOffer(result, now = Date.now()) {
    const b = result && result.fixed_plan_binding;
    const r = b && b.state === 'held' && b.reason === 'current_cycle_change_unconfirmed' ? b.review_confirmation : null;
    const plan = (p, required) => {
      if (!p || typeof p !== 'object' || Array.isArray(p)) return null;
      const name = typeof p.name === 'string' && p.name.trim() && p.name.length <= 240 ? p.name : null;
      const price = Number.isSafeInteger(p.price_minor) && p.price_minor >= 0 ? p.price_minor : null;
      const currency = typeof p.currency === 'string' && /^[A-Z]{3}$/.test(p.currency) ? p.currency : null;
      if (required && (!name || price === null || !currency)) return null;
      return { name, price_minor: price, currency };
    };
    if (!r || typeof r !== 'object' || typeof r.token !== 'string' || !r.token || r.token.length > 8192
      || !/^[A-Za-z0-9+/_=-]+$/.test(r.token)
      || typeof r.account_number !== 'string' || !/^[A-Za-z0-9-]{1,64}$/.test(r.account_number)
      || typeof r.service_line_id !== 'string' || !/^SL-[A-Za-z0-9-]{1,100}$/.test(r.service_line_id)
      || typeof r.expires_at !== 'string') return null;
    const expiry = Date.parse(r.expires_at);
    const from = plan(r.from_plan, false), to = plan(r.to_plan, true);
    if (!Number.isFinite(expiry) || expiry <= now || expiry > now + 6 * 60 * 1000 || !from || !to) return null;
    return { token: r.token, account_number: r.account_number, service_line_id: r.service_line_id,
      from_plan: from, to_plan: to, expires_at: r.expires_at };
  }

  globalThis.OPS_SYNC_RESULT = {
    reviewOffer,
    pauseAccepted,
    describe,
    describeFailure,
    isUncertain,
    pendingFor,
    executeAllState,
    fill,
    PENDING_TTL_MS,
  };
})();
