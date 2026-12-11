# The operations dashboard

`/dashboard`, backed by `GET /api/platform/dashboard/analytics?period=…`.

One endpoint for every workspace. `DashboardAnalyticsService` decides which
sections a person gets, each from the authority that already guards the
matching page, and omits the rest. The SPA renders what arrived and never infers
a section from a role.

## Two kinds of number, never merged

- **Events** happened inside the period and are counted when they happened. A
  stop is a request of type `device_stop` that finished `done` inside the
  period.
- **Snapshots** describe the estate now. "Suspended now" is an account whose
  `service_status` is `إيقاف مؤقت` today.

A device stopped on the 5th and reactivated on the 10th is one stop and one
reactivation for the month, and it is not suspended now. Both are true, and they
answer different questions. The UI wording marks which is which: «حاليًا» /
«الآن» is a snapshot, «في الفترة» is an event count.

## Periods

`today`, `last_7_days`, `last_30_days`, `this_month` (the default),
`previous_month`, `last_90_days`. `AnalyticsPeriod` computes the boundaries in the
**application timezone** (`config('app.timezone')`, the one timestamps are
written in) and returns `start`, `end`, `timezone` and `days`. Both ends are
inclusive at second precision, so no instant belongs to two periods. The browser
never computes a boundary.

## Who sees what

| Section | Decided by | Admin | Supervisor | Operator | Sender | Billing | Finance | Custom / employee |
|---|---|---|---|---|---|---|---|---|
| `inventory` | `AccountScopeResolver` | all | their Classification | — ¹ | their Entities | — | — | their account scope |
| `operations`, `requests` | `RequestAnalyticsScopeResolver` | all | their Classification | their held Classifications | requests they filed | — | — | only with an Operator assignment |
| `approvals` | a supervised Classification, or admin | all | their Classification | — | — | — | — | — |
| `activations` | admin, or `starlink-intake.activations.process` | all | — | — | — | all jobs, counts only | — | with the permission |
| `finance` | `ProviderBillingAuthorizer::viewScopeFor()` | named `.view` only | — | — | — | own mailboxes (supplier) | ledger scope | with `.view` |
| `breakdowns` | the two scopes above | by Classification + top Entities | top Entities | by Classification when several | their Entities | — | — | top Entities |
| `health` | admin | yes | — | — | — | — | — | — |

¹ An Operator assignment confers no account visibility. An employee who is also
an Operator sees inventory through their employee scope, as on the accounts page.

Request scope is ONE identity, by precedence — admin, then Classification
Supervisor, then Operator, then Sender — and never a union. A Supervisor is
exactly one Classification: one who also holds an Operator assignment for
another Classification still sees only their own (the owner's ruling,
2026-09-25; the first version unioned them). An Operator row holding no
Classification confers nothing and the next identity is asked. A person with
no section gets `sections: []` and an explanatory empty state, never a 403.

## Metric catalog

Every event metric excludes soft-deleted requests, as every request list does.

### Operations — events (`intake_submissions`)

| Label | Definition | Timestamp |
|---|---|---|
| تفعيلات جديدة / عمليات الإيقاف / عمليات الإيقاف المؤقت / إعادات التفعيل / أعطال مُعالَجة / تغييرات كلمة المرور / تغييرات الباقة | requests whose CURRENT `command` is that type, `status = done`, not refused by a Supervisor | `status_updated_at` |
| N أجهزة مختلفة | distinct `(identifier_type, identifier_value)` among those | same |
| عمليات مكتملة في الفترة | the sum of the seven | same |
| العمليات المكتملة يوميًا | the same, per calendar day (`DATE(status_updated_at)`), plus not-done | same |

The type is the command the request FINISHED as. A fault converted to a
reactivation and completed is one reactivation and no fault — while the request
mix below still counts it as a filed fault, and the conversion is counted once.
Those are three different questions: what was asked for, what was done, and how
often the two differed. `device_stop` and
`device_temporary_stop` stay separate although both end in `إيقاف مؤقت`.
`plan_change` (2026-10-03) is the request an Operator marked «تم تغيير الباقة»;
it is not a reading of the plan, which completing it does not write. Its
series takes the palette's seventh slot (violet), beside password change.

### Requests — events and snapshots

