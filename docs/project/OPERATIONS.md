# Operations

How LEVANT is deployed, run, checked and recovered. Commands here were checked
against the code; host facts marked *observed* were recorded on the production
host and should be re-checked there before relying on them.

AI agents have no production authority (see [CLAUDE.md](../../CLAUDE.md) § 9):
everything below is for the owner or an operator to run.

## 1. Environment

- **Production:** `https://sl-helper.levant-link.com`, app at
  `/var/www/sl-helper`, deployed as an in-place git checkout of `main` (no
  tags, no atomic swap).
- **Runtime:** PHP **8.4** (`composer.json` says `^8.3`, but locked packages
  need 8.4), `php8.4-fpm`, Node 20+ for the build, MySQL.
- **PHP `ext-imap` is required in production** (`php8.4-imap`). The mail codes
  and reset links are read by `NativeImapMailboxReader`, the reader
  `MailboxReaderContract` is bound to, which calls `imap_*`; without the
  extension it throws when it is built, and every such read fails. The test suite never needs it, so `composer.json`
  lists it under `suggest` and nothing local catches its absence. A userland
  reader that would remove the dependency is optional technical debt, not an
  open product decision.
- *Observed:* nginx `fastcgi_read_timeout 30`, `client_max_body_size 50m`;
  php-fpm `upload_max_filesize 2M`, `post_max_size 8M`. Smart Import accepts up
  to `ACCOUNTS_SMART_IMPORT_MAX_FILE_BYTES` (20 MB by default), so a large file
  is refused by PHP first unless the pool limits were raised.
- **Queue:** `QUEUE_CONNECTION=database`, one supervisor program
  `sl-helper-queue` running
  `php artisan queue:work --queue=default --tries=1 --timeout=600 --memory=256`
  as `www-data` (`stopwaitsecs=620`, one process).
  `ApplySmartImportJob` overrides the job timeout to **1800 seconds**, with
  one attempt. The recorded Supervisor stop allowance is therefore too short
  to guarantee that an active import finishes: a direct stop/restart can kill
  it after 620 seconds. Use the graceful drain described below before stopping
  the worker for a release.
- **Local development:** see the root [README.md](../../README.md). The default
  test suite is sealed on SQLite in memory; the MySQL suite
  (`composer test:mysql`, database `starlink_helper_concurrency`) truncates
  tables, so check where `.env` points first.

## 2. Deploying

### Ordinary release

For the 2026-10-24 release, use the maintenance cutover below instead: its two
new columns must exist before the updated application handles operational work.

```bash
cd /var/www/sl-helper && git status --short        # look before pulling
umask                                               # must print 0022 (or 0002) — never 0077
git pull --ff-only origin main
composer install --no-dev --optimize-autoloader --no-interaction   # when the lock changed
npm ci && npm run build                             # always the same commit as the PHP
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
sudo systemctl reload php8.4-fpm
# Read-only: the web server must be able to read what this shell generated.
sudo -u www-data test -r bootstrap/cache/config.php && sudo -u www-data test -r public/build/manifest.json && echo readable
find bootstrap/cache public/build storage/framework/views \( \( -type f ! -perm -g+r ! -perm -o+r \) -o \( -type d ! -perm -g+x ! -perm -o+x \) \) -print
```

- **The release shell's umask is part of the release.** Every cache and the
  SPA build are created by this shell and read by PHP-FPM and nginx as
  `www-data`. A shell left on `umask 077` — after a private backup (§ 9) — makes
  them owner-only: the deploy user, and every check it runs, read them fine
  while the site answers 500/403 (2026-11, repaired by hand). Run the private
  steps in a subshell so their umask cannot outlive them, and confirm `umask`
  before the release. The last two commands are read-only: the `find` must
  print nothing. `production:verify-runtime` also reports the shell's umask and
  any owner-only generated file, as warnings (it cannot know the web server's
  user). The repair is to fix the modes (`chmod -R a+rX public/build`,
  `chmod -R ug+rwX storage bootstrap/cache` with the ownership of § First
  deploy), never to rerun a migration.
- The SPA bundle and the API are one contract: never deploy one without the
  other.
- **A release that drops a column** (for example
  `2026_09_18_000002_drop_financial_value_currency…`): deploy the code, cache,
  restart the worker and reload FPM, confirm
  `sudo supervisorctl status sl-helper-queue`, and only then migrate — so no
  running process still reads the column.
- **Migrations with preconditions refuse rather than guess.** For example
  `2026_09_17_000003` needs a named holder of `provider-billing.view` and
  `.correct-full` first
  (`php artisan platform:grant-explicit-permission <email> <key>`), and
  `2026_10_04_000005` refuses while invalid handoff rows exist. Read the
  refusal and fix the data; never edit an already-run migration.
- **Never** run `migrate:rollback` in production; roll forward. Never rotate
  `APP_KEY` (`key:generate` only on a first deploy with an empty key).
- Drain the worker rather than kill it: with `--tries=1` a killed job is never
  retried. A long Smart Import apply resumes from its last committed chunk.
  `queue:restart` requests an exit after the current job; its success message
  does not prove that the old process has exited. Observe the original
  Supervisor worker PID before declaring the worker updated. Do not follow
  that request immediately with `supervisorctl restart`.

### Deploy notes: extension 0.25.0, a fuller inventory report (2026-11-21)

- No migration, no flag. The server change is read-only: LEVANT's verdict in
  `account-context` gains `service_end` (contract). Deploy the server first,
  then build 0.25.0 from the same commit and distribute it — the Hub, the
  owner's copy and Hermes's (`LevantOPS`, reloaded in place).
- Either order still works: 0.25.0 against an older server shows no
  `service_end`; an extension older than 0.23.3 sends no end date, so it reads
  `not_reported`.
- One visible change: a line whose scheduled stop LEVANT does not hold reads
  «يحتاج مزامنة» until a sync records it («مزامنة LEVANT» or «تنفيذ الكل»).
- Hermes's runner accepts 0.25.0 already (its own rollout, 2026-11-20).

### Deploy notes: the date applies the stop, and one billing flow (2026-11-20)

- One additive migration, `Accounts/2026_11_21_000001_add_status_applied_at_to_provider_service_schedules`
  (nullable column; `down()` drops it). Run it with the release.
- From then on `accounts:mark-provider-schedules-due` writes «إيقاف مؤقت» at a
  schedule's date for a line LEVANT holds «فعال» (DECISIONS, 2026-11-20). Rows
  already `due_unverified` before the deploy are not revisited; the next sync
  of such a line decides it.
- Extension 0.24.x is independent of this server change (it needs none) and
  can ship before or after it. Hermes needs its runner to accept 0.24.x and
  count `billing=replaced` (see extension/README.md, «One billing flow»).

### Deploy notes: provider service-end schedules (2026-11-18)

Deploy reviewed backend code and the additive `provider_service_schedules`
migration before resuming requests or the scheduler; account resources read the
new table. Release unified extension 0.23.3 to both the employee and Hermes copies
last. Do not start inventory as part of this release. Rollback restores old code
first and retains the table; rolling its migration down destroys schedule history.

`accounts:mark-provider-schedules-due` runs each minute in UTC. It marks only local
`due_unverified`, makes no Starlink call and does not change confirmed service
status or financial records. A fresh provider sync still confirms execution.
Explicit null from a newer successful read cancels a pending schedule; a missing,
malformed or failed read never means cancellation. One authorized raw observation
confirmed the null contract after Resume before effect; this is not a universal
assumption about every service-line response or a Standby flow.

The task processes at most 1000 rows with a cooperative 30-second budget checked
between rows. Database lock waits can exceed that budget. Scheduler and manual
invocations use five-minute leases; account/schedule row locks and state rechecks
protect duplicate transitions if a lease expires. Real MySQL/distributed-cache
contention is separate from the local SQLite/array-cache regression tests.

User-run, read-only verification after deployment:

```bash
php8.4 artisan migrate:status --path=app/Modules/Accounts/Database/migrations
php8.4 artisan schedule:list --timezone=UTC
php8.4 artisan accounts:mark-provider-schedules-due --status
```

Migration status and `schedule:list` prove schema/registration only, not cron
execution. Cron launch logs or the global scheduler heartbeat do not prove this
specific task completed. Its read-only status exposes safe UTC last-start,
last-success and last-failure metadata, with no account IDs or exception text.
Check two advancing successful timestamps across scheduler intervals without
manually running the task, compare failure freshness, and inspect
`remaining_due_count`. A successful bounded batch is not all-work completion and
never provider-stop proof. Missing/stale evidence is not success; cache outages
can prevent failure evidence from being written. Evidence expires after seven
days. `--dry-run` inspects a bounded due batch without changing schedules or
execution evidence; it is not a substitute for observing recurring completion.

### Deploy notes: bulk due date, billing account and plan (2026-11-15)

- One migration, `Accounts/2026_11_16_000001_generalize_account_bulk_note_appends`,
  with the ordinary release (`php artisan migrate --force`), after the one
  below: it renames `account_bulk_note_appends` to `account_bulk_applications`
  and adds `operation` (default `notes`, so existing rows read as before). The
  scheduled prune now names `AccountBulkApplication`. `down()` drops the column
  and renames the table back.
- Deploy the PHP and the SPA build together: the dialog sends a plan
  preview's token, and a plan apply without one is refused (a page open from
  before the deploy is refused once and works after a reload). No flag. The
  plan is offered only to a person named for `starlink-plans.manage`
  (EXPLICIT_ONLY) who may edit accounts and see financial fields — ask the
  owner before granting.
- Nothing here writes to Starlink. A bulk due date lasts until the next daily
  refresh moves it into the current month (the day holds) and until Provider
  Sync next writes Starlink's billing day; a bulk billing account and plan
  last until somebody changes them, though a later sync may bind a line back
  to the plan Starlink reads.

### Deploy notes: bulk edits of the account type, financial status and notes (2026-11-15)

- One additive migration, `Accounts/2026_11_15_000001_create_account_bulk_note_appends`,
  with the ordinary release (`php artisan migrate --force`). An empty table: one
  small row per applied bulk notes append (its preview's operation id, the
  person, two counts, the time), so a retry of the same preview is never applied
  twice. Nothing reads it but that apply. The scheduler prunes rows older than
  two days (§ 4); without a running scheduler it only grows by one row per
  applied append. `down()` drops it — nothing else depends on it.
- Deploy the PHP and the SPA build together: the dialog sends the preview's
  token, and an apply of a notes append without one is refused. A page left
  open from before the deploy is refused once (`validation_error`) and works
  after a reload. No flag, grant or Extension release.

### Deploy notes: account plan history and the edit form's plan change (2026-11-14)

