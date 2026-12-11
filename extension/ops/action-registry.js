/*
 * The one door every surface uses to run an action.
 *
 * The menu, a keyboard shortcut and the LEVANT overlay all call `invoke(id)`;
 * none of them calls an operation directly, and none presses a button for
 * another. So "press the menu item", "press the shortcut" and "press the
 * overlay button" reach the SAME registered `execute` — the existing flow,
 * unchanged — and the guards below sit in front of all three at once.
 *
 * ## What it guards
 *
 *  - **One run at a time per action.** The lock is taken synchronously, before
 *    the first `await`, so a double click, a held key and a click on another
 *    surface in the same tick cannot both pass. It is held through a short
 *    cool-down after the run, the way each menu button used to stay disabled
 *    while it showed its result.
 *  - **One account write at a time.** Actions sharing an `exclusive` group —
 *    every Starlink or LEVANT write on the account page — never overlap, so an
 *    Execute All cannot run beside a billing contact or a pause.
 *  - **Availability is asked at execution.** Whatever a surface rendered a
 *    moment ago is not evidence; `available()` runs again inside `invoke`, and
 *    an action the caller cannot have is refused by id as well as by button.
 *
 * ## Two different "not now"s
 *
 * Whether an action MAY run here (`semanticAvailability`: the wrong page, no
 * line picked, a line already active, an account LEVANT definitely does not
 * match) and whether it can START this instant (`blocked`: it is running,
 * another account write is running or cooling down, the extension was
 * reloaded) are different facts with different lifetimes. The first is
 * worth keeping until the next read of the page; the second must be asked
 * live, because it ends on its own. They used to be one answer: a screen
 * that read the page during a billing contact's cool-down stored "another
 * operation is running" as though it were the account's state, and every
 * account button stayed disabled after the lock was long gone. So
 * `semanticAvailability` never looks at a lock, `blocked` is nothing but the
 * locks, and every lock taken or released is broadcast to `subscribe`rs so a
 * surface re-renders the moment it ends.
 *  - **A reloaded extension stops here.** An orphaned content script (the
 *    extension was reloaded under an open tab) can no longer reach the worker;
 *    `invoke` refuses rather than starting half an operation.
 *
 * These are the GENERIC guards. Every operation keeps its own stronger ones —
 * the reactivation's thirty-minute guard, its confirmation and its fresh read
 * after Confirm, the billing pending record — inside its execute.
 *
 * Pure: no DOM and no chrome.* of its own (the context check is injected), so
 * `tests/Support/ops-action-registry.mjs` executes it under Node.
 */
