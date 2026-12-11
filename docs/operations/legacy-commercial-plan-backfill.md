# Link existing legacy account plans

This owner-run command links existing 100 GB / Unlimited agreements to the
existing `legacy-100gb` / `legacy-unlimited` catalog rows. It does not publish
plans, enable feature flags, contact Starlink, import supplier prices, change
financial/free status, or touch payments and issued invoice snapshots.

## Review first

Run `php artisan accounts:backfill-legacy-plans --json` on the intended database.
It is read-only, including no audit writes. Review every row, target plan ID,
price version and count. Keep the report securely: it contains account identifiers
and legacy financial values. No account or price count in a local test is a
production census.

Both existing plans must be active, unarchived fixed plans with their expected
legacy identity. The default preview uses their current USD monthly prices.
Only the existing USD 65 / USD 130 selling agreements qualify; this command is
not permission to change selling prices. A price revision can be selected
explicitly with `--price-100gb=ID --price-unlimited=ID`, including a historical
version that preserves the original agreement. Use the same IDs for preview and
apply. A missing supplier baseline is a warning and does not block account
linkage. Set the confirmed baseline through normal versioned pricing before
monthly invoices are issued; never infer it from sell price.

A candidate must have no commercial plan, price or quote binding. The existing
StoredPlan resolver determines its legacy plan; an unknown nonempty amount
never falls back to stale package text. Conflicting package text, incompatible
or unknown provider readings, and active activation/plan-change workflows are
excluded. Existing complete bindings are preserved, incomplete bindings are
reported rather than repaired, and quote accounts are untouched. Free accounts
can be linked but their financial status is preserved. Never map Local/Global
plans from allowance alone: handle the later staff list in a separate reviewed
reconciliation.

An account linked ONLY by its exact recorded `financial_value_amount`
(65 → 100 GB, 130 → Unlimited, the plan's own sell price) is a candidate: its
price does not move. An account with NO recorded financial value, identified
only by its `package` text, is NOT a candidate — it is reported as
`review_no_financial_value` and left for a separate, deliberate review (owner,
2026-11-07), because linking it would begin billing it at the standard price
where nothing priced it before. `--apply` never writes a held row.

## Apply the exact reviewed population

Take the normal database backup and schedule a short quiet window with catalog pricing/account
edits, activation and plan-change producers/workers paused, including external
sync writers. Row locks protect the account update; a quiet window also keeps
new workflow creation from racing the census. Do not kill in-flight workers.

The apply takes locking reads across accounts, provider readings, activation
jobs, plan-change executions and pending submissions inside one transaction. That
lock order is not the one the request paths and the provider sync take, so run
WITHOUT a quiet window it could deadlock against a live sync or execution claim.
If the backfill is the victim it rolls back whole and is safe to re-run; if the
other side is the victim a live request fails. The quiet window removes the race;
it is not optional for a busy database.

Run a fresh preview with both explicit price IDs. After reviewing it, run:

```
php artisan accounts:backfill-legacy-plans --price-100gb=ID --price-unlimited=ID --expected-digest=DIGEST --apply --json
```

`ID` and `DIGEST` are placeholders from the reviewed report, not literal values.
Any change in the resulting census or target choice rejects the whole apply.
The transaction locks target catalog rows and accounts, writes only commercial
bindings (plus the model timestamp), and verifies each durable
`account.legacy_commercial_plan_linked` audit record. An audit failure rolls
back the whole batch. The command creates no catalogs/prices, does not silently
repair exceptions, and is not exposed as an HTTP or employee API endpoint.

Rerun the dry run after apply: linked rows now report `already_linked`; another
reviewed apply is a no-op for them. Reconcile excluded accounts deliberately.
Use `accounts:provider-plan-mismatches --all --json` as an additional provider
comparison, not as a complete account census: it covers only recorded readings.
Restore paused producers after verification. Do not use a bulk null-out as a
rollback; review each audit before/after against any subsequent account changes.

## Verification

The focused suite is `tests/Feature/Accounts/LegacyCommercialPlanBackfillTest.php`.
It uses an isolated SQLite test database. Production application, MySQL
contention, and invoice readiness require separate deployment verification.
