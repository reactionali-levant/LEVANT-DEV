# Home dashboard

`/api/platform/dashboard/*`: the per-section analytics, the rows behind a card,
and their files. The definition, source, timestamp and audience of every number
is [OPERATIONS_DASHBOARD.md](../architecture/OPERATIONS_DASHBOARD.md). Error
codes: [ERROR_CODES.md](ERROR_CODES.md).

## The home dashboard — `GET /api/platform/dashboard/analytics?period=`

`period` is one of `today`, `last_7_days`, `last_30_days`, `this_month`
(default), `previous_month`, `last_90_days`; anything else is
`validation_error` (422). Any verified session may call it: the decision is per
SECTION, and a caller with none gets `200` and `sections: []`, never a 403.

```
{ generated_at,
  period: {key, start, end, timezone, days},          // server-computed, app timezone
                                                       // (finance.daily is the same preset on the
                                                       //  provider-billing business calendar; finance.timezone names it)
  scope:  {kind, classifications:[{id,name}]},         // global|classification|classifications|own|accounts|activations|finance|none
  sections: [...],                                     // exactly the keys present below
  inventory?, operations?, requests?, approvals?, activations?, finance?, breakdowns?, health? }
```

- **A section the caller may not have is ABSENT**, not null and not hidden by
  the client. The SPA renders only what `sections` lists and reads no role.
- **Events vs snapshots.** An operation is a request that finished `done` in the
  period, filed under `status_updated_at` and typed by its CURRENT command; the
  inventory is `service_status` now. Never add a field that mixes them.
- **Counts are integers, zero included; unknown is never sent as 0.** Durations
  are hours (`median_hours`, `p90_hours`, `p95_hours`, `oldest_*_hours`), null
  when there is nothing to measure. `success_rate` is null, not 0, when nothing
  was decided. Money is a decimal STRING, summed in integer cents.
- **Scope never widens.** Inventory is `AccountScopeResolver`; requests are ONE
  identity by precedence (`RequestAnalyticsScopeResolver`: admin, Supervisor,
  Operator, Sender — a Supervisor's Operator assignment widens nothing);
  `requests.filed_by_type` is by the type FILED, plus `unknown`; activations need
  admin or `activations.process` and carry no hierarchy; finance is
  `ProviderBillingAuthorizer::viewScopeFor()`; health is admin. Names appear
  only for Classifications and Entities the caller already works inside.
- **Read-only.** Opening the dashboard writes nothing.

**The rows behind a card** — `GET /api/platform/dashboard/operations?type=&period=&page=`:

```
{ type, period, scope, total, devices, shows_executor,
  items: [{reference, type, identifier_type, identifier_value, account_number,
           completed_at, executor?, classification, entity, distribution_place,
           hierarchy_resolved, final_state, final_state_tone}],
  meta: {page, per_page, total, last_page} }
```

`type` is one of the seven request types (`validation_error` otherwise);
nothing else in the query string is read, and the scope is the caller's own
(`permission_denied` without one). `total` and `devices` equal the card's
`count` and `devices` for the same caller and period. `executor` is present
only when `shows_executor` is true — never for a Sender — and is null when no
actor was recorded.

**Files** — `GET /api/platform/dashboard/export?period=` (the visible sections)
and `GET /api/platform/dashboard/operations/export?type=&period=` (one card's
rows): XLSX, `row_limit_exceeded` (422) past 10,000 operation rows, audited as
`dashboard.exported` / `dashboard.operations_exported`.

The metric catalog, with each number's source and timestamp:
`docs/architecture/OPERATIONS_DASHBOARD.md`.