| Label | Definition | Kind | Timestamp |
|---|---|---|---|
| مقدَّمة في الفترة | filed | event | `created_at` |
| أُنجزت / لم تُنجز في الفترة | reached `done` / `not_done`, never a Supervisor's refusal | event | `status_updated_at` |
| رفضها المشرف في الفترة | `approval_status = rejected` | event | `rejected_at` |
| مفتوحة الآن | `status = pending` | snapshot | now |
| بانتظار موافقة المشرف | pending, `approval_status = pending` | snapshot | now |
| قابلة للتنفيذ الآن | pending, `approval_status` in (`not_required`, `approved`) — `isOperatorActionable()` | snapshot | now |
| أنواع الطلبات المقدَّمة | filed, by the type it was FILED as: its `command` when never converted (`command_revision = 0`), else the `from_command` of its FIRST conversion; a converted row with no history counts as `unknown` | event | `created_at` |
| الوسيط / ٩٠٪ خلال | lead time `created_at → status_updated_at` of requests finished in the period (median; nearest-rank P90/P95) | event | `status_updated_at` |
| أقدم طلب مفتوح | now − oldest pending `created_at` | snapshot | now |
| متأخرة عن المهلة الآن | pending past its type's SLA (`IntakeSlaPolicy`, shared with the SLA page) | snapshot | now |
| تحويلات في الفترة / أزواج التحويل | `intake_submission_conversions` rows, except those the Supervisor REJECTED (they changed nothing) | event | conversion `created_at` |
| نسبة الطلبات المحوّلة | of requests filed in the period, share with at least one conversion that was not rejected (`command_revision` alone also moves on a rejection) | cohort | `created_at` |
| حوّلتها أنت | the same conversions, by this Operator's user | event | conversion `created_at` |

A Supervisor's refusal writes `status = not_done` with `rejected_at` and no
`status_updated_at`, so it is counted as a rejection and excluded from not-done
explicitly.

### Approvals — the supervised Classification only

