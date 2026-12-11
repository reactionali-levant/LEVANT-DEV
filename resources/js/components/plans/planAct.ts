/**
 * Every write on the plans page goes through the page's one runner: it holds
 * the busy flag, reloads the catalog after a success, sends a stale second
 * factor to `/two-factor`, and reports the outcome where the person is looking.
 * Resolves true when the write succeeded.
 */
export type PlanAct = (operation: () => Promise<unknown>, done: string) => Promise<boolean>;
