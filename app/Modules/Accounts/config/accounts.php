<?php

declare(strict_types=1);

return [
    // Read-signature binding only. This never enables a Starlink write.
    // off | shadow | live; unknown values fail closed. No mappings ship enabled.
    'provider_fixed_plan_sync_mode' => (string) env('PROVIDER_FIXED_PLAN_SYNC_MODE', 'off'),

    // The master kill-switch over EVERY automated «تغيير الباقة» provider write
    // (owner, 2026-11-07): the one grant a Starlink plan-change write needs is
    // `PlanChangeExecutionService::claim()`, and while this is OFF — the default
    // — that grant is refused for ALL of them: the legacy known-product path and
    // the dynamic-catalog path, immediate and next-cycle, fixed plans and data
    // blocks. It is deliberately SEPARATE from `dynamic_plans_enabled`: enabling
    // the catalog so plans can be offered/filed must never, on its own, arm the
    // automated write. Requests are still filed, approved and completed BY HAND
    // while this is off; only the automated Starlink write is withheld. Turning
    // it off is a safe transition: a grant already issued still records its real
    // outcome through `report()`/sync (that write already left), but no new or
    // pending claim becomes a fresh write. On only by explicit owner decision
    // after the extension write path is validated end to end.
    'automated_plan_change_enabled' => filter_var(env('PLANS_AUTOMATED_PLAN_CHANGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    // The real schedule=true write/read-back has not been validated. Separate
    // from customer request timing: catalog publication never enables a write.
    'dynamic_plan_scheduled_writes_enabled' => filter_var(env('PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Plan Change offers of data-block configurations (owner, 2026-10-30).
    // Requires the catalog flag too. While the write flag below is off, no
    // block configuration is ever claimed for a provider write.
    'configurable_plan_change_enabled' => filter_var(env('PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Data-block (Priority) provider writes (owner, 2026-10-31): switching a
    // line to a Priority configuration and changing its monthly blocks. Built
    // from a read-only capture, never proven against Starlink: on only after
    // an owner-authorised real-provider validation, and only with both flags
    // above. Off, the execution claim refuses exactly as before.
    'data_block_writes_enabled' => filter_var(env('PLANS_DATA_BLOCK_WRITES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // The LEVANT account numbers those writes may be claimed for, comma
    // separated; empty allows none. The validation's line, named by the owner.
    'data_block_writes_accounts' => (string) env('PLANS_DATA_BLOCK_WRITES_ACCOUNTS', ''),
    /*
    |--------------------------------------------------------------------------
    | Dynamic Plans catalog (Phase 1 foundation)
    |--------------------------------------------------------------------------
    |
    | The new commercial-plan catalog, its prices and its provider mappings,
    | exist as tables and services independently of the legacy two-plan model
    | (`ProviderPlanValue` 65/130). This flag gates every future CONSUMER of the
    | catalog (the bot, billing, execution). While it is OFF — the default — the
    | legacy system stays the source of truth and nothing customer-facing reads
    | the new catalog. Admin preparation of the catalog is allowed regardless,
    | which is the point of a dormant foundation.
    |
    | Parsed with FILTER_VALIDATE_BOOL, not PHP truthiness, so the string
    | "false" is false.
    */
    'dynamic_plans_enabled' => filter_var(
        env('PLANS_DYNAMIC_CATALOG_ENABLED', false),
        FILTER_VALIDATE_BOOL,
    ),

    'import' => [
        // How long an unconfirmed preview stays valid.
        'preview_ttl_minutes' => (int) env('ACCOUNTS_IMPORT_PREVIEW_TTL_MINUTES', 30),

        // How long a completed import can still be rolled back. Approved
        // default: 30 days. The journal is pruned after this window.
        'rollback_retention_days' => (int) env('ACCOUNTS_IMPORT_ROLLBACK_DAYS', 30),

        'max_rows' => (int) env('ACCOUNTS_IMPORT_MAX_ROWS', 20000),
        'chunk_size' => (int) env('ACCOUNTS_IMPORT_CHUNK_SIZE', 200),
        'max_file_bytes' => (int) env('ACCOUNTS_IMPORT_MAX_FILE_BYTES', 10 * 1024 * 1024),

        // A stalled processing claim is considered abandoned after this.
        'processing_timeout_minutes' => (int) env('ACCOUNTS_IMPORT_PROCESSING_TIMEOUT_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Smart Import
    |--------------------------------------------------------------------------
    |
    | Deliberately its own block rather than new values on `import` above. The
    | existing importer has limits that production already runs under, and
    | tightening `import.max_rows` from 20,000 to 10,000 to suit Smart Import
    | would silently change what an operator can do with the importer they
    | already use. Two callers, two sets of limits, one explanation.
    |
    | Where an existing value is already stricter it is reused rather than
    | loosened: `import.preview_ttl_minutes` is 30 minutes against the 24 hours
    | proposed for Smart Import, so the shorter one wins and is what
    | `preview_ttl_minutes` below points at.
    |
    | Every one of these is enforced on the server. The frontend is told about
    | them only so it can explain a refusal before the upload happens.
    */
    'smart_import' => [
        // Bounds on the file itself.
        /*
         | 20 MB rather than 10: the same estate as an `.xlsm` with formatting
         | is a few megabytes where its CSV is under one, and one importer that
         | reads both needs the larger of the two budgets.
         */
        'max_file_bytes' => (int) env('ACCOUNTS_SMART_IMPORT_MAX_FILE_BYTES', 20 * 1024 * 1024),
        /*
         | Preview and apply have different budgets, because they are different
         | operations wearing the same word.
         |
         | A preview reads and reports: 10,000 rows costs 2.0 s, 36 MB and 271
         | queries. An apply *writes*: the same 10,000 rows costs 40.6 s, ~20,500
         | queries and ~20,100 writes — far outside any request budget, and its
         | failure mode is the worst one available, because a request killed
         | mid-apply leaves a batch holding a claim that never expires.
         |
         | The 1,000-row write limit was a *request* budget, and the note that
         | used to sit here called it temporary and named the fix: move apply to
         | a queue. That is done — `ApplySmartImportJob` — so the limit is no
         | longer measuring the right thing. It now matches the read ceiling,
         | because a worker's budget is its timeout rather than a response.
         |
         | 20,000 is four times the current estate. An operator loading the
         | whole thing at 5,000 rows is the case this has to fit, and it does
         | with room; a file past this is one to split, and the refusal says so.
         */
        'apply_max_rows' => (int) env('ACCOUNTS_SMART_IMPORT_APPLY_MAX_ROWS', 20000),

        /*
         | The read ceiling, and the only one.
         |
         | There was a `preview_max_rows` beside this, and nothing enforced it:
         | the reader takes `max_rows`, so the runtime verifier's "apply limit
         | within preview limit" check was comparing the apply budget against a
         | number no code path applied. Two names for one limit is one name too
         | many — the verifier reads this now.
         */
        'max_rows' => (int) env('ACCOUNTS_SMART_IMPORT_MAX_ROWS', 20000),

        // A preview is a promise about a file that has not been applied yet, so
        // it expires. The existing importer's 30 minutes is stricter than the
        // 24 hours proposed, and stricter wins.
        'preview_ttl_minutes' => (int) env('ACCOUNTS_SMART_IMPORT_PREVIEW_TTL_MINUTES', 30),

        // Row-level preview data is paginated, never returned whole.
        'preview_page_size' => (int) env('ACCOUNTS_SMART_IMPORT_PREVIEW_PAGE_SIZE', 50),

        /*
         | Account rows are applied in bounded chunks: ONE transaction per chunk,
         | with one savepoint per row inside it, and progress persisted every
         | `progress_interval` rows.
         |
         | Worth being exact about, because the earlier wording here said "each
         | row in its own transaction" and that is a different guarantee. A row
         | that fails rolls back to its savepoint; the chunk it belongs to still
         | commits as one unit.
         */
        /*
         | Concurrency budget.
         |
         | `throttle:5,1` on the route limits how often an actor may *ask*, not how
         | many imports are running. One actor could start five applies against
         | five different batches inside a minute and every one of them would be
         | admitted, because the existing claim is per-batch — it stops two workers
         | fighting over one import, not one operator starting several.
         |
         | Applies are the heaviest thing the platform does per request, so both a
         | per-actor and a global ceiling are enforced before a claim is taken.
         | Stale claims past `processing_timeout_minutes` are ignored, or a crashed
         | worker would lock its owner out permanently.
         */
        'max_active_applies_per_actor' => (int) env('ACCOUNTS_SMART_IMPORT_MAX_ACTIVE_PER_ACTOR', 1),
        'max_active_applies_global' => (int) env('ACCOUNTS_SMART_IMPORT_MAX_ACTIVE_GLOBAL', 3),

        'chunk_size' => (int) env('ACCOUNTS_SMART_IMPORT_CHUNK_SIZE', 200),
        'progress_interval' => (int) env('ACCOUNTS_SMART_IMPORT_PROGRESS_INTERVAL', 50),

        /*
         | No XLSX limits here on purpose. Smart Import accepts CSV and
         | CSV-formatted TXT only, so the three `max_xlsx_*` keys that used to sit
         | here were never read by anything. Dead limits are worse than absent
         | ones: they read as a defence that exists.
         |
         | XLSX *export* is unaffected and stays supported.
         */
    ],

    /*
    |--------------------------------------------------------------------------
    | Billing account allocation
    |--------------------------------------------------------------------------
    |
    | Which Starlink billing mailbox an account is added to. Decided here
    | because it cannot be decided in a browser: the rule is "at most 75
    | accounts per mailbox", and a client can see one account, not the
    | seventy-five sharing its mailbox.
    |
    | The extension has been choosing from six hard-coded candidates against a
    | hand-maintained deny-list. Both of those values live here now.
    */
    'billing' => [
        /*
         | No `capacity` key here, deliberately.
         |
         | The 75-per-mailbox ceiling is a business invariant, so it lives as
         | `BillingAccountAllocator::CAPACITY` and nowhere else. Everything in
         | this file is something an operator may move; that number is not, and
         | an env var able to raise it to 80 would let a `.env` edit make a
         | business decision nobody reviewed. The two values below ARE
         | operational, which is why they are still here.
         */

        /*
         | How long a chosen mailbox is held while the client writes the
         | contact to Starlink.
         |
         | Long enough to survive an MFA prompt on the provider's side, short
         | enough that a closed laptop does not hold a slot through a shift.
         | Expiry is lazy — capacity counts filter on it — because
         | `routes/console.php:26` records that cron has never been pointed at
         | `schedule:run` on this server, so nothing here may depend on a
         | scheduled sweep to stay correct.
         */
        'reservation_ttl_minutes' => (int) env('ACCOUNTS_BILLING_RESERVATION_TTL_MINUTES', 10),

        /*
         | The mailbox domain.
         |
         | It lived only in JavaScript — `BILLING_DOMAIN` at
         | extensions/levant-ops-report/content.js:1077 — which meant changing
         | it meant rebuilding and reinstalling an extension on every laptop.
         | The default matches what ships today, so an unset variable is not a
         | breakage.
         */
        'email_domain' => (string) env('ACCOUNTS_BILLING_EMAIL_DOMAIN', 'shamstar.site'),
    ],

    'export' => [
        /*
         | Two formats, two costs, so two limits.
         |
         | CSV is streamed a row at a time and never holds the result set. Peak
         | memory is flat regardless of size, so its ceiling is delivery time.
         | Measured at a 128M memory_limit:
         |
         |   rows     time      peak     queries
         |    2,000    0.96 s   28 MB     27
         |    5,000    2.65 s   28 MB     51
         |   10,000    7.27 s   28 MB     91
         |   20,000   14.05 s   28 MB    171
         |
         | 10,000 is where it sits: 7.3 s is acceptable for a download somebody
         | explicitly asked for and is waiting on, while 20,000 crosses the
         | ten-second line. Deliberately not raised on the grounds that "memory is
         | fine" — it is, and the request still has to finish.
         |
         | XLSX went through PhpSpreadsheet, which builds the entire workbook in
         | memory before writing and therefore died rather than degrading:
         |
         |   rows     xlsx
         |    2,000    7.8 s /  80 MB
         |    3,000   12.2 s /  94 MB
         |    4,000   15.8 s / 104 MB
         |    6,000   fatal
         |
         | so its cap was 2,000 — below an estate of about 5,000 accounts. It is
         | now streamed too (`StreamedXlsxWriter`): one row in memory, the rest
         | on disk. Re-measured on one machine with
         | `tests/Benchmark/AccountExportBenchmarkTest.php`, the widest column set
         | (an unrestricted reader with the sensitive columns), 128M; "memory" is
         | what the export itself allocated:
         |
         |   rows     streamed xlsx            streamed csv     PhpSpreadsheet xlsx
         |    2,000    0.26 s  +4.6 MB          —                1.54 s  +52 MB
         |    5,000    0.64 s  +4.6 MB          0.39 s  +4.6 MB   3.92 s  +91 MB (1G only)
         |    7,500    0.98 s  +4.6 MB          0.58 s  +4.6 MB   —
         |   10,000    1.37 s  +4.6 MB          0.88 s  +4.6 MB   —
         |   20,000    2.59 s  +4.6 MB          —                —
         |
         | Memory is flat, so the XLSX ceiling is now delivery time, as CSV's is,
         | and an XLSX row costs about 1.7 times a CSV row. 7,500 is the estate
         | plus half again, and stays below CSV's cap so CSV remains the format
         | for the largest exports — the UI's advice and `platform:verify-runtime`
         | both rely on that. That machine is faster than the one the CSV
         | timings above came from (7.3 s at 10,000 there, 0.88 s here); at that
         | speed 5,000 XLSX rows would take about six seconds and 7,500 about
         | nine, which is why the cap was not raised further.
         |
         | Before this work the single cap was 50,000 — roughly ten times what the
         | process survived — so `export_too_large` never fired and an operator
         | with a real estate got a fatal out-of-memory instead of a refusal.
         */
        'csv_max_rows' => (int) env('ACCOUNTS_EXPORT_CSV_MAX_ROWS', 10000),
        'xlsx_max_rows' => (int) env('ACCOUNTS_EXPORT_XLSX_MAX_ROWS', 7500),

        /*
         | Retained so nothing reading the old key breaks. The service enforces
         | the two format-specific limits above; this one is no longer consulted.
         */
        'max_rows' => (int) env('ACCOUNTS_EXPORT_MAX_ROWS', 10000),
    ],

    'provider_billing' => [
        /*
         | The calendar supplier money is filed in — `ProviderBillingBusinessTime`.
         |
         | Turkey/Syria time, UTC+3 all year. `paid_on` and `billing_month`,
         | the daily and monthly grouping, the dashboard's finance days and the
         | exports all take the DAY of an instant in this zone; the application
         | timezone is left alone. Deliberately not read from the environment:
         | a per-server override would file one server's money on another
         | calendar, and there is exactly one supplier invoice day to match.
         */
        'business_timezone' => 'Europe/Istanbul',

        /*
         | The monthly ledger export's ceiling.
         |
         | Derived from the measurements above, not guessed: the account export
         | is fatal at 6,000 XLSX rows on this process, and this file writes nine
         | columns where that one writes about twenty, so a row costs materially
         | less. 5,000 sits under the measured cliff with the narrower row in
         | hand.
         |
         | A realistic month is one entry per account — roughly 3,000 today — so
         | this is a stop for a filter that failed to narrow, not a business
         | limit anybody should meet. If a month legitimately approaches it, the
         | fix is a streamed writer, not a higher number.
         */
        'export_row_limit' => (int) env('PROVIDER_BILLING_EXPORT_ROW_LIMIT', 5000),

        /* One page of the workspace table. */
        'page_size' => (int) env('PROVIDER_BILLING_PAGE_SIZE', 50),

        /*
         | The supplier's amount is a whole number of dollars.
         |
         | The owner's rule, not an inference: packages are priced at 115, 120,
         | 97 — never 115.50. Six digits is the hard ceiling, which is roughly
         | four orders of magnitude above any real invoice line and exists to
         | stop a slipped keyboard, not to bound the business.
         */
        'amount_max_dollars' => (int) env('PROVIDER_BILLING_AMOUNT_MAX', 999999),

        'evidence' => [
            /* Per file. A phone screenshot of an invoice is well under this. */
            'max_bytes' => (int) env('PROVIDER_BILLING_EVIDENCE_MAX_BYTES', 10 * 1024 * 1024),

            /* Per daily set, across every upload that day — not per request. */
            'max_files_per_day' => (int) env('PROVIDER_BILLING_EVIDENCE_MAX_PER_DAY', 60),

            /* Per request, so one selection cannot be a thousand files. */
            'max_files_per_upload' => (int) env('PROVIDER_BILLING_EVIDENCE_MAX_PER_UPLOAD', 20),
        ],

        'breakdown' => [
            /*
             | When an amount counts as "rare", for the review hint only.
             |
             | Two conditions, because either alone is misleading. A day with
             | four entries has no common amount to be rare against, so the
             | hint is withheld below `rare_min_sample`; above it, an amount
             | appearing at most `rare_max_count` times is worth a second look.
             |
             | This never rejects anything. Rare packages and legitimate special
             | cases exist, and the ledger records what the supplier paid.
             */
            'rare_min_sample' => (int) env('PROVIDER_BILLING_RARE_MIN_SAMPLE', 10),
            'rare_max_count' => (int) env('PROVIDER_BILLING_RARE_MAX_COUNT', 2),
        ],
    ],
];