| Label | Definition | Kind | Timestamp |
|---|---|---|---|
| موافقات في الفترة | `approval_status = approved` with an approver recorded (a trusted initiator's own request commits with none and is not an approval) | event | `approved_at` |
| رفض في الفترة | `approval_status = rejected` | event | `rejected_at` |
| أقدم طلب بانتظار الموافقة | now − oldest pending `approval_requested_at` | snapshot | now |
| وسيط انتظار الموافقة | `approval_requested_at → approved_at` for approvals in the period | event | `approved_at` |

Every conversion waits for the Classification Supervisor (since 2026-09-29), so
an approval an Operator later superseded is no longer on the row and no longer
counted; a REJECTED conversion restores the approval the request held before it,
which then counts again as the approval it always was.

### Activations — `intake_activation_jobs`, counts only

| Label | Definition | Kind | Timestamp |
|---|---|---|---|
| تفعيلات ناجحة / فشلت في الفترة | jobs `activated` / `failed` | event | `processed_at` (written once by Billing's decision) |
| نسبة النجاح | activated ÷ (activated + failed); null when nothing was decided | event | `processed_at` |
| حسب الباقة / نوع الجهاز | activated jobs by `package` / `device_type` | event | `processed_at` |
| بانتظار المعالجة الآن | jobs in an active status, per status | snapshot | now |
| أقدم تفعيل منتظر | now − oldest active job `created_at` | snapshot | now |
| وسيط زمن المعالجة | `created_at → processed_at` of decisions in the period | event | `processed_at` |

No Classification, Entity or account appears: Billing processes every job and
holds no branch visibility.

### Inventory — snapshots (`starlink_accounts`)

| Label | Definition |
|---|---|
| إجمالي الأجهزة | accounts in scope |
| الفعالة / المتوقفة حاليًا / جاهزة للتفعيل / غير مفعّلة بعد | `ServiceStatus::match(service_status)` is that status |
| توزيع حالة الخدمة | every approved status (zero included), the two retired words as legacy, empty as `unset`, anything else as one `other` bucket — never mapped to active or suspended |
| حسب نوع الجهاز | `device_type`, unknown values counted as unknown |
| حسب الباقة | `financial_value_amount`, LEVANT's amount for the plan's identity (`ProviderPlanValue::packageFor()`): `65.00` is 100GB, `130.00` is Unlimited, anything else — null, a provider price, `65.50` — is `unknown` («غير محدد») |

Every figure but one reads a restricted-projection field. The package split
reads `financial_value_amount`, because the `package` column is written only by
the activation workflow and was null for most of the estate. Since 2026-11-10
a sync no longer rewrites that amount on an account billed from a commercial
price, so a linked account is counted by the amount it was last given, not by
its plan; the split leaves the
server as a plan CATEGORY per scope, never as an amount, and nothing is written
back to `package` or anywhere else. Nothing else financial is counted.

### Finance — events (`provider_billing_entries`, `current()` rows)

The days are the SAME named preset resolved on the provider-billing business
calendar (Europe/Istanbul, `ProviderBillingBusinessTime`), because `paid_on` is
a business-calendar day; the section carries `timezone` to say so. In the
application's UTC the first three local hours of a day, and of a month, would
count under the previous one and disagree with the ledger page.

| Label | Definition | Timestamp |
|---|---|---|
| مدفوعات المورد في الفترة | sum of `amount_usd`, in integer cents | `paid_on` |
| المتبقي للدفع للمورد | the same, for days with no live settlement — the ledger's own predicate | `paid_on` |
| حسابات دُفع اشتراكها | distinct `acc_snapshot` | `paid_on` |
| أيام الدفع / أيام سُدِّدت للمورد | days carrying the caller's rows / those with a live settlement | `paid_on` |
| مشاكل تحتاج متابعة | `ProviderBillingAttention::count()` — current, against the account as it stands | `paid_on` |

This is SUPPLIER cost, never a customer or device payment.

### Health — administrator only

| Label | Definition |
|---|---|
| بلا مجموعة طلبات صالحة | active Classifications that `IntakeRoutingService::routableGroupFor()` refuses, each with its reason (`missing`, `inactive`, `invalid_chat_id`). Their requests reach no group. |
| بلا مشغّل نشط | active Classifications for which `IntakeRoutingService::operatorsFor()` is empty |
| تفعيلات تعذّر إرسالها | jobs in `dispatch_failed` |
| حسابات بلا تصنيف | accounts with no `classification_id` |

## The rows behind a card

Each operation card with a non-zero count links to
`/dashboard/operations/<type>?period=<key>`, which lists
`RequestOperationsAnalytics::operationRows()` — the query the card's count is a
GROUP BY of — newest completion first, 25 per page, in the caller's own request
scope (`GET /api/platform/dashboard/operations`). For one person, type and
period, the card's «N عمليات» is the page's row total and its «M أجهزة مختلفة»
is the page's `devices`; `DashboardOperationDrilldownTest` asserts both for
every viewer shape.

A row carries the reference, type, the identifier as filed, the operational
number (the request's own, or for a New Activation the account it activated),
the completion time, the three hierarchy names through `hierarchySnapshot()`,
and the final state from `RequestStatusPresenter`. The executor is
`status_updated_by_user_id` — the recorded actor, «غير مسجل» when nobody was —
and is never inferred from the owning Operator. A Sender's rows carry no
executor column at all.

## The files

«تنزيل Excel» on the dashboard (`GET /api/platform/dashboard/export`) writes the
sections the caller sees — الملخص (period key, start, end, timezone, generation
time, scope, headline figures, per-type counts), العمليات (the drill-down query
over every type), الطلبات, التفعيلات, الأجهزة, المالية, حسب التصنيف والجهة —
built from the same payload the page renders, so a section the caller lacks has
no sheet. Configuration health is not exported. «تنزيل النتائج» on the
drill-down page (`GET .../operations/export`) is that page's rows, every page of
them. Both write through `SpreadsheetSafeCell`, refuse more than 10,000
operation rows (`row_limit_exceeded`), and are audited.

## What is deliberately NOT here

- **"Devices paid this month."** `starlink_accounts.payment_date` is
  Starlink's billing day — a day of the month, with no month or
  year — and `payment_due_date` is that day in the current calendar month,
  rolled forward daily and overwritten in place (DECISIONS, 2026-10-17). No
  column records that a customer paid, or when, so any such count would be
  invented. Supplier payments are in the finance section and are labelled as
  supplier cost.
- **Monthly trends of the estate.** `service_status` is current-only. There is no
  status history, so "suspended at the end of August" cannot be answered, and
  the dashboard does not draw it.

## Data notes

- **`status_updated_at` is the completion time.** Until 2026-09-25
  `SubmissionStatusService` also restamped it on a note-only edit, which moved a
  September completion into the month the note was added. It now changes only
  when the status does. Rows edited that way before the fix keep the later time;
  they cannot be told apart from the data and are not repaired.
- A terminal request with no `status_updated_at` cannot be placed in time and is
  absent from period metrics.
- Soft-deleted requests are excluded everywhere.

## Performance

About sixty grouped aggregate queries for an administrator's load, independent
of how many Classifications exist — `DashboardAnalyticsScopeTest` asserts the
count does not grow with them. Per-day series are one `GROUP BY DATE(...)`
each; percentiles are computed in PHP over the period's own completions.
`intake_submissions` gained `(status, status_updated_at)` and `(created_at)`
after the query plans showed the period windows walking the `status` index and
scanning the table. There is no cache: the numbers are operational, and a cache
keyed wrongly would hand one scope's aggregates to another.