- One additive migration, `Accounts/2026_11_14_000001_create_account_commercial_plan_periods`,
  with the ordinary release above (`php artisan migrate --force`). It creates an
  empty table and writes no rows: nothing is back-filled. The current month —
  the only one the generate action issues — is billed exactly as before. History
  covers an account only from its first recorded change, so a closed month is
  refused (`plan_history_unknown`) for every account at deploy. Its `down()`
  refuses once history exists — roll forward. Migration and rollback were run
  on a throwaway local MySQL 8.4.11 (#140); confirm the production server's
  version before deploying, since nothing here checked it.
- Deploy the PHP and the SPA build together. No flag, permission grant or
  Extension release accompanies it. The edit form's «الباقة» section appears
  only to a person holding `starlink-plans.manage` (EXPLICIT_ONLY), accounts
  update and the financial fields; ask the owner before granting.
- No baseline capture or seed accompanies this deploy, and none may be run
  without the owner's decision (DECISIONS, open: plan history before an
  account's first recorded change).

### Deploy notes: a finished plan change no longer holds the fixed-plan binding (2026-11-14)

- PHP only: no migration, flag, grant, SPA build or Extension release.
- With `PROVIDER_FIXED_PLAN_SYNC_MODE=live`, the first clean sync of an account
  that only a VERIFIED automated plan change held now evaluates the binding
  again, and binds the plan its reviewed read map names if every other gate
  passes. Which accounts that is can be seen before deploying with the
  SELECT-only query in the fix's pull request, and after it with
  `php artisan accounts:fixed-plan-binding-holds` (read-only): `released_by_fix`
  rows, whether a sync demonstrably held them (`evidence: confirmed_held`) and
  whether the line's last read names another plan (`plan_difference`).
  Accounts held by a pending request or an unfinished execution
  (`still_owned`) stay held.

### Deploy notes: billing-day selection, account edits and Data Entry (2026-10-24)

- Apply `2026_10_24_000001_add_previous_billing_account_to_reservations`
  before using the new billing reservation path. It adds one nullable
  snapshot column; it does not rewrite account mailboxes or old reservations.
  Old reservations retain their original blank-or-already-committed rule.
- The server now allocates from the live Starlink billing day even when
  LEVANT holds a readable mailbox from another day. The current Extension
  already sends that day and supports reserve/commit/release, so this change
  requires no Extension update. Existing provider contacts are still not
  replaced automatically.
- Deploy the SPA build with the API for the account-edit fixes: visible
  field errors, the separate status permission, location-only saves, and
  status validation against the edit's final identifiers. No permission
  grants or historical account updates accompany this release.
- The saved Data Entry chat/topic pair is now recognised for incoming blocks
  by both webhook routing and the bot handler. No relay-thread row is needed
  for that destination. The explicitly configured legacy inbound room keeps
  working; no environment change, new migration, or historical relay rewrite
  accompanies this routing correction. It does not verify a Plan Change or
  retry an outbound notice.
- Apply `2026_10_24_000002_add_manual_plan_change_completion_to_data_entry_tasks`
  before enabling the updated completion services and task projection. It adds
  one nullable JSON snapshot column, with no historical rewrite. Successful
  manual Plan Change completion now creates its own follow-up and after-commit
  notice; provider verification remains independent. Deploy the API and SPA
  together so both distinguish the task source. Already-completed requests are
  not automatically backfilled, reopened or resent; the read-only diagnostic
  below identifies those missing follow-ups for deliberate recovery review.

**Maintenance cutover for this release, in order:**

1. Before downtime, reject a dirty checkout, fetch the intended release branch
   and verify its full commit SHA against the reviewed release. Verify the
   deployed base too; do not overwrite local work or silently deploy a newer
   branch tip. A feature branch that has not been merged is not deployed by
   pulling `main`. Keep the previous SHA for diagnosis, not an automatic reset.
2. On the old release, run
   `php8.4 artisan down --render=errors::503 --retry=60` and verify that
   `storage/framework/down` contains the rendered template. This cutover uses
   the configured **file** maintenance driver: the early response in
   `public/index.php` protects requests while code/autoload files change.
   The cache maintenance driver does not provide that file-based early response.
   No operational route bypasses maintenance; the framework `/up` probe does.
3. Record `sudo supervisorctl pid sl-helper-queue`, then run
   `php8.4 artisan queue:restart` with the old cached configuration still in
   place. Wait for that **original PID** to exit naturally before any checkout,
   Composer command or cache/config change. Allow up to 1900 seconds for the
   1800-second import job; if it has not exited, stop the deployment and leave
   maintenance enabled rather than sending a kill. The restart marker uses the
   default cache store and prefix, which must be shared with the worker
   (`database` or `file`, not `array`/`null`). Do not clear that cache while
   waiting. Maintenance prevents the replacement worker from taking another
   job; stop that idle replacement with `sudo supervisorctl stop sl-helper-queue`
   and verify it is stopped. If the original exits without a replacement,
   keep it stopped until the release is ready. Scheduled commands do not opt
   into maintenance execution; an already-running command must finish too.
4. Switch to the verified release SHA without forcing/resetting local history.
   Both dependency lock files are unchanged, but refresh the new classes with
   `composer dump-autoload --no-dev --optimize`; if the locked production
   dependencies are not already installed, use
   `composer install --no-dev --optimize-autoloader --no-interaction` instead.
   Composer's post-autoload hook clears cached configuration, so it belongs
   **after** the drain. Build the SPA from this same SHA with
   `npm ci --include=dev` and `npm run build`. With traffic and workers still
   paused, apply only the two additive migrations:

   ```bash
   php8.4 artisan migrate --force \
     --path=app/Modules/Accounts/Database/migrations/2026_10_24_000001_add_previous_billing_account_to_reservations.php \
     --path=app/Modules/Accounts/Database/migrations/2026_10_24_000002_add_manual_plan_change_completion_to_data_entry_tasks.php
   ```

5. Run `config:cache`, `route:cache` and `view:cache` with PHP 8.4; confirm
   maintenance still uses the file driver. Reload `php8.4-fpm`, start
   `sl-helper-queue` and verify it is running, and check `/up` while maintenance
   still blocks operational routes. Only then run `php8.4 artisan up` and
   check `https://sl-helper.levant-link.com/healthz` for its JSON `status: ok`.
   If a step fails before `up`, leave maintenance enabled and do not start a
   stopped worker or automatically roll back migrations. If the final health
   check fails after `up`, re-enter maintenance and inspect the failure.

### Deploy gate: the Operator chat binding

From the release that binds an active Operator to its user's current chat
(PR #45), the intake bot answers an Operator's buttons only from
`users.telegram_chat_id`, and only when it equals `intake_operators.telegram_id`.
An active Operator whose user has no chat, or another one, loses every button
on deploy. **Before that deploy, run this read-only census on production and
repair every row it returns — one by one, by hand.** There are few Operators;
nothing backfills them, and no migration may.

```sql
-- Read-only. Every ACTIVE Operator whose row's chat is not its user's current chat.
SELECT o.id AS operator_id,
       o.user_id,
       u.email,
       o.telegram_id AS operator_chat,
       u.telegram_chat_id AS user_chat,
       CASE
         WHEN u.id IS NULL THEN 'operator_user_missing'
         WHEN u.telegram_chat_id IS NULL AND holder.id IS NOT NULL THEN 'operator_chat_held_by_another_user'
         WHEN u.telegram_chat_id IS NULL THEN 'operator_chat_unlinked'
         ELSE 'operator_chat_mismatch'
       END AS finding,
       holder.id AS chat_held_by_user_id,
       u.disabled_at IS NOT NULL AS user_disabled,
       (SELECT COUNT(*) FROM intake_submissions s
         WHERE s.owner_operator_id = o.id AND s.status = 'pending' AND s.deleted_at IS NULL) AS pending_requests_owned
FROM intake_operators o
LEFT JOIN users u ON u.id = o.user_id
LEFT JOIN users holder ON holder.telegram_chat_id = o.telegram_id AND holder.id <> o.user_id
WHERE o.is_active = 1
  AND (u.id IS NULL OR u.telegram_chat_id IS NULL OR u.telegram_chat_id <> o.telegram_id)
ORDER BY o.id;
```

After the deploy, `php artisan intake:verify-identities --all` reports the same
rows under the same codes. Repair each one deliberately, after confirming with
the person which phone is theirs:

- `operator_chat_unlinked` — the user has no chat. Link the user to the
  Operator's chat on the Users page; that makes the two agree and is allowed.
- `operator_chat_mismatch` — two chats. Relink the user on the Users page to
  whichever chat is the current phone — the user's own, or the Operator's —
  and the Operator row moves with it (`followUserChat()`). The Operators page
  no longer rebinds a row (2026-10-17).
- `operator_chat_held_by_another_user` — the Operator's chat is linked to a
  different person. An owner decision: deactivate the Operator, or link this
  user to their own phone on the Users page, which moves the row with it.
- `operator_user_missing` — the row's user no longer exists; deactivate it.

Deploy only when the census returns no rows, apart from rows with
`user_disabled = 1`: a disabled user's Operator has no buttons today either.
`pending_requests_owned` shows whose requests wait on the repair.

### Deploy notes: request claim and «إضافة حساب تقني» (2026-10-22)

The release that restores the Operators' Relay Groups (below) also makes
request ownership explicit and adds one request type.

- **One migration**, `2026_10_22_000001_create_intake_request_offers_table`:
  a new table recording the «📌 حجز الطلب» cards; `down()` drops it. Nothing
  existing is rewritten.
- **Ownership on deploy.** Requests already filed keep their
  `owner_operator_id`; nothing is reshuffled. From the deploy, a request whose
  Classification has several eligible Operators is filed with no owner and
  offered to each of them, and only its owner works it — a card drawn before
  the deploy still shows work buttons to a colleague, and its presses are
  refused. A single eligible Operator still owns a request from filing.
- **Owners who can no longer work their requests.** Switching an Operator off,
  removing them, disabling their user or taking a Classification from them
  now releases their pending requests (audited, offered again). Requests
  stranded with such an owner before the deploy wait until the request is next
  announced or the Operator is saved again. This read-only census lists them:

  ```sql
  SELECT s.id, s.reference, s.classification_id, s.owner_operator_id,
         o.is_active AS operator_active,
         u.id IS NULL OR u.disabled_at IS NOT NULL AS user_unusable
  FROM intake_submissions s
  JOIN intake_operators o ON o.id = s.owner_operator_id
  LEFT JOIN users u ON u.id = o.user_id
  WHERE s.status = 'pending' AND s.deleted_at IS NULL
    AND s.command <> 'new_activation' AND s.classification_id IS NOT NULL
    AND (o.is_active = 0 OR u.id IS NULL OR u.disabled_at IS NOT NULL
         OR NOT EXISTS (SELECT 1 FROM intake_operator_party p
                        WHERE p.intake_operator_id = o.id
                          AND p.classification_id = s.classification_id));
  ```

  Saving that Operator switched off on «مشغّلو الاستقبال» (again, if it already
  is) releases them; no row is edited by hand.
- **«إضافة حساب تقني».** Run `php artisan intake:set-commands` after the deploy
  so the slash menu offers `/technical`; the inline menu and the help need
  nothing. The web «طلباتي» form does not offer the type.

### Deploy notes: the intake control plane (2026-10-16)

The release that makes «إدارة الاستقبال» the one control plane changes where
Senders' conversations go and which Intake rows the bot answers. Both are
read from data the release does not change, so look before and after:

- **Conversations go to the Operators' Relay Groups (2026-10-22).** The
  `intake_operators.relay_*` values kept since 2026-10-16 become live again
  with this release — an Operator with `relay_enabled` and a chat id starts
  receiving their Classifications' conversations at once. Before deploying,
  run `php artisan intake:report-relay-destinations` (read-only; `--json` for
  a file): per Classification it lists the Intake Group and the Operators'
  relay groups (`relays_to_one_operator_group`,
  `relays_to_several_operator_groups`, or
  `relays_nowhere_until_an_operator_group_is_set`), and the mapping section
  flags the topics written into Intake Groups between 2026-10-16 and
  2026-10-22, which answer nobody afterwards. Set or clear each Operator's
  group on «مشغّلو الاستقبال». No row is rewritten.
- **A linked identity answers only on its user's chat.** A Sender or
  Supervisor row whose `telegram_id` drifted from its user's
  `users.telegram_chat_id` stops answering on deploy, as Operators already
  did. `php artisan intake:verify-identities --all` lists them. Repair each one
  deliberately: relinking the user on the Users page now moves every row
  linked to them; nothing backfills them.
- **Operators are created from the user's chat** (2026-10-17). The Operators
  page names only the Platform User and copies their `users.telegram_chat_id`;
  a user with none is refused until it is linked on the Users page. Existing
  rows are not touched.
- **Operators hear nothing about a New Activation** (2026-10-17). The
  known-serial hold goes to the bot administrators with
  `can_receive_operational_alerts` («إعدادات البوت»); with none configured it
  reaches nobody and is logged (`intake.activation.operational_alert_unavailable`)
  — check before the deploy that at least one active recipient exists. An
  Operator notice still owed at the deploy is retired by
  `intake:activation-recover` within five minutes, never sent; a retired hold
  notice raises the hold's alert if the attempt is still held. Holds the
  Operators were already told about before the deploy are not alerted again:
  they stay visible on «عمليات التفعيل». Migration `2026_10_17_000001` widens
  the operational-alert CHECK for `known_serial_hold` (MySQL only); its
  rollback refuses while such a row exists.
- **An activation attempt may record no «الجهة الفرعية»** (2026-10-20).
  Migration `2026_10_20_000001` makes `intake_activation_jobs.distribution_place`
  nullable (the Place is optional Intake metadata) and changes no row; on
  SQLite it restores the `active_slot` guard triggers the table rebuild drops.
  Its `down()` refuses while an attempt without a Place exists (roll forward).
  `intake:verify-entity-bound-readiness` lists a branch with no Place as a
  notice and no longer fails on it; a branch with no public code still fails.
- **The announcement migration** (`2026_10_16_000001`) creates
  `intake_announcement_runs`, adds `intake_announcements.audience` and
  `deliveries.run_id`, and turns each announcement's deliveries into a `test`
  run and a `send` run counted from them; nothing is deleted. A
  `SendIntakeAnnouncementJob` queued before it sends the announcement's latest
  send run. Its `down()` refuses once any recipient was sent one announcement
  twice (roll forward).
- The bot administrators' `can_manage_*` flags no longer do anything (the
  commands they opened are retired) and are not offered; the columns remain.

### Pre-go-live gate: the Hermes org-wide operator (ships dormant)

The read bridge (`GET /api/starlink/intake/requests[/{id}]`,
`module.starlink.intake.read`), the write actions on `module.starlink.intake.operate`
— claim (`POST …/{id}/claim`), escalate (`POST …/{id}/supplier-handoff`),
withdraw (`POST …/{id}/supplier-handoff/withdraw`), convert
(`POST …/{id}/convert`, Supervisor still approves) and complete
(`POST …/{id}/complete`, a `done` only on verified execution evidence) — and the two flags
(`intake_operators.operates_all_classifications`,
`intake_bot_settings.hermes_autonomous_enabled`) ship **dormant**: the flags
default false, pairing never mints either ability, and no admin endpoint sets
either flag. Nothing runs until the Hermes identity is provisioned by hand, and
it must not be provisioned in production until the audited tooling below exists.

**Why this is a gate, not a convenience.** `operates_all_classifications` widens
the operator's held classifications to the whole estate, and that reach is read
by the WORK/close paths too (claim, complete, supplier-task, analytics, the
operator bot) — not only the read endpoint. So a flagged identity that *also*
had a web password, 2FA or a linked Telegram chat could claim and complete any
request estate-wide through a cookie session or the bot, with no new ability.

Provisioning preconditions, all required:

- A **dedicated** user for Hermes, **non-interactive and not an admin**: no web
  password (`password_set_at` null), no 2FA enrolment, **no `telegram_chat_id`**,
  and **not `is_admin`/`role=admin`**. Its only authority is the bearer token.
  `php artisan intake:verify-identities --all` warns
  (`operator_org_wide_interactive_credential`) on an interactive credential and
  **errors** (`operator_org_wide_is_admin`) on an admin identity. Admin matters
  because it would reach the `operatorCanManage` is_admin shortcut and bypass
  classification scope; the agent operate route also refuses an admin at runtime.
- The `operates_all_classifications` flag set with `forceFill` through an
  **audited** step (an `audit_events` row), never raw SQL and never mass
  assignment — the flag is not fillable.
- A token carrying **only** the needed agent ability — `module.starlink.intake.read`
  for read/diagnosis, or `module.starlink.intake.operate` for the write actions
  (claim, escalate, withdraw) — with explicit abilities (never a `*` token), a
  short TTL and a revoke step. The two abilities are separate so a diagnosis
  token can never write.

**The provisioning command exists (dormant): `intake:hermes-operator`**
(`app/Modules/StarlinkIntake/Console/Commands/HermesOperatorCommand.php`, modelled
on `accounts:issue-excel-sync-token`). It is the ONE audited path for the flag
and the token, and nothing runs it automatically — running it in production is an
owner go-live step that mints a real token.

- Provision: `php artisan intake:hermes-operator <email> [--abilities=read|operate|read,operate] [--create-operator] [--ttl-hours=12]`. It refuses, writing nothing, unless the user exists, is enabled, is **not an admin**, and is a **non-interactive bearer** (no password, 2FA, linked chat or prior login — the same signals `IntakeIdentityVerifier::interactiveCredentials` reads, re-implemented inline here because this path also refuses a prior login and a wildcard token). It also refuses (`holds_other_identity`), as a **positive** check, any user that carries another intake identity (a Sender or Supervisor row), an account-scope grant, or a platform permission — a real person's account has at least one; a dedicated Hermes user has none — so a mistyped email cannot flag a human org-wide or dash its password. A target identity summary (email, name, role, created, operator row) prints before acting. For the operator row: `--create-operator` creates a dedicated **non-interactive SERVICE operator** with no Telegram chat — its `telegram_id` is the platform's existing chat-less placeholder `pending:<id>` (the same value an unlinked human operator carries), so `IntakeIdentityLinkGuard::chatOf()` reads it as "no chat" (reactivation is not blocked, the admin page shows "unlinked"), the `^\d{1,32}$` send gate never sends it a card, and the lifecycle gates on the flag + `is_active`. Without the flag an **active** operator row must already exist (the human «إدارة الاستقبال» path), and an inactive row is refused, never silently reactivated. It then sets `operates_all_classifications` (forceFill), rotates out any prior agent token, mints a token with only the requested abilities (never `*`) and a short TTL, and audits `intake.hermes.operator_created` (if created) + `intake.hermes.provisioned`. The plaintext prints once.
- `--revoke` leaves the operator row in place (active, chat-less, unflagged) after clearing the flag, revoking the agent tokens and releasing owned work. `intake:verify-identities` then lists that row as chat-unlinked — expected for a retired Hermes identity; re-provisioning re-flags it, or delete it deliberately through «إدارة الاستقبال».
- Kill switch: `php artisan intake:hermes-operator <email> --revoke` deletes the agent tokens, clears the flag, **and releases the operator's owned pending requests** via `RequestOwnershipReleaseService` (clearing the flag alone does not), audited `intake.hermes.deprovisioned`. A non-agent token is left alone.

**Still to build before go-live** (not yet): a `2fa.fresh:15`-gated admin path for
`hermes_autonomous_enabled`. The autonomy flag gates only the (unbuilt)
autonomous worker, not the write endpoints — the kill switch for agent writes is
`--revoke` above, or deactivating the operator row (see DECISIONS, "Hermes is an
org-wide operator"). Still, **do not provision Hermes in production** until the
owner authorises that specific step; the command existing does not enable
anything.

Note the command's `--revoke` releases **owned** work, but not a request Hermes
has already **escalated** to the supplier (which is still pending with an active
handoff) — see the escalation note below.

**Escalation-specific go-live notes** (the agent hands a request to the external
supplier):

- The agent surface takes `reason = payment_due` only — no free text ever leaves
  the agent to the supplier's Telegram group (DECISIONS, 2026-11-01). Revisit
  only with an explicit owner decision and a fixed template, never raw agent text.
- **The release/withdraw gap.** Deactivating the Hermes operator (the kill
  switch) calls `RequestOwnershipReleaseService`, which nulls the owner of its
  PENDING requests — but a request Hermes **escalated** is still pending with an
  active handoff, so releasing its owner leaves the handoff with no operator able
  to withdraw it (the agent withdraw and the web withdraw both require ownership).
  The supplier still resolves it with «✅»/«❌», so it is not stranded, but no
  operator can recall it. Before provisioning, decide the operator policy here:
  either withdraw Hermes's active handoffs as part of the kill switch, or accept
  that a flipped kill switch leaves the supplier to finish in-flight handoffs.
  This is a pre-existing property of release (a human operator hits it too), made
  visible by the agent's kill-switch story.

### First deploy only

- `cp .env.example .env`, fill it, `php artisan key:generate --force` (empty
  key only), `php artisan db:seed --force` (seeds the extension catalog).
- `chown -R www-data:www-data storage bootstrap/cache` and
  `chmod -R ug+rwX storage bootstrap/cache`; make sure `storage/app/private`
  exists (the repository does not create it).
- `php artisan platform:make-admin <email>`.
- Register the three webhooks by hand (the application never calls
  `setWebhook`), each with its own secret:

  | Bot | Webhook | Secret env key |
  |---|---|---|
  | mail codes | `/api/starlink/telegram/webhook` | `TELEGRAM_WEBHOOK_SECRET` |
  | intake | `/api/starlink-intake/telegram/webhook` | `STARLINK_INTAKE_WEBHOOK_SECRET` |
  | account lookup | `/api/telegram-account-lookup/webhook` | `TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_SECRET` |

- Run `php artisan intake:set-commands` whenever the intake command menu
  changes, and `php artisan starlink:set-telegram-commands` whenever the mail
  codes bot's menu (`/emails`, `/help`) changes — once after the deploy that
  introduced it. Each fails rather than reporting success when Telegram
  refuses the menu.
- Install the scheduler (§ 4) — exactly one runner — and confirm
  `php artisan production:verify-runtime --json` reports its heartbeat fresh
  before relying on any scheduled job (the daily due-date rollover and the
  hourly near-due stop reminders included).

## 3. Releasing the extensions

The **server deploys first**; then the extension is built from the same
commit and distributed. Bump `manifest.json`'s version on every shipped
change; never change the unified extension's `manifest.key`.

```bash
php artisan platform:build-extension-release --force                               # unified extension (extension/)
php artisan platform:build-extension-release --key=levant-supplier-billing --force # supplier only, sent directly
```

- The unified extension (catalog key `starlink-mail-helper`) is distributed
  through the Hub; employees sideload it and pair it from its options page.
- The supplier extension is sent to the supplier directly and is not listed
  in the Hub.
- `levant-ops-report` and `levant-report-helper` are disabled catalog rows,
  kept only for a rollback; they must never run beside the unified extension.
- `ExtensionSecretScanner` fails the build if a credential is found in the
  package. Packaging recipes live in `config/extensions_packaging.php`.
- A new extension that needs a new server contract is useless on an older
  server, and a server change the extension depends on must be live first:
  for example a 0.10.8 extension on a server without product `source`
  refuses every plan-change and Standby-reactivation write.

The Excel workbook's VBA pack is installed separately
([INSTALL.md](../../integrations/levent-excel-sync/INSTALL.md)); its sync token
is issued with `php artisan accounts:issue-excel-sync-token`.

## 4. Scheduler and queue

Cron, one runner only:

```
* * * * * cd /var/www/sl-helper && php artisan schedule:run >> /dev/null 2>&1
```

| Every | Task | Registered in |
|---|---|---|
| 5 min | `scheduler-heartbeat` (cache key `platform.scheduler.heartbeat`) | `routes/console.php` |
| 5 min | `intake:activation-recover`, `intake:conversion-approvals-recover`, `intake:supplier-handoffs-recover`, `intake:supplier-tasks-recover`, `intake:reactivation-payments-recover` (each `--limit=100`, no overlap) | `StarlinkIntake` service provider |
| hour | `platform:prune-pairing-codes`, `excel-lab:prune` | `routes/console.php` |
| hour | `accounts:cleanup-imports` | `Accounts` service provider |
| hour | `telegram-lookup:prune` | `TelegramAccountLookup` service provider |
| hour | `intake:prune-conversations` (also the intake bot's update-id claims) | `StarlinkIntake` service provider |
| hour, application time | `intake:stop-due-reminders --limit=100` (no overlap — the lock expires after 50 minutes — one server) | `StarlinkIntake` service provider |
| hour | `starlink:prune-telegram-updates` (the mail-code bot's update-id claims) | `StarlinkHelper` service provider |
| day, 00:10 application time | `accounts:refresh-current-due-dates` (no overlap, one server) | `Accounts` service provider |
| day | `model:prune --model=AccountBulkApplication` (no overlap, one server): applied bulk notes appends and plans older than two days — their preview tokens expire after one | `routes/console.php` |

- The five `*-recover` commands deliver durable Telegram obligations (approval
  cards, supplier cards). They only re-send; a message whose outcome is
  `uncertain` is never re-sent. Without the scheduler these messages are owed
  but never retried. The activation recovery's `operator-notices` type sends
  nothing since 2026-10-17: it retires the «الايميل مستخدم» notices once owed
  to Operators.
- `accounts:refresh-current-due-dates` moves every account's
  `payment_due_date` to its billing day in the current month. Daily rather
  than on the 1st, so a missed night repairs itself; a run with nothing to do
  writes nothing. Before relying on it — and on the reactivation payment rule
  that reads those dates — confirm the scheduler actually runs:
  `php artisan production:verify-runtime --json` must report the scheduler
  heartbeat fresh (it fails when the beat is older than 15 minutes), and
  `php artisan schedule:list` must show `10 0 * * *` for the command. Scheduling
  code is not proof: production once ran no scheduler at all. To repair or
  inspect by hand: `php artisan accounts:refresh-current-due-dates --dry-run`
  (counts only), then without `--dry-run`. Rows with a missing or unreadable
  `payment_date` are reported, not changed, and do not fail the run.
- `intake:stop-due-reminders` sends the near-due warnings of open stop and
  temporary stop requests (WORKFLOWS § 3): every repeat six hours after the
  last, a first warning the approval's own send did not deliver, and a retry
  after a failed or unreachable one; it also ends the reminders of requests
  that closed. The six hours are kept per reminder, so the hourly run only
  decides how soon an owed warning goes out. Without the scheduler only the
  first warning — sent with the request card when the request becomes
  Operator work — ever arrives. Verify it the same way:
  `production:verify-runtime --json` with a fresh heartbeat, and
  `schedule:list` showing `0 * * * *` for the command. By hand:
  `php artisan intake:stop-due-reminders --dry-run` (counts only), then
  without `--dry-run`.
- `ScheduledCommandsExistTest` fails if a schedule names a command that does
  not exist. `php artisan schedule:list` shows the live schedule.
- Jobs: `ApplySmartImportJob` (one try, 1800 s timeout) and
  `SendIntakeAnnouncementJob`.
- **Keep one worker until `retry_after` is raised.** Before more than one
  worker runs, `retry_after` must be greater than the longest timeout any job
  can run under: 1800 s today, `ApplySmartImportJob`'s own `$timeout`, which
  takes precedence over the worker's `--timeout=600` (every other job runs
  under the 600). `DB_QUEUE_RETRY_AFTER` defaults to 90 s, and the database
  queue hands a reserved job to another worker once `retry_after` passes — so
  a second worker would start a running import again. One worker waits for its
  own job and is safe. This is engineering and operations debt, not an owner
  decision: raise `DB_QUEUE_RETRY_AFTER` above the longest timeout (and keep it
  above any longer one added later) before adding a worker.

## 5. Rollout flags

Each flag fails closed. After changing one: `php artisan optimize:clear &&
php artisan config:cache`.

| Env key | Default | Effect |
|---|---|---|
| `PROVIDER_SYNC_MODE` | `off` | `shadow` plans without writing; `live` writes. Anything else is off |
| `PROVIDER_FIXED_PLAN_SYNC_MODE` | `off` | The fixed-plan READ binding (never a Starlink write). `shadow`: a clean live provider sync evaluates each line against the reviewed read signatures and says what it would bind, writing nothing. `live`: it re-binds the account's commercial plan + price version from a reviewed signature, audited. Either armed mode records the line's product and pool readings and stops the sync deriving the legacy 65 / 130 amount for EVERY account (off already stops it for price-linked ones). Needs `PROVIDER_SYNC_MODE=live`; anything else is off. Runbook: «Arming the fixed-plan binding» below |
| `PROVIDER_SYNC_ALERTS` | `false` | provider-sync alerts |
| `OPS_REPORT_FULL_TELEGRAM` | `true` | the extension's full Telegram report; switched off as the last step of the sync rollout |
| `STARLINK_INTAKE_ACTIVATION_WORKFLOW_ENABLED` | `false` | the activation-job workflow |
| `STARLINK_INTAKE_ENTITY_BOUND_ENABLED` | `false` | entity-bound intake. **Off refuses** every existing-account bot request, Sender web submissions and Supplier Tasks (`entity_bound_disabled`) — an intake outage, not a cheap rollback |
| `TELEGRAM_ACCOUNT_LOOKUP_ENABLED` | `false` | the lookup bot; while off its webhook answers 200 and does nothing (the usual reason it "looks dead") |
| `EXCEL_LAB_ENABLED` | `false` | mounts the ExcelLab module |
| `PLANS_AUTOMATED_PLAN_CHANGE_ENABLED` | `false` | **Master kill-switch over every automated «تغيير الباقة» provider write.** Checked at the top of the execution claim, above all the flags below: off, every claim is refused (`plan_change_automation_disabled`) and nothing is granted — legacy or dynamic, immediate or next-cycle, fixed plan or data block. INDEPENDENT of the catalog flag, so turning the catalog on to offer/file plans never, on its own, arms the automated write; keep this OFF until the extension write path is validated end to end. Requests are still filed, approved and completed BY HAND while it is off. Turning it off is a safe transition: a grant issued before the flip still records its real outcome through the result/sync path (that write already left), and no new or pending claim becomes a fresh write. **Handling claims that were granted before the flip (`php artisan intake:plan-change-pending`, read-only, lists every one that still holds a request):** the «تغيير الباقة» write goes from the employee's browser STRAIGHT to Starlink — LEVANT is not in its path — so the server cannot stop a write a browser has decided to send; it can only refuse the grant (before) and record the result (after). Two residual windows follow, both bounded and both closed by a READ, never by the clock: (a) **client stall** — a browser granted a claim while the switch was on, then stalled (sleep, slow network) and resumed. Extension 0.19.0 re-asks LEVANT for the switch immediately BEFORE the direct write and sends nothing (releasing the grant) if it is off or cannot be confirmed, so a resumed tab does not send a stale grant; and if that release is not confirmed it reports the request as still held, never "complete by hand", so nobody finishes it manually over a possibly-held execution. **Older, sideloaded extension copies (updated by hand) have no such re-check, but the server claim gate is version-agnostic: it refuses every claim while the switch is off regardless of extension version, so no old copy can START a new automated write — a grant an old copy already held before the flip is resolved like any other in-flight work, by the roster read below.** (b) **config propagation** — the flag is an env value loaded at php-fpm worker boot, so a request already in flight when you flip it finishes its claim under the value it booted with (identical for every PLANS_ flag); new requests pick up the flip after `config:cache` + fpm reload. **The lease passing is NOT proof a write did not happen:** a `claimed` row past its lease reads as `unresolved`, and a `scheduled` row is a next-cycle write already accepted at Starlink — in both a write MAY have landed. Such an execution is settled only by a READ — the claimant's result, or a live sync under its correlation that reads the line on the target. So: after flipping off, do not conclude "all writes stopped" from the clock; work the roster until every non-terminal holding row is resolved to `verified` or `refused` by a read. Rollback is flipping it off — no schema change. |
| `PLANS_DYNAMIC_CATALOG_ENABLED` | `false` | dynamic commercial-plan selection and execution. While off, the legacy two-plan model (`ProviderPlanValue` 65/130) stays the source of truth and new customer-facing selections do not read the catalog (existing stored snapshots remain readable); admin catalog preparation is allowed regardless. A separate read-only capture records product facts from the Extension's existing change-options read while this flag is off; it stores no provider price and enables no provider write. **It does NOT arm automated plan-change writes — those are gated by `PLANS_AUTOMATED_PLAN_CHANGE_ENABLED` above, which is independent and off by default — so the catalog can be enabled for New Activation/offer while every automated Starlink plan-change write stays refused.** Rollback is flipping it off — no destructive schema change. Seed the legacy plans into the catalog with `php artisan db:seed --class="App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder"` (idempotent; new seed rows use the confirmed separate USD currency, and existing price history is not reinterpreted; this owner-run bootstrap writes catalog rows directly and, by design, records no `audit_events` row — it is not an employee-reachable mutation) |
| `PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED` | `false` | Separate execution gate for next-cycle Plan Change. Leave OFF until an authorized non-production test validates the real provider's `schedule=true` acceptance and exact line/subscription read-back. Enabling the catalog alone does not enable scheduled writes. |
| `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` | `false` | Lets Plan Change offer and file data-block configurations, offer targets to a line on a data-block plan, and offer a Priority line the other configurations of its own plan as a next-cycle change of its monthly blocks (needs the catalog flag too). It never enables a provider write on its own: while `PLANS_DATA_BLOCK_WRITES_ENABLED` is off the claim refuses every data-block change (`configurable_execution_unproven`), so leave it OFF too until the writes are validated, or requests will be filed that nobody can execute. New Activation data-block configurations need only the catalog flag. |
| `PLANS_DATA_BLOCK_WRITES_ENABLED` | `false` | The two Priority provider writes (extension 0.17.0): a switch from a fixed plan to a data-block configuration, and a change of a Priority line's monthly blocks. Both payloads were read from Starlink's page code and have NEVER been sent. Requires the catalog and configurable flags; a next-cycle grant (every monthly change) also needs `PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED`. Turn on only for an owner-authorised real-provider validation; off, the claim refuses exactly as before. Rollback is flipping it off — granted executions keep their evidence. |
| `PLANS_DATA_BLOCK_WRITES_ACCOUNTS` | empty | The LEVANT account numbers the flag above reaches, comma separated. Empty reaches none — the flag alone never opens every account. Set it to the line the owner names for the validation, and empty it again after. |
| `TELEGRAM_MAINTENANCE_ENABLED`, `STARLINK_INTAKE_MAINTENANCE_ENABLED`, `TELEGRAM_ACCOUNT_LOOKUP_MAINTENANCE_ENABLED` | off | maintenance mode (§ 7) |

### New Activation plan visibility

With `PLANS_DYNAMIC_CATALOG_ENABLED` on, use the plan catalog page's
`visible_in_new_activation` setting to control which commercial plans appear
in new activation requests. Hiding a plan only removes it from new choices; it
does not disable the plan or change its visibility for plan changes, current
subscriptions, activation work, provider sync, or billing. Requests filed
before a plan is hidden retain their saved selection and can continue through
approval. A newly started request must choose from the currently visible
catalog, including when an older Telegram chooser is still open. With the
dynamic catalog gate off, the legacy fixed-package flow remains active and
this commercial-plan setting does not change those legacy choices.

Sequences:

- **Provider sync:** `off` → distribute the extension → `shadow` → `live` →
  `OPS_REPORT_FULL_TELEGRAM=false`, one step at a time.
- **Fixed-plan binding:** provision the read signatures → `shadow` → review
  `accounts:fixed-plan-binding-report` → `live`; then, separately and only
  after one authorised end-to-end validation, `PLANS_AUTOMATED_PLAN_CHANGE_ENABLED`.
  The steps and checks: «Arming the fixed-plan binding».
- **Activation workflow:** with the flag off run
  `intake:activation-diagnose --allow-disabled`,
  `intake:activation-integrity-check` and
  `intake:activation-rollout-check --minimum-available-per-bucket=1`; enable;
  then `intake:activation-diagnose` and
  `intake:activation-rollout-check --verification-mode --minimum-available-per-bucket=1`.
  Emergency stop is the flag back to `false` and a config re-cache — never a
  migration rollback.
- **Entity-bound intake:** `places:report-public-codes` →
  `places:backfill-public-codes` (dry run) → `--apply` →
  `places:verify-public-codes` and `entities:verify-public-codes` →
  `intake:report-request-attribution` → `intake:backfill-request-attribution`
  → `intake:verify-platform-identities`, `users:verify-assignments` and
  `intake:verify-entity-bound-readiness` (each exits 0) → set the flag →
  `production:verify-runtime` reports `feature_ready`. Readiness is a pre-enable
  audit; at runtime each request is judged for its own branch.

## 6. Health and verification

| Check | What it tells you |
|---|---|
| `curl -fsS https://<host>/healthz` | `{"name":…,"status":"ok"}` |
| `php artisan production:verify-runtime --json` | `deployment_ready` and `feature_ready`; fails when the scheduler heartbeat is older than 15 minutes. Writes and deletes one cache key and one probe file. Warns (never blocks) on a shell umask that hides new files from group and other, and on owner-only files under `bootstrap/cache`, `public/build` and `storage/framework/views` — run it from the release shell |
| `php artisan production:health --json` | counts only (stuck imports, orphan artifacts) |
| `php artisan telegram:bot-status --remote --json` | each bot's token, webhook and maintenance state; non-zero only when a bot can answer nobody |
| `sudo supervisorctl status sl-helper-queue` | the worker is running |
| `php artisan schedule:list` | the schedule is what § 4 says |

## 7. Telegram maintenance mode

A software switch per bot, independent of tokens and webhooks. While on, the
bot answers with an Arabic notice and does nothing else (`BotMaintenanceGuard`).

- A per-bot variable that is present at all — even empty, meaning off —
  overrides `TELEGRAM_MAINTENANCE_ENABLED`; `telegram:bot-status` prints which
  one decides.
- Only a linked platform user with the `admin` role, not disabled, matched by
  the sender's id (never the chat's), bypasses it. Intake identities never
  bypass.
- At most one notice per actor, per bot, per ten minutes; one audit row
  (`telegram.maintenance.blocked`) per notice actually sent.
- Server switch: edit `.env`, `config:cache`, reload `php8.4-fpm`.
- **Runtime switch for the Intake bot (2026-10-22).** «حالة البوت» on
  `/admin/intake/bot-settings` pauses and restarts it at once — an
  administrator with fresh 2FA, audited `telegram.maintenance.runtime_changed`
  (requested, runtime, server-enforced and effective state) — stored in
  `telegram_bot_runtime_settings` and read on every update, so no `.env` edit,
  cache clear or reload. Maintenance is on while EITHER switch says so: while
  the server imposes it the page shows the bot stopped, says why, and offers
  no restart.
  `telegram:bot-status` reports `maintenance_source: runtime` and
  `maintenance_runtime`. An unreadable settings table (before its migration)
  counts as not paused and is reported; the server switch still decides.

Operational alerts from the intake bot reach only bot admins who switched on
«استقبال تنبيهات التشغيل» at `/admin/intake/bot-settings`; by default nobody
receives them.

## 8. Recovery and maintenance commands

All commands below exist; run `php artisan help <command>` for options.

- **Durable deliveries:** `intake:activation-recover {--dry-run} {--limit=}
  {--job=} {--type=…}` (a no-op while the activation workflow is off, unless
  `--dry-run`), `intake:{conversion-approvals,supplier-handoffs,supplier-tasks,reactivation-payments}-recover
  {--dry-run} {--limit=}`.
- **Read-only checks:** `production:health`, `places:verify-public-codes`,
  `places:report-public-codes`, `entities:verify-public-codes`,
  `users:verify-assignments`, `intake:verify-identities`,
  `intake:verify-entity-bound-readiness`, `intake:verify-platform-identities`,
  `intake:verify-supervisor-attribution`, `intake:activation-integrity-check`,
  `intake:activation-rollout-check`, `intake:activation-diagnose`,
  `intake:diagnose-plan-change`,
  `accounts:identifier-census`, `accounts:activation-inventory-verify`,
  `accounts:billing-capacity`, `accounts:provider-plan-mismatches` (accounts
  the last clean sync read on another plan or other Priority blocks than
  LEVANT holds; for the owner's manual reconciliation),
  `accounts:inventory-export` and `accounts:inventory-drift` (below).
- **Dry run unless told to write (`--apply` / `--execute`):**
  `places:backfill-public-codes`, `entities:backfill-public-codes`,
  `intake:backfill-request-attribution`, `intake:backfill-platform-identities`,
  `accounts:cleanup-smart-import-storage` (deliberately not scheduled),
  `accounts:backfill-billing-accounts` (any problem refuses the whole apply),
  `provider-billing:repair-september-2026`.
- **Destructive, dry run by default — never on production without an explicit
  owner request:** `accounts:clean-reset`, `accounts:purge-operational-data`.
- **Access and credentials:** `platform:make-admin`,
  `platform:grant-explicit-permission`, `platform:invite-user`,
  `accounts:issue-excel-sync-token`, `accounts:assign-provider-billing-capturer`.
- **Provider billing historical repair** (one-off): `provider-billing:repair-export`
  → the console collector in `tools/provider-billing-repair/` → `provider-billing:repair`
  dry run → `--apply --actor=<id>` with the confirmation typed back. A payment
  is identified only when exactly one unclaimed `Captured` payment falls in the
  row's window; amounts never match anything.
- **Import rollback:** a Smart Import apply can be rolled back for
  `ACCOUNTS_IMPORT_ROLLBACK_DAYS` (30 by default); rows reserved or activated
  since are skipped. The rollback ROUTE still exists, but its web page was
  removed on 2026-08-01 (`75a0b466`) and nothing in the SPA calls it, so today
  a rollback means calling the endpoint directly. Rebuilding the page or
  retiring the route is an open owner decision.

Paste shell blocks as ASCII: right-to-left text in a pasted command reorders
and runs as fragments. Do not run `getWebhookInfo` with a bot token on a shared
terminal; the token stays in shell history.

### A Plan Change is done but missing from Data Entry

Inspect one exact request reference:

```bash
php artisan intake:diagnose-plan-change EXACT_REFERENCE --json
```

The command performs SELECTs only. It changes no task or settings, dispatches
no job, and contacts neither Telegram nor Starlink. It reports safe request,
execution and task fields, without customer payloads, tokens or raw provider
errors. Exit 0 means a Plan Change was diagnosed, not that its workflow is
healthy; exit 1 means the exact reference is missing or names another request
type. Soft-deleted requests can be inspected without restoring them.

| `classification` | What to investigate |
|---|---|
| `unverified_no_task` | The current request is not `done`, and no current-revision VERIFIED execution or Data Entry task is recorded. Inspect completion/reopening history and correlated provider evidence; the current status does not reconstruct an earlier completion. |
| `completed_follow_up_missing` | The request is `done` but has no task or current verified execution. Inspect the deployed version/migrations, exact account linkage and completion history; older completions are not automatically backfilled. |
| `verified_task_missing` | VERIFIED exists for the current revision but no task exists. Inspect `intake.plan_change.data_entry_unqueued`, account linkage, and the deployed version/migrations. |
| `task_notice_unconfirmed` | The task exists but has no complete stored Telegram acknowledgement. Check its status, the actual group/topic, destination settings, and `intake.data_entry.destination_unconfigured` / `intake.data_entry.delivery_failed`. |
| `notice_recorded` | A chat ID and message ID were recorded. Inspect that message and task status; an acknowledgement does not establish current Telegram visibility. |
| `task_without_verified_execution` | The task has neither valid manual evidence nor a linked VERIFIED execution for this request. Inspect its provenance/linkage before repair. |
| `task_execution_revision_mismatch` | The task belongs to an earlier command revision. Its notice remains historical evidence, not proof of the current request revision. |
| `task_completion_revision_mismatch` | The manual task's recorded command revision is missing or different. Inspect the immutable snapshot and conversion history. |

`verification.status` applies to `verification.command_revision`, the current
request revision; the execution list retains all attempts. A legitimate manual
task can therefore have `task.source=manual_completion` and
`verification.status=unverified`. The diagnostic projects only allow-listed
manual actor/time/revision fields, never the raw snapshot. Reads are separate
observations, so rerun if the request changes during diagnosis. The current
destination is the same `activation_group_chat_id` / `data_entry_group_topic_id`
used by Reactivation; it does not reconstruct an old send's topic.

A missing notice ID does **not** prove Telegram received nothing. The send may
have succeeded before its acknowledgement was saved. Do not blindly resend or
repeat the provider change. This notice is a synchronous after-commit callback,
not a queued job: restarting the worker or retrying `failed_jobs` does not
recover it. This command diagnoses the missing step; it performs no recovery.

### Inventory change tracking

For a multi-day inventory in which the worker (Hermes, a paired LEVANT user)
records, per account, when its scan finished and the operation ids of its own
provider syncs. Both commands only read: no database write, no audit row.

| When | Run |
|---|---|
| Batch start, before the first scan | `php artisan accounts:inventory-export --out=E0.json` (or `--accounts=<ledger or list>`) |
| Daily, and after the last scan | `php artisan accounts:inventory-drift --ledger=ledger.json --hermes-user=<id> --out=drift-<date>.json` |
| Batch end | `accounts:inventory-export --out=E1.json`, then the drift again with `--begin-export=E0.json --end-export=E1.json` |

The ledger is `{batch, hermes_user_id?, accounts: [{account_number,
scanned_at, sync_operation_ids: [uuid…]}]}`. `scanned_at` must carry an offset;
a malformed entry, a duplicated account, a worker user LEVANT does not hold or
one that disagrees with `--hermes-user` refuses the whole run. Give the
worker's user id: without it only the ledger's operation ids attribute
anything — the sync run itself, and the records that sync wrote that name its
id (its `provider_sync.synced` row, plan binding, plan-identity reads and plan
period) or that the account's lock ties to it (its status transition). Another
write by the same LEVANT user in the same seconds — a web edit, a billing
commit, a bulk edit — stays that user's. A listed operation id that somebody
else performed stays theirs, with the anomaly
`ledger_operation_id_under_another_actor`.

Each account is `unchanged_after_scan`, `hermes_only`, `changed_after_scan`
(every change with time, path, action, actor and `is_hermes`) or
`unattributed`; `not_found` is a number LEVANT never held. `certain` is false,
with `uncertain_because`, while a global event followed the scan
(`global_event_after_scan`) or a field's end value is not proven
(`field_value_unproven`, below). Traced per account, from the scan's own
second: audit rows naming it (`account_id`, `starlink_account_id`,
`account_ids`, the `starlink_account` target), provider-sync runs, Starlink
operation events, committed billing reservations, plan-history periods and the
Smart Import journal with its rollbacks. An `updated_at` after the scan that no
row-writing trace lies within `--tolerance` seconds of (60) is `unattributed`,
with `updated_by_user_id` as a hint.

**The export field diff.** With both exports, every column that differs is
listed with what is known about its END value, from the traces between the two
exports only — a trace after the end export explains nothing in it. A trace
says a path *may* have written a column; that is not proof the value standing
at the end is its. Only a record that kept the value it wrote proves that: a
status transition, a provider sync's plan binding and its plan period, a plan
edit from the account page, a billing commit, and a location, notes or
availability edit. A provider sync's run and audit row name the columns it
changed and never the values, and neither do most other writers. So:

| Field class | Meaning |
|---|---|
| `hermes_sync` / `changed_before_scan` | the latest write recorded this exact value, and the value it replaced was the one before it |
| `hermes_sync_unproven` / `changed_before_scan_unproven` | that write may have left it, but recorded no value (`reason`: `no_recorded_value`, `same_second_writes`, `value_chain_broken`); the account is `certain: false` |
| `changed_after_scan` | somebody other than the worker wrote it after the scan (the account is already reported changed) |
| `unattributed` | nothing between the exports could have written it, or the latest write recorded another value (`value_differs_from_last_write`) |

Expect `hermes_sync_unproven` on most accounts whose scan sync corrected an
identifier, name, date, billing day or price: those writes record no value.
The status and the plan and price a sync binds are recorded, so they are
proven, and an account where only they moved stays certain. Check an unproven
field against the ledger or Starlink before relying on it.

Compared: identity (number, `acc_number`, name, type, device type, kit,
serial, UT), service status, availability, ownership, notes, due date,
billing day, billing mailbox, alias, price, financial status, Ameen code, the
plan, price and quote, the legacy package, the hierarchy ids and pending
names, the activation pool's allocation and inventory status, and `is_active`.

The gaps, named in every report:

- **Global events** write accounts without naming them and are listed with
  their counts: the due-date rollover and the billing backfill (neither moves
  `updated_at`), Excel sync, pending-classification mapping, master-data
  pending resolution and `operational_data.purged`. Smart Import and its
  rollback are listed too, resolved per account through the journal; a batch
  whose journal was pruned is not.
- **No trace at all:** `accounts:clean-reset`, migrations, direct SQL. Only the
  export diff sees them: `unattributed`, or `*_unproven` on a column a traced
  write also touched without recording its value.
- A Starlink operation is a change to the line and names no LEVANT field.

**Never detected**, by either the traces or the exports:

- a change undone before the end export (the exports agree);
- a change to a column the export does not carry: provenance, `row_color`,
  the pending hierarchy hashes, the reservation and activation stamps,
  `allocation_order`, `intake_party_id`, the legacy entity and place text;
- a change on the Starlink line that nobody re-read into LEVANT.

The export carries prices and notes: it is created 0600 and never over an
existing file, and its digest and version (2) are checked when the drift reads
it — a version-1 export holds fewer columns and is refused. The drift report
withholds the values of `billing_account`, `financial_value_amount`,
`financial_status`, `ameen_code` and `notes`; its table prints field names
only.

## 9. Backup and restore

1. Put the database credentials in a `chmod 600` `--defaults-extra-file`,
   never on the command line.
2. `( umask 077 && mysqldump --defaults-extra-file=… --single-transaction --quick
   --no-tablespaces --routines --events --triggers "$DB" > dump.sql )` — without
   `--databases`, so a restore cannot write into the production schema. The
   parentheses are a subshell: the private umask ends with it. A bare
   `umask 077` in the deploy shell outlives the backup and makes the next
   release's caches and build unreadable to `www-data` (§ 2, 2026-11).
3. Check the dump is real: its last line starts `-- Dump completed`, it has
   `CREATE TABLE` and `INSERT INTO` lines, and its checksum is recorded.
4. Rehearse by restoring into a separate database, comparing per-table counts,
   then dropping it. A rehearsal environment uses its own database and storage,
   `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=null`, blank
   bot tokens, maintenance on, and no worker or scheduler; confirm with
   `php artisan db:show` before migrating.

A database dump does **not** contain `.env` (above all `APP_KEY`, without which
encrypted values are unreadable) or the private files under
`storage/app/private/` — import uploads (needed for rollback), provider invoice
evidence and issued classification invoices, none of which can be regenerated.
Back them up separately. Suggested cadence: a daily dump kept 14 days, and a
restore rehearsal monthly and before any irreversible migration or backfill.

## 10. Irreversible acts

- A Distribution Place or Entity public code, once communicated, is permanent;
  a restore followed by a re-backfill issues different codes.
- The classification consolidation has no inverse; `intake_parties` survives
  read-only until the contract release.
- Rolling back a Smart Import apply does not remove hierarchy the apply
  created.
- Widening a scope, billing isolation or the lookup bot's fields is a
  disclosure, not a neutral revert.

## 11. Open operational items

Things the repository cannot settle; check on the host or with the owner.

- Confirm the scheduler is installed and the heartbeat is fresh; the durable
  deliveries, the daily `payment_due_date` rollover and the near-due stop
  reminders depend on it.
- Confirm routine backups exist and a restore has been rehearsed.
- Raise the php-fpm upload limits if Smart Import files above 2 MB are
  expected.
- Record the production values of `STARLINK_INTAKE_ENTITY_BOUND_ENABLED`,
  `PROVIDER_SYNC_MODE` and `TELEGRAM_ACCOUNT_LOOKUP_ENABLED`.
- Revoke, in BotFather, the two Telegram bot tokens that once shipped inside
  the retired `levant-ops-report` and `levant-report-helper` extensions. The
  code no longer contains them, but they remain in git history and on every
  machine that installed those packages until revoked. The relay now uses the
  server-side `OPS_REPORT_TELEGRAM_BOT_TOKEN`.
- There is no CI pipeline; the test suites run locally before merge.
- **Queue `retry_after`** (engineering debt): `DB_QUEUE_RETRY_AFTER` must be
  raised above the longest job timeout before a second worker is added — § 4.
- **PHP `ext-imap`** (engineering debt): production depends on it — § 1.
  Confirm `php -m | grep imap` on the host after any PHP upgrade.
- **Before deploying the Operator chat binding:** run the read-only census in
  § 2 *Deploy gate: the Operator chat binding* on production and repair every
  row it returns by hand. Nothing repairs these automatically.

### Dynamic commercial execution schema and rollout boundary (PR #89)

Before any future owner-authorized rollout, the server needs both additive
migrations `Accounts/2026_10_29_000005_create_account_provider_plan_readings`
and `StarlinkIntake/2026_10_29_000005_add_commercial_plan_execution_identity`,
plus the earlier catalog/classification migrations. Extension 0.15.0 understands
commercial IDs, fresh eligibility and pinned line/reference evidence. An older
extension cannot execute the ID variant; update server/schema before clients.
No production migration, flag enablement or provider write is part of this PR.

**Every** plan-change claim now names the line and subscription reference
(`service_line_id`, `subscription_reference_id`) — the legacy 100 GB ↔
Unlimited claim too — and extensions before 0.15.0 never send them. From the
moment this server is deployed, a 0.14.x extension's «تغيير الباقة» is refused
`422 validation_error` and nothing is granted (it fails closed; no write is
sent). Load the new extension build on every employee's browser right after
the server, and expect plan changes to be unavailable for anyone who has not
reloaded it.

Keep both flags OFF in production. The catalog flag controls new dynamic
selection/execution; the scheduled-write gate is independently OFF even while
administrators configure next-cycle offers. Such requests receive no guarded
scheduled execution until the separate rollout gate is authorized; manual
closure and its pricing limitations are described in [WORKFLOWS](WORKFLOWS.md).
Provider eligibility is fresh evidence
from the employee's authenticated extension read, not an independent server
Starlink session. A non-production provider test must establish actual
`schedule=true` behavior, scheduled pending read-back on the exact line and
subscription, and eventual target activation. Local fixtures prove logic only.

Draft-era requests with a legacy pair plus `commercial_selection` must be
resubmitted and approved with commercial IDs when the catalog flag is enabled.
True legacy requests without a selection keep their existing behavior. A dynamic
execution retains its active hold on an uncertain result, even if a flag is later
turned OFF; rollback never frees it for another write. Application rollback keeps
the additive schema: migration `down()` deliberately refuses while any dynamic
execution exists, preserving immutable provider-write evidence. The provider-plan
reading table contains no selling price or supplier financial data.

Two more additive migrations ride with this PR. `Accounts/2026_10_29_000006`
widens MySQL's `starlink_accounts_package_chk` to accept `commercial`; without
it every commercial New Activation fails at activation success on MySQL (SQLite
has no such CHECK). Its `down()` refuses while any account carries that
package. `Accounts/2026_10_29_000007` adds the nullable
`provider_billing_invoice_batch_items.is_free` that a regeneration reads to
keep an issued row in its issued free bucket; it is written on new items only,
and nothing is backfilled.

### Data-block plans schema (stacked on PR #89)

Seven additive migrations, all run after PR #89's: `Accounts/2026_10_30_000001`
… `000006` (plan kind and block fields, block rules, configurations, block
prices, fixed configuration prices, and `commercial_price_quotes` with
`commercial_price_quote_id` on `starlink_accounts` and invoice items) and
`StarlinkIntake/2026_10_30_000007` (`commercial_price_quote_id` on activation
jobs; numbered after the quotes table on purpose — migrations run in file-name
order across modules). A data-block activation writes the `commercial` package
onto the account like a fixed plan does, so it needs PR #89's
`Accounts/2026_10_29_000006` (the MySQL package CHECK) too. No extension change:
extension 0.15.0 keeps refusing every data-block option. Nothing is backfilled;
existing plans become `configuration_kind = fixed` by the column default and
behave exactly as before.

`PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` stays OFF (table above). New
Activation data-block configurations are reachable as soon as the catalog flag
is on and an administrator publishes one, so only publish one whose price and
limits are final.

**Rollback.** Every `down()` of `000001`–`000007` refuses while any
`data_blocks` plan exists, and `000006` also while any quote exists; the first
one rolled back stops the rollback before anything is dropped, so the schema is
never left half-way. Keep the additive schema on an application rollback. An
application rolled back to code without data-block support would offer an
ACTIVE data-block plan at its base price as the whole product: before such a
rollback, disable every data-block plan in `/admin/plans` (a disabled plan is
offered nowhere).

### Priority identity reading (stacked on the data-block plans)

A block product attaches to a plan only when its Priority family is known
from a real read (`ProviderDataBlockProducts`, eight CY ids from M2049). The
Starlink rename on 2026-12-01, a GR catalogue or any other unseen id cannot
be configured until a read shows it and the ids are added to that list in
code — by design, never inferred from the id's words.

One additive migration, `Accounts/2026_10_31_000001`
(`account_provider_data_pool_readings`: the latest clean live read of a
Priority line's data pool). Evidence only — nothing derives money from it — so
its `down()` simply drops it; a later sync reads it again. Recording needs
`PLANS_DYNAMIC_CATALOG_ENABLED`, like the plan readings beside it.

Extension 0.16.0 reads a line's pool when its subscription names one and sends
it as an additive `data_pool` section (a failed read inside the section, never
in `read_errors`). An older LEVANT validates neither the section nor its keys
and ignores them, so the release order is free; LEVANT before the extension is
still the habit. The supplier-billing extension is untouched.

Release note for Hermes: its capture validation pins the extension versions it
accepts; add 0.16.0 (and 0.15.0) there before employees load the new build.

### Priority writes (stacked on the identity reading)

One additive migration, `StarlinkIntake/2026_10_31_000002`: `execution_kind`,
`target_blocks`, `commercial_price_quote_id` (restrict on delete) and
`data_pool_id` on `intake_plan_change_executions`. On MySQL it rewrites
`intake_plan_exec_package_chk` so equal plans are admitted only for
`data_block_recurring` (a monthly change keeps its plan), and adds
`intake_plan_exec_kind_chk`. Existing rows have a NULL kind and stay what they
were. `down()` refuses while any data-block execution exists — they are write
evidence — and otherwise restores the older CHECK
(`MySqlDataBlockExecutionCheckTest` runs it both ways).

Extension 0.17.0 carries the two writes, refused by LEVANT while
`PLANS_DATA_BLOCK_WRITES_ENABLED` is off. Off, LEVANT names no data-block
request to it, and it refuses such a request as 0.16.0 does (it reads a
Priority line's pool once more), so the release order is free. Hermes's
version gate needs 0.17.0 added before the build is loaded. A validation
needs, in order: the owner's explicit authorisation naming the line; that
account number in `PLANS_DATA_BLOCK_WRITES_ACCOUNTS` and the flags on, for that
environment only; one write; LEVANT verifies it only from a sync reading this
cycle's blocks, so compare that read with the captured shape; the flags off
and the list empty again; and the observed answer recorded in DECISIONS.

## Fixed-plan read-signature rollout (0.20.0)

This release does not enable automatic binding and seeds no mappings.
`PROVIDER_FIXED_PLAN_SYNC_MODE=off` is the default and unknown values fail closed.
Deploy backend and migration before distributing extension 0.20.0; older
extension evidence cannot trigger a fixed binding. No new extension permission
or pinned-key change is involved.

Before activation, review exact raw provider signature rows and the intended
commercial plan + immutable price version, currency, reviewer and validity
window. `provider_fixed_plan_read_maps` is a separate internal reviewed catalog,
not an extension input or provider-write allowlist. There is no UI/API for
approving these rows; the explicitly authorized reviewed operator action is
`accounts:provision-fixed-plan-read-maps` (below). Do not infer a missing SKU,
count, byte unit or price from a name, total GB or selling amount. Zero
reservations are explicit no allocation.

### Provisioning the read signatures

`FixedPlanReadSignatureManifest` (code, reviewed in its pull request) lists
every signature the Hermes inventory saw and the plan KEY it is: 30 Roam
Unlimited ids → `legacy-unlimited`, 6 Roam 100 GB ids → `legacy-100gb`, and the
four Priority configurations read (Local 50 GB × 1 → `localpriority50`, 50 GB ×
2 → `localpriority100`, 500 GB × 1 → `localpriority500`, Global 50 GB × 1 →
`globalpriority50`) — plus the fifteen catalogue sizes Starlink's blocks force
(Local 150–450 GB, Global 100–450 GB as n × 50 GB; `evidence:
forced_by_block_sizes`, 0 lines seen), and seventeen exact n × 500 GB
configurations for published Local/Global tiers 500 GB–4.5 TB
(`owner_approved_configuration`, 0 lines seen; Local 500 GB keeps its seen
provenance). The owner approved this operating policy on 2026-11-11. It is
not a claim that 10 × 50 GB is impossible: the editor accepts entry with a
cost warning, and screenshots do not prove submission. Only the pure-500
signature is newly approved; mixed/small-block alternatives remain review.
No 550 GB or other unpublished tier is invented. It names no price: each row binds its
plan's ONE current USD monthly version, read at run time, and a plan key that
is not in the catalogue, not active or not that allowance is reported, never
written. Roam 300 GB, Roam 50 GB (no LEVANT plan), the two «Roam Mini» ids
described as Unlimited (tier unconfirmed) and Standby are listed as not
provisioned, and every size of 500 GB and up that several block combinations
reach has its OTHER signatures printed «For review, not provisioned» —
72 rows in all. The review list is deliberately not empty. No runtime count
limit, provider write or rollout flag changes. Re-run the dry run and approve
its digest before any production read-map application; this code alone does
not provision maps or update account prices.

```bash
php artisan accounts:provision-fixed-plan-read-maps                 # dry run: every row, its plan, price, sell, supplier, state
php artisan accounts:provision-fixed-plan-read-maps --json          # the same, machine-readable, with the digest
php artisan accounts:provision-fixed-plan-read-maps --apply \
    --expected-digest=<digest from the dry run> --reviewer=<user id holding starlink-plans.manage>
```

Review before applying: every `ready` row's plan and price is the one you mean
to bill a re-bound account at, and every other state is understood —
`plan_missing`, `plan_shape_mismatch`, `plan_not_active`, `price_unresolved`
(no current USD monthly version), `existing_conflict` (a row for that
signature points elsewhere: never overwritten), `existing_inactive` (disabled,
reviewed in the future or outside its window: never re-enabled). A
`supplier_baseline_missing` row binds, but the month invoice refuses its
accounts until the baseline is set. A warning names a price version already
scheduled to close.

Apply writes `ready` rows — `enabled`, reviewed by the named user, valid from
that moment (reads observed earlier never bind) — and re-points
`existing_price_superseded` rows. **A row is tied to one price version**: when
a plan's price is revised, the old version closes and every line that plan's
rows name is held (`approved_price_invalid`) until this command is run again,
reviewed and applied, which moves those rows to the new current version.
Accounts already bound keep their frozen price either way. Run it after every
price revision of a mapped plan.

Every write is audited as `plan.fixed_read_map_provisioned` with the reviewer
as actor and the previous price version when re-pointed; a lost audit row
rolls the run back. `--reviewer` is recorded, not authenticated (an artisan run
has no session): the OS account and host that ran it are recorded beside it, so
name only the person who actually reviewed the dry run. A changed catalogue
since the dry run refuses the whole apply (`read_map_review_changed`); run the
dry run again. A second run is a no-op.

Rows change nothing while `PROVIDER_FIXED_PLAN_SYNC_MODE=off` except the
panel's fixed-plan comparison for linked accounts, which starts reading
`matched` / `different` instead of `unmatched`. To withdraw a row, set
`enabled = false` deliberately (the line then holds as `mapping_not_active`);
the command never deletes or re-enables one, and never adds a second row for
its signature — two rows are ambiguous to the resolver.

Start with fixed mode `shadow`; inspect proposed matches and held reasons on
fresh snapshots. Ordinary provider sync's own mode still applies. Activate
`live` only after owner approval of exact mappings, price versions and future
invoice implications. Turn the fixed mode off to stop additional commercial
bindings; rollback does not reverse bindings already applied. Audit records
retain the exact prior and applied pair, read digest and operation ID. No
historical invoice is regenerated or rewritten by this feature.

### Arming the fixed-plan binding (owner runbook, 2026-11-10)

Every step is the owner's, in production, one at a time. Nothing here is a
Starlink write until step 5.

**0. Preconditions.** Deployed: the linked-money gate (#118), provisioning
(#119) and the binding report. `PROVIDER_SYNC_MODE=live` (the
binding runs only inside a clean live provider sync). Every syncing browser
(employees and Hermes) on extension ≥ 0.20.0 — older evidence never binds.
After each `.env` change: `php artisan optimize:clear && php artisan
config:cache && php artisan queue:restart`, then reload php-fpm.

**1. Provision.** `php artisan accounts:provision-fixed-plan-read-maps`,
review, apply with `--expected-digest` and `--reviewer` (above). Check: a
second dry run reads `existing_same` for every row.

**2. Shadow.** `PROVIDER_FIXED_PLAN_SYNC_MODE=shadow`. From now a clean live
sync records each line's product/pool reading, answers `fixed_plan_binding:
shadow` where live would bind, and binds nothing. It also stops deriving the
legacy amount on unlinked accounts (the month invoice never bills that amount;
it refuses an unlinked account). Let ordinary syncs run — or a Hermes pass on a
sample of lines.

**3. Review.** `php artisan accounts:fixed-plan-binding-report` (read-only;
`--json` for every account):
- `would_rebind` / `would_bind_unlinked` with the from → to plan and what each
  bills — the money effect of `live`. M2903 should read `legacy-100gb` (65) →
  `legacy-unlimited` (130). A transition you do not want: correct that account
  by hand first, or set its signature's row `enabled = false`.
- `unmatched_signature` lists configurations no reviewed row names (with a
  count and an example account): extend the manifest in a reviewed PR, never
  guess.
- `pending_next_cycle` and `current_cycle_change_needs_review` are Priority
  lines mid-change (`pending_plan_key` names what the reserved blocks would
  bind). The first binds by itself on the first sync after the new cycle
  renews the reservation — never before. The second — one-off blocks bought
  beside a new reservation, as an «add to current cycle» leaves it — binds the
  new plan and price NOW when the employee's recorded operation proves the
  upgrade (owner, 2026-11-11; extension 0.21.0 records it, and such a line is
  not listed here at all); without that operation it stays here for a person
  to correct by hand, or binds after the next cycle renews it.
- `mapping_held` means a row the binding cannot use now — after a price
  revision, re-run step 1. `configuration_owned` (a quote or a non-fixed plan)
  and `binding_invalid` (a frozen price that is not its plan's) are accounts
  the binding will hold whatever the read says: correct them by hand.
- `last_binding` per account is the sync's own answer, including the gates
  this report cannot replay (freshness, an activation or a request holding
  the line, a manual edit after the read).

**4. Live** — before the 20th inventory, so its syncs re-link the estate.
`PROVIDER_FIXED_PLAN_SYNC_MODE=live`. Check: `audit_events` gains
`account.fixed_plan_bound_from_provider_read` rows; the report's
`already_bound` grows as lines are re-read; spot-check M2903 on the website.
Rollback: `off` stops further bindings; applied ones stay, each audit row
holding the exact previous plan/price pair for a deliberate manual revert.

**4b. Extension 0.21.1 — after the server.** This patch preserves explicit
no-pool evidence through the worker; the paired server fix accepts ordinary
reviewed subscriptions even when `consumeFromPool` is true with no pool IDs.
Do not skip either side. The Hermes allowlist update below is a deployment
prerequisite before inventory, not performed by this code change.
Deploy the server with this
release first (the events endpoint must accept `data_block_change` and its
details before any browser sends one; an older server refuses them with 422
and the outbox drops the event). Then build and hand out 0.21.1 to employees
and to Hermes. From then
a Priority line's blocks changed on Starlink's own editor are recorded and the
line is synced by itself once Starlink shows the change; a proven «add to
current cycle» binds its new plan in that sync. Check: the operations log
(«سجل عمليات Starlink») shows «تعديل حزم البيانات» rows with their target, and
`audit_events` rows carry `verification:
reviewed_read_signature+current_cycle_operation`. 0.21.1 sends no Starlink
write of its own; the two write flags below stay off.

- **Build** from the merged commit, after the test suite (it deletes built
  ZIPs): `php artisan platform:build-extension-release --force`. The ZIP holds
  44 files; its `manifest.json` reads `0.21.1` and keeps the pinned `key`; the
  secret scan passed or the build failed.
- **Employees:** the Hub serves the new ZIP; each unzips it over their folder
  and presses Reload on `chrome://extensions`. The card must read **0.21.1**.
- **Hermes — the version gate first.** Its recorder accepts an inventory
  report only from an extension version in `SUPPORTED_EXTENSION_VERSIONS`
  (`capture-validation.mjs`, one copy per workspace) and its end-to-end check
  asserts the loaded version is listed. On 2026-11-11 every workspace's list
  ended at `0.18.0` — not even the `0.20.1` it loads today — so a new batch
  refuses every report (`inventory_report_unsupported_extension`). In the
  workspace the 20 Nov inventory runs from, add `'0.20.1'` (the build it can
  roll back to) and `'0.21.1'`, preserving any already supported versions. Nothing else Hermes reads changed: the report
  is still version 1 and `ops/inventory-report.js` and `ops/ops.css` (the
  sync toast's colours `#1a7f37` / `#b32424` it classifies by) are byte for
  byte as in 0.18.0.
- **Hermes — the build.** With no batch running (no write under
  `levant-inventory-handover` in the last minutes), back up
  `/home/hermes-ops/LevantOPS` to `LevantOPS.bak-<UTC>`, replace its contents
  with the ZIP's, and check its `manifest.json` reads 0.21.1 with the pinned
  key. The worker copies that folder fresh on every launch: no reload.
- **Verify what is loaded**, not what was copied: the first account of the
  run records its report's `extension_version` (`0.21.1`), and a sync it ran
  writes `extension_version` into the binding's audit row. The inventory
  presses the same «مزامنة LEVANT» as an employee, so its lines are bound by
  the same rules (`ProviderFixedPlanResolver` on `/provider-sync`).
- **What employees are told** (0.21.0): the follow-up read after an
  operation runs only while a Starlink tab is open — it stops when every
  Starlink page closes and resumes when one opens within two hours. A change
  reserved for the next cycle is not applied at that date by itself: nothing
  re-reads a line at its renewal, so a sync after the date (or the next
  inventory) is what moves its plan.

**5. Automated «تغيير الباقة» (separate decision).** Binding needs no write
trust; a provider WRITE does. A 100 GB ↔ Unlimited change can be claimed only
on a line whose current and target ids are both in `KNOWN_PRODUCT_IDS` — the
five `cy-` / `gr-` ids today. Widening that list to the inventory's Roam ids is
its own pull request and its own approval: it takes effect on deploy for the
Standby reactivation. Turning `PLANS_AUTOMATED_PLAN_CHANGE_ENABLED=true` arms
the automated write (the kill-switch row in § 5 holds the in-flight and
rollback rules). First validate ONE authorised request on one named account
end to end; then enable.

### Extension 0.21.2: URL-less account pages

Build/distribute 0.21.2 after the PR125 backend. Reload the unpacked extension and refresh existing provider tabs. Add 0.21.2 to Hermes `SUPPORTED_EXTENSION_VERSIONS` before inventory, through its separate reviewed rollout (not performed by this change). The collector can corroborate a URL-less selected line only with a unique matching authenticated account document. A conflicting URL, ambiguous contact response or missing identity remains held; never clear the identity guard manually. No migration, provider write, price mutation or flag change is part of this release.

### Extension 0.23.1: «تنفيذ الكل» evidence (no server change)

Client only: «تنفيذ الكل» leaves its per-step outcome in a hidden node and
names the billing-conflict dialog (extension/README). It needs the 0.23.0
server, as 0.23.0 does, and changes no request. One behaviour changes: a
billing commit an earlier run left pending, recovered on this press, no longer
counts as THIS account's billing, so no report is sent for it and the employee
is asked to press again. Distribute it after 0.23.0's
server deploy. Hermes reads that node to run «تنفيذ الكل», so its runner
accepts 0.23.1 (`SUPPORTED_EXTENSION_VERSIONS`) only through its own reviewed
rollout.

### Extension 0.23.0: billing contact roles and the billing day (no migration)

PHP, SPA and extension; no migration and no flag. Deploy the server first, as
usual, THEN distribute 0.23.0. The server alone adds the sync warning
`billing_mailbox_wrong_day` and its case (`kind` `wrong_day`) for EVERY
extension; 0.22.x and older show no sentence for it (an unknown warning is
dropped) but «متزامن» already reads «يحتاج مراجعة». The new operation
`billing_contact_access` is accepted only by the new server — an older server
refuses it as `validation_error` and the outbox keeps it — so the order is
server, then extension.

0.23.0 checks the billing contact's roles on every billing action and adds
what is missing with the shape captured on M1864 — but only on a contact whose
`customRoles` is empty; one holding a custom role is refused by name
(`custom_roles_unverified`) and needs a person in Starlink. A `billing_mailbox_mismatch` case already open whose Starlink mailbox is
another day's gets a SECOND case of kind `wrong_day` on the next sync (its key
carries the day); review the older one with it. Hermes: add 0.23.0 to
`SUPPORTED_EXTENSION_VERSIONS` through its own
reviewed rollout before an inventory runs on it; the runner's sync-only path is
unaffected, «تنفيذ الكل» is not yet a runner verb.

### Extension 0.22.0 / 0.22.1: a suspension is kept as status (no migration)

PHP, SPA and extension only; no migration and no flag. Deploy the server as
usual (pull, locked dependencies, SPA build, caches, `queue:restart`, FPM
reload, rebuild the extension release), THEN distribute 0.22.1. The server
change reaches EVERY extension at once: from the deploy on, a line Starlink
suspended without being paused is never written «إيقاف مؤقت», whichever
version syncs it — a billing hold only where the extension read Starlink's
category (0.22.0 and later), any other suspension as unconfirmed
(`provider_suspension_unconfirmed`). An older extension shows
«تعذّرت قراءة حالة الخدمة — لم تُعدَّل الحالة.» for it — the one sentence it
can word; 0.22.1 shows «Starlink أوقف الخدمة لسبب لم يتأكد منه LEVANT…»
instead. 0.22.0 alone (without 0.22.1) shows the same fallback. An older server
ignores the `suspensions` section, so the order only decides when the new
behaviour starts. A return after either suspension creates no supplier payment
(`reason: billing_suspension` / `suspension_unconfirmed`); a pause or an ended
line read afterwards does, as before. Hermes: add 0.22.0 and 0.22.1 to its
`SUPPORTED_EXTENSION_VERSIONS` through its own reviewed rollout before an
inventory runs on them.

**History is not changed, so review it** (owner, 2026-11-15). Nothing is
backfilled, no event is rewritten, no payment is created or withdrawn. Stops
recorded before 0.22.0 say nothing of what was read, so an account written
«إيقاف مؤقت» by a past Starlink suspension still owes on its return exactly as
before — when the first sync after the deploy already reads it back in
service, or when only an older extension ever syncs it while it is still
suspended (it records the suspension too, from the deploy on; a return it
then reads owes nothing). Right after the deploy, and again a few days later,
run the read-only

    php artisan intake:suspension-stop-review          # --json, --all

which lists, by account number, (a) `return_at_risk` — LEVANT holds
«إيقاف مؤقت» on a stop nothing proves somebody made (not read paused or ended,
and no pause LEVANT recorded that had taken effect by then — immediate, or
scheduled for then or earlier — and was not cancelled before it) and no
suspension has been read since; and (b) `payment_on_unproven_stop` — a
reactivation payment already resting on such a stop, open or completed. Each
row says how the stop was kept (`read_as`, `stop_cause`), which extension read
it (`read_by`), every operation LEVANT recorded on the line before it
(`levant_operations`: an unclassified `subscription_update` — a plan change as
easily as a stop — `service_pause:scheduled_later`,
`service_pause:schedule_unknown`, `service_pause_cancelled`), the last
extension that synced the account and whether any extension that reads
Starlink's categories has (`reads_categories`). A listed account is
uncertain, never "wrongly charged".

What to do with a row is the team's decision, not the command's. For (a), look
at the account in Starlink: a line still suspended there (a bill, an identity
check) is a suspension, and a sync with 0.22.1 now records it — the row then
reads `suspension_read`, and its return owes nothing; a line really paused or
ended needs nothing. For (b), decide whether that return was Starlink lifting
its own suspension — whether the supplier owes anything for it is the billing
policy nobody has decided (DECISIONS); the command changes no card.

Its limits: «unproven» is a question, not a finding — a stop an employee made
on Starlink's site with no extension watching is unproven too, and a stop
behind a LEVANT pause reads as made even if Starlink suspended the line after
it. An account held «إيقاف مؤقت» with no stop ever read (LEVANT's own record:
a stop request marked done, the workbook) is not listed — the payment rule
accepts that record as the stop, as it always has. Order is the events'
`occurred_at`; an account no sync ever read stopped has no row. It SELECTs
only: no status, event, payment or audit row is written.

### Extension 0.21.6: reviewed current-cycle recovery (maintenance required)

This release adds `provider_upgrade_review_states` and `provider_upgrade_reviews`
through `app/Modules/Accounts/Database/migrations/2026_11_12_000001_create_provider_upgrade_reviews.php`.
The new account model references the state table on every Eloquent update, so
**do not serve the new code or run workers before this migration finishes**.
Use the maintenance cutover above: rendered file maintenance on the OLD code,
gracefully drain the original worker PID (up to1900seconds; never kill an import),
stop its idle replacement and wait for already-running scheduled commands.
Only then check out the reviewed commit, install locked dependencies/build the
SPA, and run the additive migration while traffic/workers remain paused. Verify
both tables exist before caching configuration, rebuilding the extension release,
reloading FPM and starting the worker. Check `/up`, lift maintenance, then check
`/healthz`. Preserve the existing sync/write flags; this release does not enable
Starlink writes or change them. On failure leave maintenance enabled and inspect;
do not run a destructive rollback. Keep the additive tables if code must roll back.

Distribute0.21.6 only after that server deployment. Keep a backup of the unpacked
extension; Reload in Chrome and refresh Starlink tabs. The existing warning and
sync button remain on `/account/home`, not the service-line page. Old clients
continue ordinary sync but cannot approve a missing historical upgrade.

A recovery approval requires existing plan-management permission, sensitive-price
visibility, unrestricted account visibility and the ordinary sync authorization.
It is an explicit human assertion of current-cycle intent, not a reconstructed
provider event. Approvals expire after five minutes and are bound to the exact
account/line/read/map/price and durable review generation. A later account edit,
conflicting fresh provider read or recorded reconfiguration invalidates prior
proof conservatively. Already manually corrected plans can be reviewed without
repricing. No paid Starlink operation is repeated. MySQL row-lock ordering was
reviewed; the release's automated suite uses SQLite and does not claim a live
MySQL contention rehearsal.

### Approved per-request New Activation notice (2026-11-18)

The approved requester warning is versioned in `NewActivationNotice` and shared
by Telegram and the sender web form. It is not the older optional blank-config
proposal and has no environment switch or announcement broadcast. This is a
requester acknowledgement, not a new policy gate blocking activation based on
date or plan. Other request types and already-filed requests are unchanged.

Deploy the server and freshly built SPA from the same reviewed commit. There is
no database migration, extension change, or live activation in this change.
Until deployed, the warning does not appear on production. Deployment itself is
a separate authorized operation; no new deployment script is introduced here.

Telegram preserves draft edits and cancellation. Each displayed acceptance
button includes the complete warning. Successful delivery marks only the exact
conversation revision and draft nonce; a delayed/failed response cannot bless a
new draft. An old review/duplicate screen redraws the current notice without
filing a request. A carried duplicate override is bound to the original duplicate
record and draft fingerprint, so editing cannot silently bypass a different
review. Long previews are shortened, never the approved warning or stored note,
to fit 4096 UTF-16 units. Callback revision values remain below 64 bytes.

Successful new submissions retain internal `payload.activation_notice_consent`
(version, accepted_at, user_id, source). Presenter field allow-lists do not put
this receipt or warning into supplier/supervisor cards. The support relay keeps
mirroring the review summary exactly as before (a Sender's conversation is
mirrored, owner 2026-10-22; a submit-anywhere draft is held, 2026-10-18); the
warning itself is requester-only and never reaches a relay. Existing
authorization checks remain intact.