(() => {
  // `loading` / `success` / `error` are also the menu's CSS state classes.
  const STATUS = Object.freeze({ IDLE: 'idle', LOADING: 'loading', SUCCESS: 'success', ERROR: 'error' });

  const REFUSAL = Object.freeze({
    UNKNOWN: 'unknown_action',
    NOT_REGISTERED: 'not_registered',
    BUSY: 'busy',
    GROUP_BUSY: 'another_operation_running',
    UNAVAILABLE: 'unavailable',
    ORPHANED: 'extension_reloaded',
  });

  const DEFAULT_COOLDOWN_MS = 2000;

  /** `true`, `false`, or `{ok, reason, message}` from an action — always the last shape. */
  function normaliseAvailability(answer) {
    if (answer === true || answer === undefined) return { ok: true, reason: null, message: null };
    if (answer === false || answer === null) return { ok: false, reason: REFUSAL.UNAVAILABLE, message: null };
    if (typeof answer === 'object') {
      return answer.ok === true
        ? { ok: true, reason: null, message: null }
        : { ok: false, reason: answer.reason || REFUSAL.UNAVAILABLE, message: answer.message || null };
    }
    return { ok: false, reason: REFUSAL.UNAVAILABLE, message: null };
  }

  /**
   * @param {{catalog: {get: function(string): ?object, entries: object[]},
   *          contextAlive?: function(): boolean,
   *          setTimer?: function, onError?: function}} options
   */
  function create(options) {
    const catalog = options.catalog;
    const contextAlive = options.contextAlive || (() => true);
    const setTimer = options.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const onError = options.onError || (() => {});

    const actions = new Map();
    const states = new Map();
    const locked = new Set();
    const groupHolder = new Map();
    const listeners = new Set();

    const notify = (id) => {
      const state = stateOf(id);
      for (const listener of listeners) {
        try { listener(id, state); } catch (error) { onError(error); }
      }
    };

    const stateOf = (id) => states.get(id) || { status: STATUS.IDLE, text: null };

    const setState = (id, status, text) => {
      states.set(id, { status, text: typeof text === 'string' ? text : null });
      notify(id);
    };

    function register(id, implementation) {
      const entry = catalog.get(id);
      if (!entry) throw new Error('unknown action: ' + id);
      if (actions.has(id)) throw new Error('action registered twice: ' + id);
      if (!implementation || typeof implementation.execute !== 'function') throw new Error('action has no execute: ' + id);
      actions.set(id, {
        entry,
        execute: implementation.execute,
        available: typeof implementation.available === 'function' ? implementation.available : null,
        cooldownMs: Number.isFinite(implementation.cooldownMs) ? implementation.cooldownMs : DEFAULT_COOLDOWN_MS,
      });
    }

    const isRegistered = (id) => actions.has(id);

    /** The catalog entry of a REGISTERED action, or null. */
    const get = (id) => (actions.has(id) ? actions.get(id).entry : null);

    /** Registered actions, in catalog order, optionally only those for one surface. */
    function list(filter = {}) {
      return catalog.entries.filter((entry) => {
        if (!actions.has(entry.id)) return false;
        if (filter.overlay === true && entry.overlay !== true) return false;
        if (filter.shortcut === true && entry.shortcut === null) return false;
        if (filter.scope && entry.scope !== filter.scope) return false;
        return true;
      });
    }

    /** The lock check every path shares — synchronous on purpose. */
    function lockRefusal(action) {
      if (locked.has(action.entry.id)) return REFUSAL.BUSY;
      const group = action.entry.exclusive;
      if (group && groupHolder.has(group) && groupHolder.get(group) !== action.entry.id) return REFUSAL.GROUP_BUSY;
      return null;
    }

    /** Why an action cannot START right now, from the locks alone — or null. Synchronous, for rendering. */
    function blocked(id) {
      const action = actions.get(id);
      if (!action) return catalog.get(id) ? REFUSAL.NOT_REGISTERED : REFUSAL.UNKNOWN;
      if (!contextAlive()) return REFUSAL.ORPHANED;
      return lockRefusal(action);
    }

    /**
     * Whether an action may run, as the action itself decides it — never the
     * locks, never the extension's context. A surface may keep this answer
     * until it reads the page again; it pairs it with `blocked(id)`, asked
     * live, for what is transient.
     */
    async function semanticAvailability(id, context = {}) {
      const action = actions.get(id);
      if (!action) return { ok: false, reason: catalog.get(id) ? REFUSAL.NOT_REGISTERED : REFUSAL.UNKNOWN, message: null };
      if (!action.available) return { ok: true, reason: null, message: null };
      try {
        return normaliseAvailability(await action.available(context));
      } catch (error) {
        onError(error);
        return { ok: false, reason: REFUSAL.UNAVAILABLE, message: null };
      }
    }

    /**
     * Run an action once, from any surface.
     *
     * Resolves `{invoked: true, result}` when the execute ran — whatever it
     * concluded — or `{invoked: false, reason}` when nothing ran at all.
     */
    async function invoke(id, { source = 'unknown', context = {} } = {}) {
      const action = actions.get(id);
      if (!action) return { invoked: false, reason: catalog.get(id) ? REFUSAL.NOT_REGISTERED : REFUSAL.UNKNOWN };
      if (!contextAlive()) return { invoked: false, reason: REFUSAL.ORPHANED };

      const busy = lockRefusal(action);
      if (busy) return { invoked: false, reason: busy };

      // Taken before the first await: a second invoke in the same tick, from
      // any surface, sees the lock — and every surface hears that it was taken.
      locked.add(id);
      const group = action.entry.exclusive;
      if (group) groupHolder.set(group, id);
      notify(id);

      // Every path out ends here, and says so: a surface that drew other
      // buttons as blocked re-renders the instant they are not.
      const release = () => {
        locked.delete(id);
        if (group && groupHolder.get(group) === id) groupHolder.delete(group);
        notify(id);
      };

      let answer;
      try {
        answer = action.available
          ? normaliseAvailability(await action.available(Object.assign({}, context, { phase: 'execute', source })))
          : { ok: true, reason: null, message: null };
      } catch (error) {
        onError(error);
        answer = { ok: false, reason: REFUSAL.UNAVAILABLE, message: null };
      }
      if (!answer.ok) {
        release();
        return { invoked: false, reason: answer.reason, message: answer.message };
      }

      setState(id, STATUS.LOADING, null);
      const ctx = {
        id,
        source,
        context,
        status: (status, text) => setState(id, status, text),
      };

      let result;
      try {
        result = await action.execute(ctx);
        if (stateOf(id).status === STATUS.LOADING) setState(id, STATUS.SUCCESS, null);
      } catch (error) {
        onError(error);
        setState(id, STATUS.ERROR, null);
      } finally {
        // The result stays on screen through the cool-down, and the action
        // stays locked through it — the way a menu button stayed disabled.
        // No cool-down is no lock at all: a timer of 0 still waits for a task
        // that a key press can overtake, which refused a quick second toggle.
        const done = () => {
          states.set(id, { status: STATUS.IDLE, text: null });
          release();
        };
        if (action.cooldownMs > 0) setTimer(done, action.cooldownMs);
        else done();
      }
      return { invoked: true, result };
    }

    function subscribe(listener) {
      listeners.add(listener);
      return () => listeners.delete(listener);
    }

    return {
      register,
      isRegistered,
      get,
      list,
      semanticAvailability,
      invoke,
      state: stateOf,
      blocked,
      isBusy: (id) => locked.has(id),
      subscribe,
    };
  }

  /**
   * This world's registry: the content scripts of this extension share one
   * isolated world per page, so the auth helper and the operations menu
   * register into the same one and one key handler serves both.
   */
  function shared(options) {
    if (!globalThis.__levantActionRegistry) globalThis.__levantActionRegistry = create(options);
    return globalThis.__levantActionRegistry;
  }

  globalThis.OPS_ACTION_REGISTRY = { STATUS, REFUSAL, DEFAULT_COOLDOWN_MS, create, shared };
})();
