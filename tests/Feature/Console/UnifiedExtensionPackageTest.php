<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Modules\Accounts\Services\ProviderSync\ProviderConvergence;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderReconciler;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\StarlinkHelper\Http\Requests\OperationsAccountContextRequest;
use Tests\TestCase;
use ZipArchive;

/**
 * What the unified extension may and may not contain.
 *
 * The build guard that existed was PATH-based: it refuses `.env`, `.pem` and
 * `auth.json` by name. It could not see a token pasted into a `.js` file, which
 * is exactly how `levant-ops-report` shipped a live Telegram bot credential to
 * every employee's disk (.claude/rules/chrome-extension.md, "No secrets in a
 * sideloaded client").
 *
 * So this reads the built artifact and scans its CONTENT. A filename deny-list
 * catches the mistake somebody makes with a file; a content scan catches the
 * mistake somebody makes with a line.
 *
 * **No matched value is ever printed.** The assertion messages name the file and
 * the rule; putting the match in the failure output would move the secret from
 * a ZIP into CI logs, which is not an improvement.
 */
final class UnifiedExtensionPackageTest extends TestCase
{
    /**
     * The pinned RSA public key, and therefore the extension ID.
     *
     * Asserted literally rather than "is not empty": every employee's pairing,
     * every stored token and the backend's ALLOWED_ORIGINS are bound to the ID
     * this key derives. A regenerated key is not a version bump, it is a new
     * extension that has to be re-installed and re-paired by everybody.
     */
    private const PINNED_KEY_HEAD = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAmtkceVRXQMHpRGrP';

    private const PINNED_KEY_TAIL = 'Wby4qVgi8esYG5K8jgs8Exbmk4onHNww9wVQ6vvYJCRh8UgzrQZ4Ajtm0Zio7/EU3TDJ9NRIY+gJYF+b0k+NFYZDoNX51fm7P04ysgSNWN+LIHf3hGgVluo0H1XQIDAQAB';

    /** `<digits>:<35ish chars>` — the shape of a Telegram bot credential. */
    private const TOKEN_SHAPE = '/\d{6,12}:[A-Za-z0-9_\-]{30,}/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('platform:build-extension-release', ['--force' => true])->run();
    }

    // ---- identity ------------------------------------------------------------

    public function test_the_pinned_key_is_unchanged(): void
    {
        $manifest = $this->manifest();

        $this->assertArrayHasKey('key', $manifest, 'the manifest lost its pinned key');
        $this->assertStringStartsWith(self::PINNED_KEY_HEAD, $manifest['key']);
        $this->assertStringEndsWith(self::PINNED_KEY_TAIL, $manifest['key']);
    }

    public function test_the_source_manifest_and_the_shipped_manifest_agree_on_the_key(): void
    {
        // Guards the guard: the assertion above reads the ZIP, and a build that
        // quietly substituted a manifest would still satisfy it.
        $source = json_decode((string) file_get_contents(base_path('extension/manifest.json')), true);

        $this->assertSame($source['key'], $this->manifest()['key']);
    }

    public function test_the_version_was_bumped_for_the_unified_capability(): void
    {
        // Compared as a version, not a digit: 0.10.0 follows 0.9.1, and the
        // single-digit pattern this used to be read it as older than 0.5.
        $version = $this->manifest()['version'];
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
        $this->assertTrue(version_compare($version, '0.5.0', '>='), "{$version} predates the unified capability");
    }

    // ---- the secret gate -----------------------------------------------------

    public function test_the_package_contains_no_telegram_bot_token(): void
    {
        foreach ($this->textEntries() as $name => $contents) {
            $this->assertSame(
                0,
                preg_match(self::TOKEN_SHAPE, $contents),
                "{$name} contains something shaped like a Telegram bot token. ".
                'The credential belongs on the server; the extension calls /api/starlink/operations/report.',
            );
        }
    }

    public function test_the_package_never_calls_the_telegram_api_directly(): void
    {
        foreach ($this->textEntries() as $name => $contents) {
            $this->assertStringNotContainsString('api.telegram.org/bot', $contents, "{$name} posts to Telegram directly");
        }
    }

    public function test_the_manifest_does_not_grant_the_telegram_host(): void
    {
        $manifest = $this->manifest();
        $hosts = array_merge(
            $manifest['host_permissions'] ?? [],
            $manifest['optional_host_permissions'] ?? [],
        );

        foreach ($hosts as $host) {
            $this->assertStringNotContainsString('telegram', $host, 'the unified extension may not reach Telegram');
            $this->assertStringNotContainsString('<all_urls>', $host);
        }
    }

    // ---- the optional-host ceiling matches what options.js accepts ----------

    public function test_the_optional_host_ceiling_matches_the_pairing_ui(): void
    {
        /*
         * The manifest and the options page are one contract, and they briefly
         * disagreed.
         *
         * `options.js` accepts an `http:` backend when the host is `localhost`
         * or `127.0.0.1`, then asks Chrome for that origin. Narrowing the
         * ceiling to `https://*` alone left the page happily accepting a URL
         * Chrome could never grant — the developer sees the field accepted and
         * the permission prompt fail, with nothing saying why.
         *
         * The two localhost patterns restore that narrowly. `http://*` does NOT
         * come back: it is the difference between "a developer may point this
         * at their own machine" and "this extension may be pointed at any
         * plaintext host on the internet".
         */
        $this->assertSame(
            ['https://*/*', 'http://localhost/*', 'http://127.0.0.1/*'],
            $this->manifest()['optional_host_permissions'] ?? [],
        );
    }

    public function test_an_arbitrary_http_origin_can_never_be_granted(): void
    {
        $optional = $this->manifest()['optional_host_permissions'] ?? [];

        $this->assertNotContains('http://*/*', $optional, 'any plaintext host became grantable again');

        foreach ($optional as $pattern) {
            if (! str_starts_with($pattern, 'http://')) {
                continue;
            }
            $this->assertContains(
                $pattern,
                ['http://localhost/*', 'http://127.0.0.1/*'],
                'a plaintext host other than localhost is grantable',
            );
        }
    }

    public function test_https_backends_are_still_grantable(): void
    {
        $this->assertContains('https://*/*', $this->manifest()['optional_host_permissions'] ?? []);
    }

    public function test_the_pairing_page_and_the_manifest_agree_on_http(): void
    {
        // The other half of the contract, read from the shipped file: the page
        // allows `http:` for exactly these two hosts, which is exactly what the
        // manifest can grant.
        $options = $this->entry('options.js');

        $this->assertStringContainsString("hostname === 'localhost'", $options);
        $this->assertStringContainsString("hostname === '127.0.0.1'", $options);
        $this->assertStringContainsString("protocol !== 'https:'", $options);
    }

    public function test_no_banned_filename_ships(): void
    {
        foreach ($this->entryNames() as $name) {
            $lower = mb_strtolower($name);
            foreach (['.env', '.pem', '.key', 'auth.json', '.swp', '.log', 'secret'] as $banned) {
                $this->assertStringNotContainsString($banned, $lower, "a banned artifact shipped: {$name}");
            }
        }
    }

    // ---- the legacy billing logic is gone ------------------------------------

    public function test_the_hand_maintained_deny_list_is_absent(): void
    {
        /*
         * Production proved it stale in both directions: `bg.6` was blocked
         * while holding 74, and `bg.28.03` held 85 without being on the list.
         * Occupancy is the only axis, and the server owns it.
         */
        foreach ($this->textEntries() as $name => $contents) {
            $this->assertStringNotContainsString('BLOCKED_BILLING_EMAILS', $contents, "{$name} still carries the deny-list");
        }
    }

    public function test_no_candidate_mailbox_is_constructed_in_the_browser(): void
    {
        // The `-05` ceiling lived in a `bg-${day}-0N` template. If the client
        // is building mailbox names again, it is choosing them again.
        foreach ($this->textEntries() as $name => $contents) {
            $this->assertSame(0, preg_match('/bg-\$\{[^}]+\}-0\d/', $contents), "{$name} builds billing candidates");
            $this->assertStringNotContainsString('pickFirstAllowed', $contents, "{$name} picks a mailbox");
            $this->assertStringNotContainsString('buildCandidates', $contents, "{$name} builds candidates");
        }
    }

    // ---- the trust boundary --------------------------------------------------

    public function test_the_content_scripts_cannot_read_the_bearer_token(): void
    {
        /*
         * The property the whole architecture rests on. `getSettings` answers
         * `hasToken` — a boolean — and the token key is only ever read inside
         * the service worker.
         */
        $background = $this->entry('background.js');
        $this->assertStringContainsString('hasToken', $background);

        foreach (['content.js', 'ops/ops.js'] as $script) {
            $source = $this->entry($script);
            $this->assertStringNotContainsString('apiToken', $source, "{$script} reads the token");
            $this->assertStringNotContainsString('Authorization', $source, "{$script} builds an authenticated request");
            $this->assertStringNotContainsString('LOCAL_KEY_TOKEN', $source);
        }
    }

    public function test_operations_reach_the_backend_only_through_the_worker(): void
    {
        $ops = $this->entry('ops/ops.js');

        // Every LEVANT path is named in background.js and nowhere else.
        foreach (['/api/starlink/billing-account/reservations', '/api/starlink/operations/report'] as $path) {
            $this->assertStringNotContainsString($path, $ops, 'ops.js calls LEVANT directly');
            $this->assertStringContainsString($path, $this->entry('background.js'));
        }

        // And it asks the worker instead.
        $this->assertStringContainsString('chrome.runtime.sendMessage', $ops);
    }

    public function test_the_client_never_names_a_mailbox_or_a_destination(): void
    {
        $background = $this->entry('background.js');

        // The reserve payload is the device plus the day. `billing_account`
        // appearing in an outbound body would be the client choosing again.
        $this->assertStringContainsString('...body,', $background);
        $this->assertStringContainsString('billing_day: day', $background);
        $this->assertStringNotContainsString('billing_account:', $background);
        $this->assertStringNotContainsString('chat_id', $background);
        $this->assertStringNotContainsString('message_thread_id', $background);
    }

    // ---- the distributed-failure ordering ------------------------------------

    public function test_the_pending_record_is_written_before_the_starlink_write(): void
    {
        // Execute storage/POST/readback/commit ordering, not text ordering.
        $this->assertHarnessPasses('tests/Support/ops-billing-recovery.mjs', 'billing recovery protocol failed');
        $this->assertHarnessPasses('tests/Support/ops-billing-integration.mjs', 'billing adapters failed');
    }

    public function test_replacement_controller_and_worker_adapters_fail_closed(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-billing-replacement.mjs', 'billing replacement protocol failed');
        $this->assertHarnessPasses('tests/Support/ops-billing-replacement-wiring.mjs', 'billing replacement adapters failed');
    }

    public function test_a_starlink_failure_releases_the_reservation(): void
    {
        // Only a proved refusal releases. Timeout/5xx/malformed success keeps
        // the intent and recovery reads; it never repeats POST.
        $this->assertHarnessPasses('tests/Support/ops-billing-recovery.mjs', 'unknown provider outcome was treated as refusal');
    }

    public function test_a_pending_commit_blocks_another_allocation(): void
    {
        $ops = $this->entry('ops/ops.js');

        // resolvePending() runs first inside runBillingFlow, and an unresolved
        // record throws instead of reserving again. Since 2026-11-20 the one
        // reservation is the billing flow's `allocate` (billingIo), reached
        // only through OPS_BILLING_REPLACEMENT.reconcile — after resolvePending.
        $flow = $this->functionBody($ops, 'const runBillingFlowLocked = async () => {');
        $resolve = mb_strpos($flow, 'const resolved = await resolvePending()');
        $reserve = mb_strpos($flow, 'OPS_BILLING_REPLACEMENT.reconcile(');
        $this->assertSame(1, substr_count($ops, 'ops("opsReserveBilling"'), 'a second reservation path appeared');

        $this->assertIsInt($resolve);
        $this->assertIsInt($reserve);
        $this->assertLessThan($reserve, $resolve, 'a new reservation is taken before the pending one is resolved');
        $this->assertStringContainsString('resolved.state === "pending" || resolved.state === "stale"', $ops);
    }

    public function test_an_expired_pending_record_is_surfaced_and_never_allocated_over(): void
    {
        $ops = $this->entry('ops/ops.js');

        // The stale branch returns a state, it does not fall through to a
        // second reservation. Starlink may well hold the contact.
        $this->assertStringContainsString("return { state: 'stale', pending: record };", $this->entry('ops/billing-recovery.js'));
        $this->assertStringContainsString('لم نكرر الإضافة', $ops);
    }

    // ---- LEVANT is the authority on the mailbox ------------------------------

    public function test_the_billing_decision_table_behaves(): void
    {
        /*
         * Run for real, not read.
         *
         * Every other extension assertion in this file is structural, and that
         * is right for ordering and for absence. It is not enough here: this is
         * a truth table, and a truth table is the thing you get subtly wrong
         * while every structural check stays green. So the decision lives in a
         * pure module with no `chrome` and no DOM, and Node executes the file
         * that actually ships.
         */
        $script = base_path('tests/Support/ops-billing-decision.mjs');
        $module = base_path('extension/ops/billing-decision.js');
        $this->assertFileExists($script);
        $this->assertFileExists($module);

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg($script).' '.escapeshellarg($module).' 2>&1', $output, $exit);
        $report = implode("\n", $output);

        $this->assertSame(0, $exit, "the billing decision table is wrong:\n".$report);
        $this->assertStringContainsString('cases passed', $report);
    }

    public function test_the_billing_contact_gets_billing_and_technical_and_keeps_everything_else(): void
    {
        /*
         * Owner ruling 2026-11-16: the billing contact holds Billing (1004) and
         * Technical (1002), its other roles and custom roles kept, the result
         * proven by a read — and nothing written while the contacts list's
         * shape is unconfirmed. A truth table, so it is executed.
         */
        $this->assertHarnessPasses('tests/Support/ops-billing-contact-access.mjs', 'the billing contact roles are wrong');

        $ops = (string) file_get_contents(base_path('extension/ops/ops.js'));
        // The write goes only through the planned payload, and every path that
        // leaves a billing contact in place completes its roles.
        $this->assertSame(1, substr_count($ops, '"/access"'), 'a second access write appeared');
        // Since 2026-11-20 created, existing and replaced contacts complete
        // their roles inside the one billing flow (ensureRoles, executed by
        // ops-billing-replacement.mjs): the target in both modes, and the one
        // right-day contact Sync finds. ops.js keeps the two paths that name a
        // contact outside it — the kept one and a recovered pending commit,
        // whose write first proves the page is on that commit's account.
        $this->assertSame(2, substr_count($ops, 'await ensureBillingContactAccess('), 'a billing path no longer completes the roles');
        $flow = $this->entry('ops/billing-replacement.js');
        $this->assertSame(2, substr_count($flow, 'await ensureRoles(io, '), 'a flow path no longer completes the roles');
        $this->assertStringContainsString('sent = await io.putRoles(planned.contactId, planned.payload);', $flow);
        $this->assertStringContainsString('body: JSON.stringify(payload)', $this->functionBody($ops, 'const putBillingContactRoles = async (contactId, payload) => {'));

        // Every contacts read for a decision is the WHOLE paged list
        // (review, 2026-11-17): one helper, the page and limit it asks for.
        $fetch = $this->functionBody($ops, 'const fetchExistingContacts = async () => {');
        $this->assertStringContainsString('OPS_BILLING_CONTACT_ACCESS.readAllContacts(', $fetch);
        // Never from the browser's HTTP cache: writes are decided on it.
        $this->assertStringContainsString('apiGetFresh("/api/webagg/v3/accounts/contacts?page=" + page + "&limit=" + limit)', $fetch);
        $this->assertStringContainsString('throw err;', $fetch);

        // Every reason the module can give has its Arabic wording: the code
        // never reaches the employee (a missing key would print «سبب غير معروف»).
        $module = (string) file_get_contents(base_path('extension/ops/billing-contact-access.js'));
        $strings = (string) file_get_contents(base_path('extension/strings.js'));
        preg_match_all("/(?:reason|error): '([a-z_]+)'/", $module, $m);
        $reasons = array_values(array_unique([...$m[1], 'unknown', 'readback_failed', 'contacts_unreadable', 'recovered_pending']));
        $this->assertGreaterThanOrEqual(9, count($reasons), 'the reason scan found nothing to check');
        foreach ($reasons as $reason) {
            $this->assertStringContainsString("ops_billing_access_reason_{$reason}:", $strings, $reason);
        }
    }

    public function test_execute_all_leaves_evidence_and_changes_nothing_it_does(): void
    {
        /*
         * 0.23.1, for the Hermes inventory runner: «تنفيذ الكل» writes what
         * each step did into one hidden node, and names the billing-conflict
         * dialog and its choices so a worker can cancel it. The browser
         * harness proves the values; this pins the wiring — begun before the
         * first step, ended even on a throw, and no new request anywhere.
         */
        $ops = (string) file_get_contents(base_path('extension/ops/ops.js'));
        $outer = $this->functionBody($ops, 'const runExecuteAllAction = async (ctx) => {');
        $this->assertLessThan(mb_strpos($outer, 'await runExecuteAll(ctx)'), mb_strpos($outer, 'executeAllEvidence.begin();'));
        $this->assertStringContainsString('} finally {', $outer);
        $this->assertStringContainsString('executeAllEvidence.end(outcome);', $outer);
        $inner = $this->functionBody($ops, 'const runExecuteAll = async (ctx) => {');
        foreach (['billing:', '"data-sharing":', 'sync: syncState', 'telegram:'] as $step) {
            $this->assertStringContainsString($step, $inner, $step);
        }
        $this->assertStringContainsString('return state;', $inner);
        // A pending commit an earlier run left is never this account's billing:
        // `billingOk` is set only on the branch that read this account's
        // contact, so no report claims it (the browser case proves the values).
        $recovered = mb_strpos($inner, 'if (recovered && !accessSettled(access)) {');
        $this->assertIsInt($recovered);
        $this->assertLessThan(mb_strpos($inner, 'billingOk = true;'), $recovered);
        $this->assertStringContainsString('executeAllEvidence.step({ billing: "recovered" });', $inner);
        // The evidence holds codes, the version and the sync's own sentence —
        // never an address or a mailbox — and where the run began AND ended.
        $helper = $this->functionBody($ops, 'const executeAllEvidence = (() => {');
        $this->assertStringNotContainsString('email', $helper);
        $this->assertStringContainsString('el.hidden = true;', $helper);
        foreach (['"end-href"', '"end-account"', '"end-service-line"'] as $end) {
            $this->assertStringContainsString($end, $helper, $end);
        }
        $dialog = $this->functionBody($ops, 'const askBillingMismatch = (details) =>');
        $this->assertStringContainsString('overlay.setAttribute("data-levant-dialog", "billing_conflict");', $dialog);
        $this->assertStringContainsString('b.setAttribute("data-levant-choice", choice);', $dialog);
        // The cancel needs no trusted click; keep and change still do.
        $this->assertStringContainsString('if (e.isTrusted || choice === "cancel") finish(choice);', $dialog);
    }

    public function test_the_account_context_parser_reads_the_production_payload(): void
    {
        /*
         * The production defect, pinned by executing the parser rather than
         * reading it.
         *
         * Account number and billing day came from two endpoints through two
         * parsers, and one of them expected `content` to possibly be an array
         * of results. The real authenticated response is a single object
         * carrying both values, so the account number never resolved — and no
         * structural assertion could have seen that.
         */
        $script = base_path('tests/Support/ops-account-context.mjs');
        $module = base_path('extension/ops/account-context.js');
        $this->assertFileExists($script);
        $this->assertFileExists($module);

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg($script).' '.escapeshellarg($module).' 2>&1', $output, $exit);
        $report = implode("\n", $output);

        $this->assertSame(0, $exit, "the account context parser is wrong:\n".$report);
        $this->assertStringContainsString('cases passed', $report);
    }

    /**
     * The device-identity parser, executed rather than read.
     *
     * This is a truth table — which terminal, and which provider field maps to
     * which LEVANT column — and a truth table is exactly what stays green under
     * structural assertions while being subtly wrong. `serialNumber` is the
     * KIT and `dishSerialNumber` is the device serial; getting that pair
     * backwards would file every device under the wrong identifier,
     * consistently enough to look like it works.
     */
    public function test_the_device_identity_parser_reads_the_service_line(): void
    {
        $script = base_path('tests/Support/ops-device-identity.mjs');
        $module = base_path('extension/ops/device-identity.js');
        $this->assertFileExists($script);
        $this->assertFileExists($module);

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg($script).' '.escapeshellarg($module).' 2>&1', $output, $exit);
        $report = implode("\n", $output);

        $this->assertSame(0, $exit, "the device identity parser is wrong:\n".$report);
        $this->assertStringContainsString('cases passed', $report);
    }

    /**
     * The two derived report values, executed rather than read.
     *
     * A date rule and a price table: the two shapes of logic that stay green
     * under every structural assertion while being wrong, which is how both of
     * these shipped wrong for months. DUE_DATE rolled a billing day that had
     * already passed into NEXT month, so on 20 September an account billed on
     * the 19th reported 19/10 -- the next OCCURRENCE of the day, not the day of
     * the month being reconciled. FINANCIAL_STATUS was the plan name joined to
     * whatever recurring amount could be scraped off the provider, so a Roam
     * Unlimited line reported 45 EUR: a STARLINK figure, in the field the
     * office reads as what LEVANT charges.
     */
    public function test_the_derived_report_values_are_correct(): void
    {
        $script = base_path('tests/Support/ops-report-values.mjs');
        $module = base_path('extension/ops/report-values.js');
        $this->assertFileExists($script);
        $this->assertFileExists($module);

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg($script).' '.escapeshellarg($module).' 2>&1', $output, $exit);
        $report = implode("\n", $output);

        $this->assertSame(0, $exit, "a derived report value is wrong:\n".$report);
        $this->assertStringContainsString('cases passed', $report);
    }

    public function test_the_report_values_module_is_shipped_and_loaded_before_ops(): void
    {
        /*
         * The harness above runs the file in the REPOSITORY. This is the half
         * that says the same file reaches an employee's browser, and in time to
         * be there when `ops.js` calls it: a helper loaded after its caller is
         * a ReferenceError on the first report, and the test that executed the
         * module directly would still have been green.
         */
        $this->assertContains('ops/report-values.js', $this->entryNames());

        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }

        $this->assertIsArray($scripts, 'no content script entry loads ops/ops.js');
        $this->assertContains('ops/report-values.js', $scripts);
        $this->assertLessThan(
            array_search('ops/ops.js', $scripts, true),
            array_search('ops/report-values.js', $scripts, true),
            'report-values.js must load BEFORE ops.js, which calls it',
        );
    }

    public function test_the_due_date_is_the_billing_day_of_the_current_month(): void
    {
        $ops = $this->entry('ops/ops.js');
        $fetch = $this->functionBody($ops, 'const fetchBillingDueDate = async () => {');

        $this->assertStringContainsString('OPS_REPORT_VALUES.currentMonthDueDate', $fetch);

        /*
         * The defect, named so it cannot come back by accident. Advancing the
         * month is the whole bug, and it looked entirely reasonable in place.
         */
        $this->assertStringNotContainsString('getMonth() + 1, n', $fetch);
        $this->assertStringNotContainsString('target <= now', $fetch);

        /*
         * And the other half of it: the invoice's own period end used to win
         * over the billing day, so the rule above was usually not even reached.
         * DUE_DATE is one fact from one source.
         */
        $build = $this->functionBody($ops, 'const buildReport = async () => {');
        $this->assertStringNotContainsString('invoice.periodEndDate', $build);
        $this->assertStringNotContainsString('invoiceDue', $build);
        $this->assertStringContainsString('["DUE_DATE",     dueDate]', $build);

        // And the fetch behind it, which nothing else called. Asserted against
        // the whole file: a fetcher left in place uncalled is dead code, and
        // the string is specific enough that no prose can satisfy it.
        $this->assertStringNotContainsString('fetchLatestInvoice', $ops);
    }

    public function test_the_financial_status_is_decided_by_the_plan_and_never_by_a_price(): void
    {
        $ops = $this->entry('ops/ops.js');
        $build = $this->functionBody($ops, 'const buildReport = async () => {');

        $this->assertStringContainsString('OPS_REPORT_VALUES.financialStatusFor(slData)', $build);

        /*
         * The provider's recurring amount no longer reaches the field, and the
         * fetcher that produced it is gone from the whole file rather than left
         * uncalled -- dead code beside a rule that exists to keep the price out
         * of this field is a loaded gun, and the next person to read
         * `fetchSubscriptionPrice` would reasonably wire it back.
         */
        $this->assertStringNotContainsString('subscriptionPrice', $ops);
        $this->assertStringNotContainsString('fetchSubscriptionPrice', $ops);

        /*
         * PLAN_TYPE is a NAME. Its label used to carry "60$" -- not what LEVANT
         * charges, and a price frozen into a label goes stale in silence
         * because nothing ever reads it back.
         */
        $this->assertStringContainsString('OPS_REPORT_VALUES.reviewedPlanName', $ops);
        $this->assertStringNotContainsString('const SUBSCRIPTION_LABELS = {', $ops);
    }

    public function test_billing_reads_its_identity_from_one_authenticated_call(): void
    {
        /*
         * One response, one parser. Two parsers over one document is two
         * chances to disagree about it, which is exactly what happened.
         */
        $ops = $this->entry('ops/ops.js');

        // The identifier half is gone: identity is the DEVICE, from the service
        // line. This endpoint is now consulted for the billing DAY alone, which
        // is the one thing only it reports.
        // Since 2026-11-20 the flow takes both from ONE fresh read of this
        // call (billingIo `account`), and pins every write to that account.
        $this->assertStringContainsString('const current = await fetchAccountContext({ fresh: true });', $this->functionBody($ops, 'const billingIo = (context, correlationId) => {'));
        $this->assertStringContainsString('const { accountNumber } = await fetchAccountContext({ fresh: true });', $this->functionBody($ops, 'const billingContextNow = async () => {'));
        $flow = $this->entry('ops/billing-replacement.js');
        $this->assertStringContainsString("const context = await io.account();\n      const account = context.accountNumber;\n      const billingDay = context.billingDay;", $flow);
        $this->assertStringNotContainsString('const { accountNumber, billingDay: day }', $ops);

        /*
         * The call now carries the account the page is showing.
         *
         * It used to be `accountContext(payload)` over a `?limit=1` response,
         * which is the FIRST account under the login rather than the one the
         * operator has open. On a multi-account login both the identifier and
         * the billing day came off the wrong row: the mailbox was reserved
         * against another account, and where that row was an account LEVANT
         * does not hold, every attempt answered `account_not_matched`.
         *
         * `pinned` is the second argument, and the parser refuses a document
         * about any other account.
         */
        $this->assertStringContainsString('OPS_ACCOUNT_CONTEXT.accountContext(payload, pinned)', $ops);
        $this->assertStringContainsString('OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href)', $ops);
        $this->assertStringContainsString('accountNumber=${encodeURIComponent(pinned)}', $ops);

        /*
         * `limit=1` cannot come back to THIS function: it is unable to show
         * that a login holds more than one account, which is the fact the
         * refusal depends on.
         *
         * This was scoped to `fetchAccountContext` alone, on the reasoning that
         * the report's account reader was "the REPORT's fallback, and a report
         * is a read". That reasoning was wrong and is why the incident
         * survived this file: a report is a read of STARLINK and an authorized
         * naming of an account to LEVANT, which resolves it through
         * `OperationsAuthorizer` and answers `account_not_matched` when it does
         * not resolve. The old function named the login's first account, so
         * that refusal was reached routinely — at the end of Execute All, after
         * billing had already succeeded.
         *
         * Both functions are pinned now, and
         * `test_the_report_names_the_open_account_not_the_first_one` below
         * holds the second one to it.
         */
        $billing = $this->functionBody($ops, 'const fetchAccountContext = async ({ fresh = false } = {}) => {');

        // Boundary-anchored, not a substring: `limit=100` legitimately contains
        // "limit=1", and a naive not-contains check failed on the very change
        // that made this function safer.
        $this->assertDoesNotMatchRegularExpression('/limit=1(?![0-9])/', $billing);
        $this->assertStringContainsString('limit=2', $billing);

        /*
         * The page size beside the filter is the point.
         *
         * Nothing in this repository proves Starlink honours `?accountNumber=`,
         * so the request must work either way: honoured, we get the one row;
         * ignored, we get a collection wide enough to contain the pinned
         * account and the parser finds it by number.
         */
        $this->assertStringContainsString('&limit=100', $billing);

        // The two independent readers are gone.
        $this->assertStringNotContainsString('fetchBillingDay', $ops);
        $this->assertStringNotContainsString('billingAccountIdentity', $ops);
    }

    /**
     * Every LEVANT-facing operation names the DEVICE, never the provider's ACC.
     *
     * This test asserted the previous contract — that the report pinned the
     * open account's `accountReferenceId` — and that contract is withdrawn.
     *
     * A Starlink device can be TRANSFERRED, and the provider issues a new ACC
     * for the same physical dish when it is. So ACC identified an account only
     * until the device moved, and the failure reached the operator as
     * "no matching account", which reads like a permissions problem. The dish
     * serial, the KIT and the terminal id all survive a transfer, so identity
     * is now those, resolved server-side in that order.
     */
    public function test_operations_identify_the_device_not_the_account_reference(): void
    {
        $ops = $this->entry('ops/ops.js');

        $body = $this->functionBody($ops, 'const fetchDeviceIdentity = async () => {');

        // The device comes out of the service-line endpoint rather than the
        // account list. The URL itself lives in one helper, so this asserts the
        // call rather than the string.
        $this->assertStringContainsString('await fetchServiceLine(sl)', $body);
        $this->assertSame(
            1,
            substr_count($ops, '/api/webagg/v2/accounts/service-line/'),
            'the service-line URL is duplicated; two readers can drift apart',
        );
        $this->assertStringContainsString('OPS_DEVICE_IDENTITY.deviceIdentity(payload)', $body);

        // Both LEVANT-facing calls send the identity object, and neither sends
        // an account number of any kind. The billing flow's two (reserve and
        // verify) send the device its context read (2026-11-20).
        $this->assertStringContainsString('identity: identity', $ops);
        $this->assertSame(2, substr_count($this->functionBody($ops, 'const billingIo = (context, correlationId) => {'), 'identity: context.device'));
        $this->assertSame(
            0,
            substr_count($ops, 'accountNumber: accountNumber'),
            'an account number is still being sent to LEVANT',
        );

        /*
         * The account-list endpoint keeps ONE job: the billing day.
         *
         * It is still the only place the day is reported, and the previous
         * pinning work on it is deliberately not deleted — see
         * `test_the_account_list_is_kept_for_billing_day_only`.
         */
        $this->assertStringContainsString('await billingContextNow()', $this->functionBody($ops, 'const runBillingFlowLocked = async () => {'));
        $context = $this->functionBody($ops, 'const billingContextNow = async () => {');
        $this->assertStringContainsString('identity = await fetchDeviceIdentity();', $context);
        $this->assertStringContainsString('const { accountNumber } = await fetchAccountContext({ fresh: true });', $context);
    }

    /**
     * The provider's account list still answers a question, and it is not
     * "which account is this".
     *
     * Deleting it would have taken the billing day with it. Keeping it without
     * saying so would leave a second identity path one edit away from being
     * used again — so the distinction is in the NAMES:
     * `pinnedProviderAccountNumber` is provider context,
     * `fetchDeviceIdentity` is LEVANT identity.
     */
    public function test_the_account_list_is_kept_for_billing_day_only(): void
    {
        $ops = $this->entry('ops/ops.js');

        $this->assertStringContainsString('const pinnedProviderAccountNumber = async () => {', $ops);
        $this->assertStringNotContainsString('const pinnedAccountNumber = async () => {', $ops);

        // The provider-context helper never feeds a LEVANT call.
        $report = $this->functionBody($ops, 'const sendReport = async (text) => {');
        $this->assertStringNotContainsString('pinnedProviderAccountNumber', $report);
        $this->assertStringContainsString('await fetchDeviceIdentity()', $report);
    }

    /**
     * The service line is read from the page, never from browser storage.
     *
     * It now decides which physical device every LEVANT-facing operation acts
     * on, so a value surviving navigation would act on whatever the browser
     * last looked at. The URL wins; the rendered page answers when the URL says
     * nothing; storage and cookies are not consulted at all.
     */
    public function test_the_service_line_is_never_read_from_storage(): void
    {
        $ops = $this->entry('ops/ops.js');
        $body = $this->functionBody($ops, 'const findServiceLineId = () => {');

        $this->assertStringContainsString('OPS_DEVICE_IDENTITY.serviceLineFromUrl(location.href)', $body);
        // Since 0.9.0 not the rendered page either: Starlink's Home draws the
        // line's link only after its own list read, so a scan found nothing
        // early and the FIRST link on an account with several. The line is
        // this page's context, read from the account's own list.
        $this->assertStringContainsString('const context = currentLineContext();', $body);
        foreach (['innerText', 'innerHTML', 'textContent', 'querySelector', 'match('] as $scan) {
            $this->assertStringNotContainsString($scan, $body, "the service line is scraped from the page again: {$scan}");
        }
        $this->assertStringNotContainsString('localStorage', $body);
        $this->assertStringNotContainsString('sessionStorage', $body);
        $this->assertStringNotContainsString('document.cookie', $body);
        $this->assertStringNotContainsString('searchEverywhere', $body);
    }

    /**
     * The report and the identity path select the SAME terminal.
     *
     * `buildServiceLineData` took `userTerminals[0]`. On a line whose terminal
     * was replaced that names hardware which is gone — and it feeds the report
     * an operator forwards, so the report would describe a different device
     * from the one the same run just billed.
     */
    public function test_the_report_and_the_identity_path_pick_one_terminal(): void
    {
        $ops = $this->entry('ops/ops.js');

        $this->assertStringNotContainsString('userTerminals[0]', $ops, 'row zero is back');
        $this->assertStringContainsString('OPS_DEVICE_IDENTITY.selectTerminal(j)', $ops);
    }

    /**
     * The worker sends device identifiers and no account number.
     *
     * The content script could send anything; the worker is what actually
     * reaches LEVANT, so the allow-list of keys lives there.
     */
    public function test_the_worker_sends_device_identifiers_only(): void
    {
        $background = $this->entry('background.js');

        foreach (['dish_serial_number', 'kit_number', 'user_terminal_id', 'account_reference_id'] as $key) {
            $this->assertStringContainsString("'".$key."'", $background);
        }

        // The old key is gone from the operations payloads entirely.
        $this->assertStringNotContainsString('account_number: accountNumber', $background);
        $this->assertStringNotContainsString('body.account_number', $background);

        // ACC travels, and is never one of the three the server identifies by.
        $this->assertStringContainsString(
            "['dish_serial_number', 'kit_number', 'user_terminal_id'].some",
            $background,
        );
    }

    /**
     * The client sends evidence, never a decision.
     *
     * No LEVANT account id appears in any operations payload. The server
     * resolves the identifiers inside the caller's own scope; moving that
     * choice into a folder every employee unzips would move the trust boundary
     * with it.
     */
    public function test_the_client_never_sends_a_levent_account_id(): void
    {
        foreach (['ops/ops.js', 'background.js'] as $file) {
            $source = $this->entry($file);
            $this->assertStringNotContainsString('starlink_account_id', $source);
            $this->assertStringNotContainsString('leventAccountId', $source);
            $this->assertStringNotContainsString('account_id:', $source);
        }
    }

    /**
     * The popup states what is actually installed in this browser.
     *
     * A sideloaded extension updates only when somebody reloads it, and the
     * server can see nothing about the browser. So "the fix is deployed" and
     * "the operator is running the fix" are separate facts, and without this
     * line the only way to tell them apart is to ask somebody to read minified
     * JavaScript — which is what happened, twice.
     *
     * The version is read from the manifest and the matcher generation from
     * the module that holds the matcher, so neither can drift from what it
     * describes. A literal version string here would be the exact defect this
     * is meant to detect, one layer up.
     */
    public function test_the_popup_states_the_installed_version_and_matcher(): void
    {
        $html = $this->entry('popup.html');
        $js = $this->entry('popup.js');

        $this->assertStringContainsString('id="build"', $html);
        // The matcher constant lives in device-identity.js, so the popup has to
        // load it; without this the line renders "?" and says nothing.
        $this->assertStringContainsString('ops/device-identity.js', $html);

        $this->assertStringContainsString('chrome.runtime.getManifest().version', $js);
        $this->assertStringContainsString('OPS_DEVICE_IDENTITY?.MATCHER_GENERATION', $js);

        // Read, never hardcoded: a literal would keep reporting the old build
        // after a bump, which is precisely the failure being diagnosed.
        $this->assertStringNotContainsString("'v0.5", $js);
        $this->assertStringNotContainsString('service-line-device-v', $js);
    }

    /**
     * The matcher generation advanced with the behaviour it names.
     *
     * `pinned-account-v1` pinned billing only; `v2` pinned every LEVANT-facing
     * surface to the provider's ACC; `service-line-device-v3` stopped using ACC
     * for identity at all, because a transferred device gets a new ACC and the
     * same dish. `company-login-v4` replaced v3 as the billing rule: the
     * reservation and direct sync name the account by the signed-in company
     * login, which the server parses, and the device became validation — an
     * account whose dish Starlink has not reported still gets its mailbox. The
     * report still names the device, so v3's reasoning is not withdrawn, only
     * no longer the whole story.
     *
     * Pinned here so the label cannot silently keep claiming the old behaviour
     * after the rule changes again — a stale generation string is worse than
     * none, because an operator reads it out and is believed.
     */
    public function test_the_matcher_generation_names_the_current_rule(): void
    {
        $module = $this->entry('ops/device-identity.js');

        $this->assertMatchesRegularExpression(
            "/const MATCHER_GENERATION = 'company-login-v4';/",
            $module,
        );
        $this->assertStringContainsString('MATCHER_GENERATION,', $module);

        // And exactly one module claims it: two would drift, and the popup
        // would print whichever loaded last.
        $this->assertStringNotContainsString('MATCHER_GENERATION', $this->entry('ops/account-context.js'));
    }

    /**
     * "تنفيذ الكل" and "حساب الفوترة" derive the account the same way.
     *
     * Not by inspection — by calling the same function. Two buttons that each
     * decided which account they were on would be two chances to disagree, and
     * the one that disagreed would write a billing mailbox against the wrong
     * account while the other looked fine.
     *
     * Asserted as "there is exactly one billing flow, and both handlers enter
     * it", which is stronger than checking each handler separately: a copy of
     * the flow inlined into one handler would satisfy per-handler checks and
     * fail this.
     */
    public function test_execute_all_and_add_billing_share_one_billing_flow(): void
    {
        $ops = $this->entry('ops/ops.js');

        $this->assertSame(
            1,
            substr_count($ops, 'const runBillingFlowLocked = async () => {'),
            'the billing flow was duplicated; the two buttons can now disagree',
        );

        // Both call sites, and no third way of reserving a mailbox.
        $this->assertSame(2, substr_count($ops, 'await runBillingFlow()'));
        $this->assertSame(
            1,
            substr_count($ops, 'await ops("opsReserveBilling"'),
            'a second reservation call appeared outside the shared flow',
        );

        /*
         * And the report, which runs at the end of Execute All, resolves the
         * same DEVICE. This is the leg that produced the reported symptom:
         * billing succeeded, then the report named a different account and the
         * run ended in `account_not_matched`.
         *
         * One resolver, named once, used by both.
         */
        $this->assertSame(
            1,
            substr_count($ops, 'const fetchDeviceIdentity = async () => {'),
            'a second device resolver appeared; the two paths can now disagree',
        );
        // Three since 0.9.0: Execute All asks LEVANT which account the page
        // is before it writes anything (resolveLevantAccount), through the
        // same resolver — still one, used by all three.
        $this->assertSame(
            3,
            substr_count($ops, 'await fetchDeviceIdentity()'),
            'billing, the report and the Execute All pre-check must resolve the device the same way',
        );
    }

    /**
     * The account-context parser still ships, and still answers its own
     * question.
     *
     * It selects the row of the PROVIDER's account list that the open account
     * is, which is where the billing day comes from. It is deliberately not
     * deleted along with the ACC identity contract: deleting it would have
     * taken the billing day with it.
     */
    public function test_the_account_context_module_publishes_the_number_only_reader(): void
    {
        $module = $this->entry('ops/account-context.js');

        $this->assertStringContainsString('function accountNumberOnly(', $module);
        $this->assertStringContainsString('accountNumberOnly,', $module);

        /*
         * It must not be `accountContext` with the day discarded: that refuses
         * a document whose `billingDayOfMonth` is unreadable, and a report
         * declining to name its account over a field it never reads would be a
         * new failure in place of the old one. The executed harness proves the
         * behaviour; this proves the two readers stayed separate.
         */
        $this->assertStringNotContainsString('accountNumberOnly = accountContext', $module);
    }

    /**
     * Nothing identifies an ACCOUNT by scraping the browser any more.
     *
     * `searchEverywhere` reads the URL first — right whenever the URL names an
     * account — and then keeps going into the body, `innerHTML`, localStorage,
     * sessionStorage and cookies. Any of those can still hold the account the
     * operator was looking at ten minutes ago. That was the fallback behind
     * both the report body and the data-sharing flow, and the data-sharing flow
     * PUTs a preference, so a stale value there is a write against another
     * account.
     *
     * The pattern the scrape matched accounts with is deleted rather than left
     * unused: `searchEverywhere(ACC_RE)` is one line to re-add, and an unused
     * constant is an invitation. The service-line scrape stays — it names no
     * account and authorizes nothing.
     */
    public function test_no_account_is_identified_by_scraping_the_browser(): void
    {
        $ops = $this->entry('ops/ops.js');

        // The two CODE forms, not the bare token: the comment that explains why
        // the pattern was deleted names it, and a test that forbade the word
        // would be forbidding its own documentation.
        $this->assertStringNotContainsString('const ACC_RE', $ops, 'the account scrape pattern came back');
        $this->assertStringNotContainsString('searchEverywhere(ACC_RE)', $ops);
        $this->assertStringNotContainsString('const findAccountNumber', $ops);

        /*
         * The scrape helper is GONE, not merely unused: it was the only code in
         * this file that read localStorage, sessionStorage or cookies, and
         * leaving it in place kept a one-line route back to identifying an
         * account by whatever the browser last saw.
         *
         * Asserted as the absence of those reads rather than of the function
         * name, so the rule survives the helper being reintroduced under
         * another name.
         */
        $this->assertStringNotContainsString('searchEverywhere', $ops);
        $this->assertStringNotContainsString('localStorage.getItem', $ops);
        $this->assertStringNotContainsString('document.cookie', $ops);

        /*
         * The provider-context helper is pinned to the page and used only by
         * the paths that talk to STARLINK — the report body, the data-sharing
         * preference and (since 0.13.0) the «تقرير الجرد» inventory read, which
         * uses it to confirm the account before collecting. None identifies a
         * LEVANT account.
         */
        $this->assertStringContainsString('const pinnedProviderAccountNumber = async () => {', $ops);
        $this->assertSame(
            4,
            substr_count($ops, 'await pinnedProviderAccountNumber()'),
            'provider context is used by exactly the report body, data sharing, the inventory read and the diagnostics read',
        );
        $this->assertStringContainsString('OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(location.href)', $ops);
    }

    public function test_billing_never_falls_back_to_heuristic_identity(): void
    {
        /*
         * `searchEverywhere()` scrapes the URL, storage and cookies for
         * anything account-shaped. Fine for a best-effort report; for a WRITE
         * it would file a mailbox against whoever the browser last looked at.
         *
         * Asserted on everything the billing flow runs on — its entry points,
         * the context it pins and the effects it uses (2026-11-20) — so the
         * report path may keep its discovery without weakening this one.
         */
        $ops = $this->entry('ops/ops.js');

        $region = implode("\n", [
            $this->functionBody($ops, 'const runBillingFlowLocked = async () => {'),
            $this->functionBody($ops, 'const reconcileBillingForSync = async () => withBillingLease(async () => {'),
            $this->functionBody($ops, 'const billingContextNow = async () => {'),
            $this->functionBody($ops, 'const billingIo = (context, correlationId) => {'),
            $this->entry('ops/billing-replacement.js'),
        ]);

        $this->assertStringNotContainsString('searchEverywhere', $region);
        $this->assertStringNotContainsString('findAccountNumber', $region);
        $this->assertStringNotContainsString('document.cookie', $region);
        $this->assertStringNotContainsString('localStorage', $region);
    }

    public function test_a_context_failure_keeps_a_machine_readable_reason(): void
    {
        // The production bug took longer to identify because the underlying
        // cause was collapsed into one generic Arabic sentence before it
        // reached the console.
        $ops = $this->entry('ops/ops.js');
        $module = $this->entry('ops/account-context.js');

        $this->assertStringContainsString('err.reason = context.reason;', $ops);
        foreach ([
            'starlink_account_context_unreadable',
            'starlink_account_number_missing',
            'starlink_billing_day_missing',
        ] as $reason) {
            $this->assertStringContainsString($reason, $module);
        }
    }

    public function test_a_found_reset_link_stops_the_client_polling_immediately(): void
    {
        /*
         * The password-reset defect was fixed entirely on the server, so this
         * pins the claim that the packaged client needed no change with it:
         * only `not_found` and `empty` are retried, so the first response
         * carrying a link ends the loop.
         */
        $background = $this->entry('background.js');

        $this->assertStringContainsString(
            "const RESET_RETRY_STATUSES = new Set(['not_found', 'empty']);",
            $background,
        );
    }

    public function test_the_reset_client_treats_a_missing_link_as_a_failure(): void
    {
        /*
         * Success is the presence of a link, not a status string — so a
         * server that answered `found` with nothing in it could not paint a
         * success state over an empty clipboard.
         */
        $background = $this->entry('background.js');

        $this->assertStringContainsString(
            'success: Boolean(json.success) && typeof json.link === \'string\',',
            $background,
        );
    }

    public function test_the_provider_identifier_shape_is_accepted_by_the_worker(): void
    {
        /*
         * The guard that produced the outage: `^[A-Za-z0-9]{1,32}$` rejected
         * `ACC-8424247-23264-13` inside the worker, before any request left the
         * browser — which is why the failure showed no LEVANT call at all.
         */
        $background = $this->entry('background.js');

        $this->assertStringContainsString('const OPS_IDENTIFIER = ', $background);
        $this->assertStringNotContainsString('/^[A-Za-z0-9]{1,32}$/', $background);

        preg_match('/const OPS_IDENTIFIER = (\/.*\/);/', $background, $m);
        $this->assertNotEmpty($m, 'the identifier pattern could not be read');

        $pattern = $m[1];
        $this->assertSame(1, preg_match($pattern, 'ACC-8424247-23264-13'), 'the provider identifier is still rejected');
        $this->assertSame(1, preg_match($pattern, '1036'));
        $this->assertSame(1, preg_match($pattern, 'M1514'));

        // Still bounded, and still no whitespace or punctuation.
        $this->assertSame(0, preg_match($pattern, 'ACC 8424247'));
        $this->assertSame(0, preg_match($pattern, str_repeat('A', 65)));
        $this->assertSame(0, preg_match($pattern, ''));
    }

    public function test_the_server_is_asked_before_any_existing_contact_decides_anything(): void
    {
        /*
         * The defect this replaced: the flow returned on ANY `bg-` contact
         * without ever reaching LEVANT. That was correct when the browser owned
         * the decision; it is wrong now, and quietly — an account whose mailbox
         * exists only on Starlink is one LEVANT is not counting, and every later
         * capacity number under-counts that mailbox.
         *
         * Order is the fix, so order is the assertion.
         */
        $ops = $this->entry('ops/ops.js');

        // 2026-11-20: one flow decides for every surface, executed by
        // ops-billing-replacement.mjs ("Add Billing with no company contact",
        // "same-day mailbox that is not LEVANT's"). Structurally: the only
        // decision before LEVANT is asked is Sync's — roles on the single
        // right-day contact, or "none here" — and nothing is created, deleted
        // or committed before the allocation.
        $flow = $this->entry('ops/billing-replacement.js');
        $syncOnly = mb_strpos($flow, "if (mode === 'sync') {");
        $allocate = mb_strpos($flow, 'const allocated = await io.allocate(billingDay);');
        $this->assertIsInt($syncOnly);
        $this->assertIsInt($allocate);
        $this->assertLessThan($allocate, $syncOnly);
        foreach (['io.create(', 'io.remove(', 'io.commit(', 'io.guard.write('] as $write) {
            $at = mb_strpos($flow, $write);
            $this->assertIsInt($at, $write);
            $this->assertLessThan($at, $allocate, "{$write} can run before LEVANT names the mailbox");
        }
        $this->assertStringNotContainsString('decideBilling(', $ops);

        // And the old shortcut is gone outright.
        $this->assertStringNotContainsString('hasBgContact', $ops);
        $this->assertStringNotContainsString('existingBg', $ops);
    }

    public function test_a_mismatch_releases_the_reservation_and_writes_nothing(): void
    {
        $ops = $this->entry('ops/ops.js');

        // 2026-11-20: only a SAME-day mailbox reaches the dialog (a wrong-day
        // one is replaced). Keep and cancel give the slot back and write
        // nothing; «تغيير» runs the one flow again, as executed by
        // ops-billing-integration.mjs.
        $branch = mb_strpos($ops, 'if (result.state === "mismatch_same_day") {');
        $this->assertIsInt($branch);
        $end = mb_strpos($ops, 'throw err;', $branch);
        $this->assertIsInt($end);

        $handler = mb_substr($ops, $branch, $end - $branch);
        $keepAndCancel = mb_substr($handler, (int) mb_strpos($handler, '} else if (choice === "keep") {'));

        $this->assertStringContainsString('io.release(result.reservationId', $keepAndCancel, 'a mismatch keeps holding a slot');
        $this->assertStringContainsString("await io.account();\n      if (choice === \"change\")", $handler, 'a stale dialog or a changed account must not continue the dialog action');
        $this->assertStringContainsString('replaceSameDay: result.sameDay', $handler);
        $this->assertStringNotContainsString('postBillingContact', $keepAndCancel, 'a mismatch creates a second contact');
        $this->assertStringNotContainsString('opsCommitBilling', $keepAndCancel, 'a mismatch writes to LEVANT');
        $this->assertStringNotContainsString('reconcile(', $keepAndCancel);
    }

    public function test_the_browser_never_proposes_a_mailbox_to_the_backend(): void
    {
        // The hard boundary, checked from the client side too: no outbound
        // payload anywhere in the extension names a billing account.
        foreach (['ops/ops.js', 'background.js'] as $file) {
            $source = $this->entry($file);
            $this->assertStringNotContainsString('billing_account:', $source, $file.' proposes a mailbox');
        }
    }

    // ---- Execute All ---------------------------------------------------------

    public function test_execute_all_does_not_send_when_billing_fails(): void
    {
        $ops = $this->entry('ops/ops.js');

        $this->assertStringContainsString('if (!billingOk) {', $ops);
        // 0.23.1: a pending commit an earlier run left is its own reason — this
        // account's billing was not read, which is not the same as it failing.
        $this->assertStringContainsString('telegramFailure = billingRecovered ? "لم يُفحص حساب الفوترة لهذا الحساب" : "فشل حساب الفوترة";', $ops);
    }

    public function test_a_delivery_failure_after_successful_operations_keeps_its_own_state(): void
    {
        /*
         * The one state where pressing the button again repeats work that
         * already succeeded. It must not collapse into a generic partial
         * failure — the report is on the clipboard and pasting it is the retry.
         */
        $ops = $this->entry('ops/ops.js');

        $this->assertStringContainsString('⚠️ تم التنفيذ — لم يُرسل', $ops);
        $this->assertStringContainsString('لا تُعد الضغط', $ops);
    }

    // ---- the login accelerator ----------------------------------------------

    public function test_the_login_accelerator_ships_and_stays_single_fire(): void
    {
        $inject = $this->entry('inject.js');

        // The guard that keeps it firing once per page, and the 15-second
        // marker the content script reads to finish the redirect.
        $this->assertStringContainsString('__slrcLoginInterceptorLoaded', $inject);
        $this->assertStringContainsString('__slrcAccountHomeRedirectUntil', $inject);
        $this->assertStringContainsString('sessionStorage', $inject);

        // The response body is not consumed — reading it would break the page's
        // own handling of the sign-in response.
        $this->assertStringNotContainsString('res.json()', $inject);
        $this->assertStringNotContainsString('res.text()', $inject);
        $this->assertContains('inject.js', $this->manifest()['web_accessible_resources'][0]['resources']);
    }

    // ---- direct LEVANT sync --------------------------------------------------

    /**
     * The snapshot builder and the result renderer, executed rather than read.
     *
     * The builder is a field mapping plus the "failed is not empty"
     * distinction; the renderer is what an employee reads. Both stay green
     * under structural assertions while being wrong.
     */
    public function test_the_snapshot_builder_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-provider-snapshot.mjs', 'the provider snapshot builder is wrong');
    }

    public function test_the_sync_result_rendering_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-sync-result.mjs', 'the sync result rendering is wrong');
    }

    public function test_the_inventory_report_builder_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-inventory-report.mjs', 'the inventory report builder is wrong');
    }

    /**
     * «تقرير الجرد»'s builder is PURE — it is handed read functions and never
     * fetches, names a method, or reaches a browser-extension API or the
     * worker. Everything that touches the network stays in ops.js, which is
     * held to its read-only door set above. A write smuggled into the builder
     * would pass the behaviour harness and still be wrong here.
     */
    public function test_the_inventory_report_module_is_pure_and_loaded_before_ops(): void
    {
        $module = $this->entry('ops/inventory-report.js');
        foreach (['fetch(', 'XMLHttpRequest', 'method', 'chrome.', 'sendMessage', 'customer-last-read-date'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $module, "the inventory builder can do more than shape reads: {$forbidden}");
        }

        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }
        $this->assertIsArray($scripts, 'no content script entry loads ops/ops.js');
        $this->assertContains('ops/inventory-report.js', $scripts);
        $this->assertLessThan(
            array_search('ops/ops.js', $scripts, true),
            array_search('ops/inventory-report.js', $scripts, true),
            'inventory-report.js must load BEFORE ops.js, which calls it',
        );
    }

    /**
     * The subscription/data-block evidence builder behaves: a base Product ID
     * is never a unique allowance, the nominal recurring total comes from the
     * blocks (two 50 GB → 100 GB; one 500 GB → 500 GB), prorated current-cycle
     * and one-time top-ups stay out of the recurring total, registration
     * country is never guessed, and unknown stays unknown.
     */
    public function test_the_subscription_evidence_builder_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-subscription-evidence.mjs', 'the subscription evidence builder is wrong');
    }

    /**
     * The evidence module is PURE — it derives from payloads it is handed and
     * never fetches, names a method, or reaches a browser-extension API. Every
     * network read stays in ops.js (held to its read-only door set above). It
     * must load before inventory-report.js, which calls it, and before ops.js.
     */
    public function test_the_subscription_evidence_module_is_pure_and_loaded_before_the_report(): void
    {
        $module = $this->entry('ops/subscription-evidence.js');
        foreach (['fetch(', 'XMLHttpRequest', 'method', 'chrome.', 'sendMessage'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $module, "the evidence builder can do more than derive: {$forbidden}");
        }

        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }
        $this->assertIsArray($scripts, 'no content script entry loads ops/ops.js');
        $this->assertContains('ops/subscription-evidence.js', $scripts);
        $this->assertLessThan(
            array_search('ops/inventory-report.js', $scripts, true),
            array_search('ops/subscription-evidence.js', $scripts, true),
            'subscription-evidence.js must load BEFORE inventory-report.js, which calls it',
        );
    }

    /**
     * «تشخيص الحساب»'s classifier and collector behave, on the three real cases
     * (M1951, 1359, 1358) and the partial / stale / multi-line edges.
     */
    public function test_the_diagnostics_report_builder_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-diagnostics.mjs', 'the diagnostics report builder is wrong');
    }

    /**
     * «تشخيص الحساب»'s builder is PURE, exactly like «تقرير الجرد»: handed read
     * functions, it never fetches, names a verb, or reaches a browser-extension
     * API. Every read stays in ops.js, held to its read-only door set (the
     * global fetch/signal counts above). It reuses the panel's Starlink parsers
     * and loads after them and before ops.js.
     */
    public function test_the_diagnostics_report_module_is_pure_and_loaded_before_ops(): void
    {
        $module = $this->entry('ops/diagnostics-report.js');
        foreach (['fetch(', 'XMLHttpRequest', 'method', 'chrome.', 'sendMessage', 'customer-last-read-date'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $module, "the diagnostics builder can do more than shape reads: {$forbidden}");
        }

        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }
        $this->assertIsArray($scripts, 'no content script entry loads ops/ops.js');
        $this->assertContains('ops/diagnostics-report.js', $scripts);
        $this->assertLessThan(
            array_search('ops/ops.js', $scripts, true),
            array_search('ops/diagnostics-report.js', $scripts, true),
            'diagnostics-report.js must load BEFORE ops.js, which calls it',
        );
        // It shares the Starlink parsers with the panel, so provider-reads.js
        // must be loaded before it.
        $this->assertLessThan(
            array_search('ops/diagnostics-report.js', $scripts, true),
            array_search('ops/provider-reads.js', $scripts, true),
            'provider-reads.js must load before the diagnostics builder that reuses its parsers',
        );

        // The one diagnostics action is registered once, bound to its reader,
        // and it is a READ in the catalog — never a write door.
        $ops = $this->entry('ops/ops.js');
        $this->assertSame(1, substr_count($ops, 'actions.register("ops.diagnostics"'));
        $this->assertSame(1, substr_count($ops, 'const runDiagnosticsAction = async'));
        $this->assertStringContainsString('execute: runDiagnosticsAction,', $ops);
        $this->assertStringContainsString("id: 'ops.diagnostics'", $this->entry('ops/action-catalog.js'));
        // It collects through the same reader functions as the inventory report
        // (the GETs and the one telemetry cache query); it opens no door of its
        // own. The global fetch/signal counts stay 8 and 4.
        $run = $this->functionBody($ops, 'const runDiagnosticsAction = async (ctx) => {');
        $this->assertStringContainsString('OPS_DIAGNOSTICS.collect(', $run);
        $this->assertStringContainsString('getTelemetry: (deviceIds) => queryTelemetry(deviceIds),', $run);
        $this->assertStringNotContainsString('fetch(', $run);
    }

    public function test_the_sync_modules_are_shipped_and_loaded_before_their_callers(): void
    {
        $names = $this->entryNames();
        $this->assertContains('ops/provider-snapshot.js', $names);
        $this->assertContains('ops/sync-result.js', $names);

        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }
        $this->assertIsArray($scripts);

        $at = static fn (string $file): int|false => array_search($file, $scripts, true);

        // The snapshot builder calls both parsers; ops.js calls both modules;
        // the renderer reads the strings.
        $this->assertLessThan($at('ops/provider-snapshot.js'), $at('ops/device-identity.js'));
        $this->assertLessThan($at('ops/provider-snapshot.js'), $at('ops/account-context.js'));
        $this->assertLessThan($at('ops/sync-result.js'), $at('strings.js'));
        $this->assertLessThan($at('ops/ops.js'), $at('ops/provider-snapshot.js'));
        $this->assertLessThan($at('ops/ops.js'), $at('ops/sync-result.js'));
    }

    /**
     * «مزامنة LEVANT» reads Starlink and writes to LEVANT, and to nothing else.
     *
     * Structural, not a UI promise: the snapshot module is handed a GET
     * function and never names a method, and the sync path calls none of the
     * provider writes. It is the retry for a run whose Starlink operations
     * already landed, so a provider write on it would repeat them.
     */
    public function test_the_standalone_sync_path_can_only_read_starlink(): void
    {
        $module = $this->entry('ops/provider-snapshot.js');
        foreach (['fetch(', 'XMLHttpRequest', 'method', 'chrome.', 'sendMessage'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $module, "the snapshot module can do more than read: {$forbidden}");
        }

        $ops = $this->entry('ops/ops.js');
        $sync = $this->functionBody($ops, 'const runProviderSync = async ({ fresh, correlationId = null, serviceLineId = null, lineAccount = false, lease = null, reviewedUpgradeConfirmation = null }) => {');
        $this->assertStringContainsString('OPS_PROVIDER_SNAPSHOT.collect(', $sync);
        $this->assertStringContainsString('get: apiGet,', $sync);
        $this->assertStringContainsString('getServiceLine: fetchServiceLine,', $sync);
        $this->assertStringContainsString('await ops("opsProviderSync"', $sync);

        // The «مزامنة LEVANT» action — menu, shortcut and panel alike since 0.9.0.
        $button = $this->functionBody($ops, 'const runSyncAction = async (ctx) => {');
        $this->assertStringContainsString('await runProviderSync({ fresh: false })', $button);

        foreach ([$sync, $button] as $region) {
            foreach ([
                'postBillingContact', 'updateDataSharingPreference', 'pauseSubscription', 'runBillingFlow',
                'runDataSharingFlow', 'sendReport', 'opsReserveBilling', 'opsCommitBilling', 'opsReleaseBilling',
                'opsSendReport', 'fetch(', 'method:',
            ] as $write) {
                $this->assertStringNotContainsString($write, $region, "the sync path reaches a write: {$write}");
            }
        }

        // The reader it is handed is a GET and nothing else.
        $get = $this->functionBody($ops, 'const apiGet = async (url) => {');
        $this->assertStringContainsString('method: "GET"', $get);

        /*
         * And no unproven provider write was added anywhere in this file: the
         * proven set is the logout DELETE, the pause DELETE, the data-sharing
         * PUT, the billing-contact POST and — since 0.7.0 — the reactivation
         * POST captured on 2026-09-27. A guessed contact replace or delete, the
         * paused-line resume or a plan change would change these counts.
         * The third POST (0.10.0) is not a write: Starlink's telemetry CACHE
         * query, shown to be a read before it was used and pinned to one
         * door in test_the_workspace_shows_no_payment_detail_and_writes_nothing.
         * The fourth POST (0.13.0) is not a write either: the «تقرير الجرد»
         * ticket-LIST query, which Starlink exposes only as a POST. It reads a
         * page of tickets and changes nothing — the ticket read/unread marker
         * is a SEPARATE `PUT …/customer-last-read-date` this file never sends
         * (asserted below). Each read-only POST is pinned to its own one door.
         * The second PUT (0.23.0) is the billing contact's roles,
         * `…/contacts/{contactId}/access`, proven on M1864 on 2026-11-16 through
         * Starlink's own page with the owner's authorization; it sends only the
         * planned payload (test_the_billing_contact_gets_billing_and_technical…).
         */
        $this->assertSame(2, substr_count($ops, 'method: "DELETE"'));
        $this->assertSame(2, substr_count($ops, 'method: "PUT"'));
        $this->assertSame(4, substr_count($ops, 'method: "POST"'));
        $this->assertSame(1, substr_count($this->functionBody($ops, 'const queryTelemetry = async (deviceIds) => {'), 'method: "POST"'));
        $this->assertSame(1, substr_count($this->functionBody($ops, 'const queryTickets = async (pageIndex, limit) => {'), 'method: "POST"'));
        // The ticket read/unread mutation is never sent — reading a ticket for
        // the report must not mark it read.
        $this->assertStringNotContainsString('customer-last-read-date', $ops);
        $this->assertStringNotContainsString('method: "PATCH"', $ops);
    }

    /**
     * Every READ of Starlink ends, and so does the sign-out's session DELETE;
     * no write is ever abandoned.
     *
     * 0.13.0 awaited each of these with no bound. A request a freshly
     * signed-in session never answered held LEVANT's first read — every
     * account action disabled, «Starlink still loading» — kept the inventory
     * report from starting, and left the sign-out waiting on its DELETE, until
     * the socket gave up minutes later (Hermes inventory 258 and 260,
     * 2026-10-26). The browser cases in ops-overlay-browser.mjs prove the
     * behaviour; this pins every call site, so a new read cannot arrive without
     * a bound. A WRITE keeps none: an abandoned write is not a failure but an
     * unknown outcome, and a bound would invite a retry that writes twice.
     */
    public function test_every_starlink_read_and_the_sign_out_end_and_no_write_is_abandoned(): void
    {
        $ops = $this->entry('ops/ops.js');

        // The values and the helper, not only the call sites: a bound that
        // never fires (a helper returning undefined, a timeout of hours) would
        // leave every call site below unchanged.
        $this->assertStringContainsString('const STARLINK_READ_TIMEOUT_MS = 10000;', $ops);
        $this->assertStringContainsString('const starlinkReadSignal = () => AbortSignal.timeout(STARLINK_READ_TIMEOUT_MS);', $ops);
        $this->assertStringContainsString('const SIGN_OUT_TIMEOUT_MS = 8000;', $ops);
        foreach ([
            'const apiGet = async (url) => {',
            'const queryTickets = async (pageIndex, limit) => {',
            'const queryTelemetry = async (deviceIds) => {',
        ] as $read) {
            $this->assertStringContainsString('signal: starlinkReadSignal()', $this->functionBody($ops, $read), $read);
        }
        $logout = $this->functionBody($ops, 'const runLogoutAction = async () => {');
        $this->assertStringContainsString('signal: AbortSignal.timeout(SIGN_OUT_TIMEOUT_MS)', $logout);
        // The sign-out claims nothing: whether the session ended is what the
        // page then shows. No toast, no operation report, no LEVANT call says
        // "signed out" for a request that may never have reached Starlink.
        foreach (['showToast', 'reportOperation', 'chrome.runtime', 'sendMessage'] as $claim) {
            $this->assertStringNotContainsString($claim, $logout, $claim);
        }

        foreach ([
            'const postBillingContact = async (email) => {',
            'const updateDataSharingPreference = async () => {',
            'const pauseSubscription = async (sl) => {',
            'const sendReactivation = async (request) => {',
            'const putBillingContactRoles = async (contactId, payload) => {',
        ] as $write) {
            $this->assertStringNotContainsString('signal', $this->functionBody($ops, $write), $write.' must never be abandoned');
        }
        // The contact delete (2026-11-20) lives in the flow module, unbounded too.
        $this->assertStringNotContainsString('signal', $this->functionBody($this->entry('ops/billing-replacement.js'), 'async function deleteContact(fetcher, subjectId) {'));
        $this->assertStringContainsString('OPS_BILLING_REPLACEMENT.deleteContact(fetch, subjectId)', $ops);

        // Every fetch in the file is one of those ten: four reads (the fourth,
        // 2026-11-20, the billing flow's cache-bypassing read), the sign-out
        // and five writes (the fifth, 0.23.0, the contact's roles).
        $this->assertSame(10, substr_count($ops, 'fetch('));
        $this->assertSame(5, substr_count($ops, 'signal: '));
        $this->assertStringContainsString('signal: starlinkReadSignal()', $this->functionBody($ops, 'const apiGetFresh = async (url) => {'));

        // The mail helper's own signed-in-user read is shared by every caller
        // through one in-flight promise: unbounded, one stalled request froze it.
        $this->assertStringContainsString('signal: AbortSignal.timeout(', $this->functionBody($this->entry('content.js'), 'async function detectAccountEmail() {'));
    }

    public function test_the_sync_reaches_levent_only_through_the_worker(): void
    {
        $path = '/api/starlink/operations/provider-sync';
        $this->assertStringNotContainsString($path, $this->entry('ops/ops.js'));
        $this->assertStringContainsString($path, $this->entry('background.js'));
    }

    /**
     * The worker rebuilds the snapshot key by key, so a page cannot add a
     * value the server derives — the number, the device type, the plan value,
     * the status. The server refuses those; this keeps them from leaving.
     */
    public function test_the_worker_rebuilds_the_snapshot_without_derived_values(): void
    {
        $background = $this->entry('background.js');

        $handler = $this->functionBody($background, 'async function handleOpsProviderSync({ snapshot, autoSync, reviewedUpgradeConfirmation }) {');
        $this->assertStringContainsString('const body = opsSnapshotBody(snapshot);', $handler);
        // The REBUILT body is what is sent — calling the rebuild and then
        // forwarding the page's object would pass the line above.
        // `settings` is null for a manual sync; an automatic one sends with the
        // token of the pairing its lease was checked against (2026-09-28).
        $this->assertStringContainsString("opsRequest('POST', '/api/starlink/operations/provider-sync', body, settings)", $handler);
        // The parameter, and its one use: the rebuild.
        $this->assertSame(2, substr_count($handler, 'snapshot'), 'the page\'s snapshot is used for more than the rebuild');

        // The rebuild lives in opsSnapshotEvidence (0.10.10): a sync sends it
        // with its ids, the panel's account-context alone. Both are checked,
        // so moving the rebuild cannot leave this guard looking at nothing.
        $body = $this->functionBody($background, 'function opsSnapshotBody(snapshot) {');
        $evidence = $this->functionBody($background, 'function opsSnapshotEvidence(snapshot) {');
        $this->assertStringContainsString('const evidence = opsSnapshotEvidence(s);', $body);
        $this->assertStringContainsString('service_line: line ? {', $evidence, 'the guard below would read nothing');
        foreach ([
            'account_number', 'device_type', 'service_status', 'financial_value_amount', 'financial_status',
            'provider_alias', 'classification_id', 'entity_id', 'distribution_place_id', 'allocation_status',
            'billing_account', 'outcome',
        ] as $derived) {
            $this->assertStringNotContainsString($derived, $body, "the worker forwards a derived value: {$derived}");
            $this->assertStringNotContainsString($derived, $evidence, "the worker forwards a derived value: {$derived}");
        }
        $this->assertStringNotContainsString('...s', $body, 'the worker spreads the page\'s object instead of rebuilding it');
        $this->assertStringNotContainsString('...s', $evidence, 'the worker spreads the page\'s object instead of rebuilding it');
    }

    /** Every answer the server can give has a sentence; none reaches the page as a code. */
    public function test_every_server_outcome_and_warning_has_arabic_copy(): void
    {
        $strings = $this->entry('strings.js');

        $outcomes = (new \ReflectionClass(ProviderSyncOutcome::class))->getConstants();
        foreach ($outcomes as $name => $value) {
            // Arrays are the groupings; the internal outcome is never sent.
            if (! is_string($value) || $value === ProviderSyncOutcome::ACCOUNT_OUTSIDE_ACCESS) {
                continue;
            }
            if (in_array($value, ['exact_match', 'safe_provider_update'], true)) {
                continue;
            }
            $this->assertStringContainsString("ops_sync_{$value}:", $strings, "no Arabic for the outcome {$name}");
        }

        $warnings = [];
        foreach ([
            ProviderEvidenceInterpreter::class,
            ProviderReconciler::class,
            ProviderSyncService::class,
        ] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                if (str_starts_with($name, 'WARN_')) {
                    $warnings[] = $value;
                }
            }
        }
        $this->assertNotEmpty($warnings, 'no warning constants found — the check would pass vacuously');

        // Every column a live sync writes can reach the operator as a change
        // line, labelled — `payment_date` once reached it as its raw key.
        $this->assertNotEmpty(ProviderConvergence::SYNCED_COLUMNS);
        foreach (ProviderConvergence::SYNCED_COLUMNS as $column) {
            $this->assertStringContainsString("ops_sync_field_{$column}:", $strings, "no Arabic for the synced field {$column}");
        }
        foreach ($warnings as $warning) {
            $this->assertStringContainsString("ops_sync_warn_{$warning}:", $strings, "no Arabic for the warning {$warning}");
        }
    }

    /**
     * Execute All syncs from a FRESH read, after billing and data sharing and
     * before the report, and a failed sync is its own final state.
     */
    public function test_execute_all_syncs_after_the_provider_operations(): void
    {
        $ops = $this->entry('ops/ops.js');
        // The run itself; since 0.23.1 runExecuteAllAction only wraps it in
        // its evidence (test_execute_all_leaves_evidence_and_changes_nothing_it_does).
        $all = $this->functionBody($ops, 'const runExecuteAll = async (ctx) => {');

        $ds = mb_strpos($all, 'await runDataSharingFlow()');
        // Since 0.8.2 the sync is the durable post-operation one: a sync that
        // cannot run now is kept and retried, and never repeats the operations.
        $sync = mb_strpos($all, 'await requestAutoSync(line, null)');
        $report = mb_strpos($all, 'report = await buildReport()');
        $this->assertIsInt($ds);
        $this->assertIsInt($sync);
        $this->assertIsInt($report);
        $this->assertLessThan($sync, $ds, 'the sync reads Starlink before the provider operations finished');
        $this->assertLessThan($report, $sync);

        // The operations landed: never ask for Execute All again. A sync LEVANT
        // could not take now is queued and retried by itself (0.8.2); only a
        // refusal it would repeat is a failure.
        $this->assertStringContainsString('⚠️ تم التنفيذ — لم تتم المزامنة', $all);
        $this->assertStringContainsString('EXT_STRINGS.ops_all_sync_failed', $all);
        $this->assertStringContainsString('EXT_STRINGS.ops_all_sync_queued', $all);
        $this->assertStringContainsString('لا تُعد «تنفيذ الكل»', $this->entry('strings.js'));

        // The report still goes while the server wants it, and only then.
        $this->assertStringContainsString('caps.fullTelegram === false', $all);
    }

    public function test_the_pending_sync_record_is_written_before_the_request(): void
    {
        $ops = $this->entry('ops/ops.js');
        $sync = $this->functionBody($ops, 'const runProviderSync = async ({ fresh, correlationId = null, serviceLineId = null, lineAccount = false, lease = null, reviewedUpgradeConfirmation = null }) => {');

        $write = mb_strpos($sync, 'await writeSyncPending(');
        $send = mb_strpos($sync, 'await ops("opsProviderSync"');
        $this->assertIsInt($write);
        $this->assertIsInt($send);
        $this->assertLessThan($send, $write, 'the retry record is written after the request it protects');

        // Kept only while the answer is uncertain.
        $this->assertStringContainsString('if (!OPS_SYNC_RESULT.isUncertain(res)) await clearSyncPending();', $sync);
    }

    /**
     * Billing names the account by the company login, and KEEP is a real
     * choice while CHANGE is shown and never faked.
     */
    public function test_billing_names_the_account_by_the_login_and_change_is_never_faked(): void
    {
        $ops = $this->entry('ops/ops.js');
        $billing = $this->functionBody($ops, 'const runBillingFlowLocked = async () => {');
        $context = $this->functionBody($ops, 'const billingContextNow = async () => {');

        $this->assertStringContainsString('OPS_PROVIDER_SNAPSHOT.collectAliasEvidence(apiGet)', $context);
        $this->assertStringContainsString('aliasEvidence: logins.evidence,', $context);
        $this->assertLessThan(mb_strpos($billing, 'OPS_BILLING_REPLACEMENT.reconcile('), mb_strpos($billing, 'await billingContextNow()'));
        $this->assertStringContainsString('aliasEvidence: context.aliasEvidence, billingDay', $this->functionBody($ops, 'const billingIo = (context, correlationId) => {'));

        $mismatch = mb_substr($billing, (int) mb_strpos($billing, 'if (result.state === "mismatch_same_day") {'));
        $ask = mb_strpos($mismatch, 'await askBillingMismatch(');
        $release = mb_strpos($mismatch, 'io.release(');
        $this->assertIsInt($ask);
        $this->assertLessThan($release, $ask, 'the slot is released before the employee chose');
        $this->assertStringContainsString('io.release(result.reservationId, "keep_starlink_mailbox")', $mismatch);

        /*
         * «تغيير» was disabled (`BILLING_CONTACT_REPLACEMENT.supported`) while
         * the replacement was unproven; since 2026-11-20 it is the one flow
         * itself, success only on a final read (ops-billing-replacement.mjs) —
         * never faked by a toast. The gate is gone so it cannot drift back.
         */
        $this->assertStringNotContainsString('BILLING_CONTACT_REPLACEMENT', $ops);
        $this->assertStringNotContainsString('change.disabled', $ops);
        // …and replaces exactly the contacts the person was shown (review 2026-11-20).
        $this->assertStringContainsString('result = await OPS_BILLING_REPLACEMENT.reconcile(io, { mode: "billing", replaceSameDay: result.sameDay });', $billing);

        $background = $this->entry('background.js');
        $this->assertStringContainsString('body.alias_evidence = aliases;', $background);
        $this->assertStringContainsString("const OPS_RELEASE_REASONS = new Set(['keep_starlink_mailbox', 'provider_write_failed']);", $background);
    }

    // ---- reactivation -----------------------------------------------------------

    /**
     * The one proven reactivation, and every state that is refused — executed.
     * The fixture is the line captured as a human reactivated it.
     */
    public function test_the_reactivation_rules_behave(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-reactivation.mjs', 'the reactivation rules are wrong');
        $this->assertHarnessPasses('tests/Support/ops-line-state.mjs', 'the line-state classifier is wrong');
    }

    public function test_the_reactivation_modules_are_shipped_pure_and_loaded_before_ops(): void
    {
        $scripts = null;
        foreach ($this->manifest()['content_scripts'] as $entry) {
            if (in_array('ops/ops.js', $entry['js'], true)) {
                $scripts = $entry['js'];
            }
        }
        $this->assertIsArray($scripts);
        $at = static fn (string $file): int|false => array_search($file, $scripts, true);

        foreach (['ops/line-state.js', 'ops/reactivation.js', 'ops/operation-events.js', 'ops/reactivation-flow.js', 'ops/post-operation-sync.js'] as $module) {
            $this->assertIsInt($at($module), "{$module} is not loaded");
            $this->assertLessThan($at('ops/ops.js'), $at($module));

            // Rules, not requests: whatever writes to Starlink is in ops.js,
            // where the method counts above can see it.
            $source = $this->entry($module);
            foreach (['fetch(', 'XMLHttpRequest', 'chrome.', 'sendMessage', 'method:'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "{$module} can do more than decide: {$forbidden}");
            }
        }
    }

    /**
     * Only the proven request — schedule=false, body {} — for a plan the rules
     * produced, confirmed first, RE-CHECKED on a fresh read, sent once, never
     * retried.
     *
     * 0.7.0 pinned the product to the line's own (`plan.productId`); 0.8.0
     * added the Standby path, whose product is the employee's choice among the
     * `targets` evaluateStandby() returned. The final review then found the
     * write was made on the read the dialog had been built from, minutes old,
     * so the sequence moved out of ops.js into `ops/reactivation-flow.js`,
     * where `ops-reactivation-flow.mjs` executes it: the request now comes
     * ONLY from preflight() on a read taken after Confirm. These pins follow
     * the code there; the behaviour is proven by the harness below them.
     */
    public function test_reactivation_sends_only_the_proven_request_once_after_confirmation(): void
    {
        $module = $this->entry('ops/reactivation.js');
        $this->assertStringContainsString("'/update?schedule=false'", $module);
        $this->assertStringContainsString("body: '{}'", $module);
        $this->assertStringNotContainsString('schedule=true', $module);
        // The only request preflight hands back is built from the FRESH read.
        $preflight = $this->functionBody($module, 'function preflight(pending, fresh, now) {');
        $this->assertSame(1, substr_count($preflight, 'buildUpdateRequest('));
        $this->assertStringContainsString('const request = buildUpdateRequest(reference, choice.productId);', $preflight);

        $ops = $this->entry('ops/ops.js');
        // No resume, no scheduled update and no plan change anywhere in the menu.
        foreach (['/resume', 'schedule=true', 'changePlan'] as $unproven) {
            $this->assertStringNotContainsString($unproven, $ops, "an unproven or unwanted Starlink write is reachable: {$unproven}");
        }
        // One place writes, and the flow reaches it only as `io.send`.
        $this->assertSame(1, substr_count($ops, 'fetch(request.path'));
        $adapter = $this->functionBody($ops, 'const runReactivationFlow = async (progress) => {');
        $this->assertStringContainsString('send: sendReactivation,', $adapter);
        $this->assertStringContainsString('readState: () => readReactivationState(sl),', $adapter);

        $flow = $this->functionBody($this->entry('ops/reactivation-flow.js'), 'async function run(io) {');
        $this->assertSame(1, substr_count($flow, 'io.send('), 'the reactivation is sent more than once');
        $this->assertSame(0, substr_count($flow, 'buildUpdateRequest('), 'the flow builds a request preflight did not approve');
        // The choice is the rules' own, never free input: an ended line's own
        // plan, a Standby line's ONE target — LEVANT's package (0.10.6).
        $this->assertStringContainsString('choices = [evaluation.target];', $flow);
        $this->assertStringContainsString('choices = [evaluation.plan];', $flow);
        $this->assertStringNotContainsString('evaluation.targets', $flow, 'the employee is offered a choice of package again');
        // An ended line that is not offered its plan is sent to Standby by hand.
        $this->assertStringContainsString("'use_standby'", $flow);

        $ask = mb_strpos($flow, 'await io.confirm({ state, choices, fromStandby, changed: null, storedPackage })');
        $reread = mb_strpos($flow, 'fresh = await io.readState();');
        // LEVANT's package is asked again on the read after Confirm, before the gate.
        $packagesAgain = mb_strpos($flow, 'if (path === X.PATH_STANDBY) fresh = { ...fresh, packages: await io.levantPackages(fresh) };');
        $this->assertIsInt($packagesAgain);
        $this->assertLessThan($packagesAgain, $reread);
        $this->assertLessThan(mb_strpos($flow, 'X.preflight('), $packagesAgain);
        $gate = mb_strpos($flow, 'X.preflight(');
        $approved = mb_strpos($flow, 'request = pre.request;');
        $guard = mb_strpos($flow, 'await io.setGuard(true);');
        $send = mb_strpos($flow, 'await io.send(request);');
        foreach ([$ask, $reread, $gate, $approved, $guard, $send] as $at) {
            $this->assertIsInt($at);
        }
        $this->assertLessThan($reread, $ask, 'the fresh read is taken before the employee confirmed');
        $this->assertLessThan($gate, $reread);
        $this->assertLessThan($guard, $approved, 'the guard is written for a request the gate did not approve');
        $this->assertLessThan($send, $guard, 'the retry guard is written after the request it protects');

        // A fresh sync, with the correlation, only after the read-back proved it.
        $verified = mb_strpos($flow, 'result: OPS.RESULTS.SUCCESS');
        $sync = mb_strpos($flow, 'await io.sync(correlationId)');
        $this->assertIsInt($verified);
        $this->assertIsInt($sync);
        $this->assertLessThan($sync, $verified);

        // Never one click, and never a plan the rules did not decide: since
        // 0.10.6 a Standby line's plan is LEVANT's package, so the dialog
        // has one plan on both paths and no picker (a picker is how 100 GB
        // could come back Unlimited).
        $dialog = $this->functionBody($ops, 'const askReactivation = ({ facts, choices, fromStandby, changed, storedPackage }) =>');
        $this->assertStringContainsString('confirm.disabled = true;', $dialog);
        $this->assertStringContainsString('confirm.disabled = !tick.checked;', $dialog);
        // ...and only a person's click confirms it (0.9.0): a script on the
        // page can click a light-DOM button.
        $this->assertStringContainsString('if (e.isTrusted && tick.checked) finish(selected);', $dialog);
        $this->assertStringContainsString('const selected = choices[0];', $dialog);
        $this->assertStringNotContainsString('radio', $dialog, 'the employee is asked to choose a package again');
        // A Standby dialog says what it was and what it becomes.
        $this->assertStringContainsString('row(box, EXT_STRINGS.ops_reactivate_package_before, EXT_STRINGS["overlay_package_" + storedPackage]);', $dialog);
        // ...in a NEW dialog: the acknowledgement is created unticked every time.
        $this->assertStringContainsString('tick.type = "checkbox";', $dialog);
        $this->assertStringNotContainsString('tick.checked = true', $dialog);
        $this->assertStringContainsString('EXT_STRINGS.ops_reactivate_price_changed', $dialog);
        $this->assertStringContainsString('slrc-modal-warning', $dialog);
        // Every component of the price is on screen, credits included.
        foreach (['ops_reactivate_due_now', 'ops_reactivate_charge_line', 'ops_reactivate_credit_line', 'ops_reactivate_effective_now', 'ops_reactivate_surcharge', 'ops_reactivate_recurring', 'ops_reactivate_effective'] as $shown) {
            $this->assertStringContainsString("EXT_STRINGS.{$shown}", $dialog);
        }
    }

    /**
     * The sequence, executed: a line that changed while the dialog was open
     * gets no write, a changed figure gets a new confirmation and no write
     * until it has one, and an unchanged line gets exactly one.
     */
    public function test_the_final_pre_write_gate_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-reactivation-flow.mjs', 'the reactivation sequence is wrong');
    }

    /**
     * Which LEVANT package a Starlink product IS is the SERVER's word for the
     * read — `provider_plan` and `offered_plans`, both
     * `ProviderPlanValue::packageForSubscription()` — for every write that
     * picks a product. The extension held tables of captured `cy-` ids
     * (`PLAN_PACKAGES`, `SUPPORTED_PLANS`, `STANDBY_PRODUCT_ID`) until 0.10.7:
     * M1696's `gr-` catalogue was refused as «not in Standby» by one, and every
     * `gr-` plan change as an unsupported plan by another. No such table may
     * come back, and no catalogue's product id may decide anything in the
     * rules — a new catalogue must need no extension change at all.
     */
    public function test_no_client_table_names_a_product_s_package(): void
    {
        $reactivation = $this->entry('ops/reactivation.js');
        $planChange = $this->entry('ops/plan-change.js');
        foreach (['PLAN_PACKAGES = ', 'SUPPORTED_PLANS = ', 'STANDBY_PRODUCT_ID = ', 'standby-mode\''] as $table) {
            $this->assertStringNotContainsString($table, $reactivation, "reactivation.js holds a product table again: {$table}");
            $this->assertStringNotContainsString($table, $planChange, "plan-change.js holds a product table again: {$table}");
        }
        // No quoted catalogue id anywhere in the extension's code, in either
        // quote style — save the ops REPORT's two files, whose `cy-` rows
        // label a Telegram report line and decide no write and no state.
        $reportOnly = ['ops/ops.js', 'ops/report-values.js'];
        $scanned = 0;
        foreach (array_merge(glob(base_path('extension/*.js')), glob(base_path('extension/ops/*.js'))) as $file) {
            $relative = substr($file, strlen(base_path('extension/')));
            $source = (string) file_get_contents($file);
            if (in_array($relative, $reportOnly, true)) {
                // Even there, never a Standby id or a `gr-` one.
                $this->assertDoesNotMatchRegularExpression('/[\'"](?:gr-[a-z0-9-]+|cy-standby-mode)[\'"]/', $source, "{$relative} names a product by id");

                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/[\'"](?:cy|gr)-[a-z0-9-]+[\'"]/', $source, "{$relative} decides something by a catalogue product id");
            $scanned++;
        }
        $this->assertGreaterThan(20, $scanned, 'the scan read nothing');

        // The Standby target: LEVANT's naming and the one classifier.
        $standby = $this->functionBody($reactivation, 'function evaluateStandby(input) {');
        $this->assertStringContainsString('(offeredPlanOf(offered, productId) || {}).package === stored', $standby);
        $this->assertStringContainsString('L.fromProvider(sub, input.changeOptions)', $standby);
        // Recognised is not trusted (0.10.8): the one target of a write must
        // be named by an id the server knows — the ONE rule both writes share.
        $this->assertStringContainsString("const TRUSTED_PLAN_SOURCE = 'known_product_id';", $reactivation);
        $this->assertStringContainsString('const isTrustedForProviderWrite = (plan) => !!plan && plan.source === TRUSTED_PLAN_SOURCE;', $reactivation);
        $this->assertStringContainsString('else if (!isTrustedForProviderWrite(offeredPlanOf(offered, candidates[0].productResponse.productId))) refuse(R.PROVIDER_PRODUCT_NOT_TRUSTED);', $standby);
        // The plan change: the line's package and the target, both LEVANT's for THIS read.
        $evaluate = $this->functionBody($planChange, 'function evaluate(input) {');
        $this->assertStringContainsString('const packages = packagesOf(input.packages);', $evaluate);
        $this->assertStringContainsString('packages.currentProductId !== sub.productId', $evaluate);
        $this->assertStringContainsString('offeredPackage(packages.offered, response.productId) === request.target', $evaluate);
        // ... and BOTH must be named by an id the server knows.
        $this->assertStringContainsString("packages.currentSource === 'commercial_mapping'", $evaluate);
        $this->assertStringContainsString("const mappedForThisRequest = request.planId !== null && targetPlan && targetPlan.source === 'commercial_mapping'", $evaluate);
        $this->assertStringContainsString('if (!X.isTrustedForProviderWrite(targetPlan) && !mappedForThisRequest) refuse(R.PROVIDER_PRODUCT_NOT_TRUSTED);', $evaluate);
        $preflight = $this->functionBody($planChange, 'function preflight(pending, fresh) {');
        $this->assertStringContainsString('packages: fresh.packages', $preflight);
        // And the flow asks LEVANT for the naming of EVERY read, the fresh one included.
        $flow = $this->functionBody($this->entry('ops/plan-change-flow.js'), 'async function run(io) {');
        $this->assertSame(2, substr_count($flow, 'await io.levantPlans('));
    }

    /**
     * The server's naming is what the extension relies on, so the server must
     * name what the field has shown: both catalogues' two packages, and
     * nothing else — Standby, Residential, a fee and an unseen product are no
     * package (OperationsAccountContextTest pins `offered_plans` for the
     * same ids end to end).
     */
    public function test_the_server_names_both_catalogues_and_nothing_else(): void
    {
        foreach ([
            ['cy-consumer-subscription-roam-100-0526', 'Roam - 100 GB', '100gb'],
            ['cy-consumer-subscription-mini-mobile-regional-increased-0526', 'Roam - Unlimited', 'unlimited'],
            ['gr-consumer-subscription-roam-100-0526', 'التجوال - 100 غيغابايت', '100gb'],
            ['gr-consumer-subscription-mini-mobile-regional-increased-0526', 'التجوال - غير محدود', 'unlimited'],
            ['gr-standby-mode', 'وضع الاستعداد', null],
            ['cy-standby-mode', 'Standby Mode', null],
            ['gr-consumer-subscription-residential-100-mbps-0526', 'المنازل بسرعة 100 ميغابت في الثانية', null],
            ['gr-consumer-local-priority-terminal-access-fee', null, null],
            ['xx-consumer-subscription-mystery-0726', 'Mystery', null],
        ] as [$id, $description, $package]) {
            $this->assertSame($package, ProviderPlanValue::packageForSubscription($id, $description), $id);
        }
    }

    /** The rules and the sequence of «تغيير الباقة», executed. */
    public function test_the_plan_change_rules_and_sequence_behave(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-plan-change.mjs', 'the plan change is wrong');
    }

    /**
     * «تغيير الباقة» writes through the ONE proven update request and nothing
     * of its own: its modules cannot reach the network, ops.js hands its flow
     * the same send reactivation uses, and the flow sends once.
     */
    public function test_the_plan_change_has_no_write_of_its_own(): void
    {
        foreach (['ops/plan-change.js', 'ops/plan-change-flow.js'] as $file) {
            $source = $this->entry($file);
            // `/api/` as a string a module could request; its header comment names the captured path.
            foreach (['fetch(', 'XMLHttpRequest', 'sendMessage', 'chrome.', 'method:', "'/api/", '"/api/', '`/api/'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "{$file} reaches for {$forbidden}");
            }
        }
        $this->assertStringContainsString('const request = X.buildPlanChangeUpdateRequest(plan.subscriptionReferenceId, plan.targetProductId, plan.timing);', $this->entry('ops/plan-change.js'));

        $flow = $this->functionBody($this->entry('ops/plan-change-flow.js'), 'async function run(io) {');
        $this->assertSame(1, substr_count($flow, 'io.send('), 'the flow can send twice');
        // LEVANT is asked before the first read, and its CLAIM — the only
        // permission to write (0.10.5) — comes after the confirmation and
        // before the one write; no grant returns before it.
        $this->assertLessThan(mb_strpos($flow, 'io.readState()'), mb_strpos($flow, 'const gate = await io.levantRequest();'));
        // The claim names the two products the write is for, and LEVANT
        // checks each is an id it knows (0.10.8).
        $claim = mb_strpos($flow, "claim = await io.claim(approved, {\n        currentProductId: confirmed.currentProductId,\n        targetProductId: confirmed.targetProductId,");
        $this->assertIsInt($claim);
        $this->assertLessThan($claim, mb_strpos($flow, 'io.confirm('));
        $this->assertLessThan(mb_strpos($flow, 'io.send('), $claim);
        $this->assertStringContainsString("if (!claim || claim.state !== 'granted' || !claim.execution || typeof claim.execution.correlationId !== 'string') {", $flow);
        $this->assertSame(1, substr_count($flow, 'io.claim('), 'the flow can claim twice');
        // The correlation is the grant's; nothing mints one beside it.
        $this->assertStringContainsString('const correlationId = execution.correlationId;', $flow);
        $this->assertStringNotContainsString('newId', $flow);
        // This browser's key is best effort only.
        $this->assertStringContainsString("try {\n      await io.setGuard(true);\n    } catch {}", $flow);

        $ops = $this->entry('ops/ops.js');
        $adapter = $this->functionBody($ops, 'const runPlanChangeFlow = async (progress) => {');
        $this->assertStringContainsString('send: sendReactivation,', $adapter);
        $this->assertStringContainsString('effect: { kind: "plan_changed", proof: proof }', $adapter);
        $this->assertStringNotContainsString('fetch(', $adapter);
        // Nothing here finishes the Intake request: no worker call names one.
        $this->assertDoesNotMatchRegularExpression('/ops\("(?!opsAccountContext)/', $this->functionBody($ops, 'const planChangeRequest = async (sl) => {'));
        $this->assertStringContainsString('const res = await resolveLevantAccount(sl);', $ops);
        // The claim and the result go through the worker, which rebuilds them.
        $this->assertStringContainsString('claim: (request, products) => claimPlanChange(sl, request, products),', $adapter);
        $this->assertStringContainsString('result: reportPlanChangeResult,', $adapter);
        $background = $this->entry('background.js');
        $this->assertStringContainsString("opsRequest('POST', '/api/starlink/operations/plan-change/executions', {", $background);
        $this->assertStringContainsString('  opsPlanChangeClaim: handleOpsPlanChangeClaim,', $background);
        $this->assertStringNotContainsString('/plan-change/executions', $ops, 'the page reaches LEVANT directly');
        // The read-only follow-up proves by READING; it neither writes nor
        // settles the execution — a lapsed proof window releases nothing.
        foreach (['ops/post-operation-sync.js', 'auto-sync-queue.js'] as $file) {
            $this->assertStringNotContainsString('opsPlanChangeResult', $this->entry($file), "{$file} reports an execution result");
            $this->assertStringNotContainsString('/update', $this->entry($file), "{$file} can reach the update endpoint");
        }
    }

    /** The Priority rules and their sequence, on a simulated provider. */
    public function test_the_data_block_change_rules_and_sequence_behave(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-data-block-change.mjs', 'the data-block change is wrong');
    }

    /**
     * A Priority write (0.17.0) goes through the same door as every other
     * write: its rules build exactly the two paths read from Starlink's own
     * page and reach nothing; its flow claims once, after the confirmation,
     * and sends once, only when LEVANT's grant is exactly what was confirmed;
     * and nothing makes it this cycle's change.
     */
    public function test_the_data_block_change_has_no_write_of_its_own(): void
    {
        $rules = $this->entry('ops/data-block-change.js');
        foreach (['fetch(', 'XMLHttpRequest', 'sendMessage', 'chrome.', "'/api/", '"/api/'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $rules, "data-block-change.js reaches for {$forbidden}");
        }
        // The door requests: exactly the two writes read from Starlink's page,
        // and buildRequest() alone builds them.
        $build = $this->functionBody($rules, 'function buildRequest(plan) {');
        $this->assertSame(2, substr_count($build, '`/api/'));
        $this->assertStringNotContainsString('method:', $build, 'a door request names no method: the one door only POSTs');
        $this->assertStringContainsString('path: `/api/webagg/v1/public/subscriptions/line/${encodeURIComponent(plan.subscriptionReferenceId)}/product/${encodeURIComponent(plan.baseProductId)}/update?schedule=${plan.timing === \'next_cycle\'}`,', $build);
        $this->assertStringContainsString('path: `/api/accounts/v1/accounts/public/data-pool/${encodeURIComponent(plan.dataPoolId)}/bulk-reserved-data-blocks`,', $build);
        // The monthly write stays next cycle only (owner, 2026-10-31).
        $this->assertStringContainsString('reservedUnits: b.count, applyToCurrentMonth: false,', $build);
        $this->assertStringNotContainsString('applyToCurrentMonth: true', $build);
        // «Add to current cycle» (2026-11-10) is a DESIGN, outside the door:
        // the only other path, method and applyToCurrentMonth live in
        // currentCycleWrite(), which no flow calls. This boundary replaced
        // "exactly two paths and no method in the file": the owner asked for
        // the current-cycle path designed and tested on fake data, still
        // unsendable.
        $design = $this->functionBody($rules, 'function currentCycleWrite(plan) {');
        $this->assertSame(3, substr_count($rules, '`/api/'));
        $this->assertSame(1, substr_count($design, '`/api/webagg/v1/public/subscriptions/line/${encodeURIComponent(plan.subscriptionReferenceId)}/recurring-data`'));
        $this->assertSame(1, substr_count($rules, 'method:'));
        $this->assertStringContainsString("method: 'PUT',", $design);
        $this->assertStringContainsString('applyToCurrentMonth: true', $design);
        $this->assertSame(2, substr_count($rules, 'applyToCurrentMonth:'), 'the code names the key twice: false at the door, true in the design');
        $this->assertStringContainsString("if (!current || request.current_plan_id !== request.target_plan_id || timing !== 'next_cycle') return null;", $rules);

        $flow = $this->functionBody($this->entry('ops/plan-change-flow.js'), 'async function runDataBlocks(io, gate) {');
        $this->assertStringNotContainsString('currentCycleWrite', $this->entry('ops/plan-change-flow.js'), 'a flow reaches the unproven current-cycle write');
        $this->assertStringNotContainsString('currentCycleWrite', $this->entry('ops/ops.js'));
        $refusal = mb_strpos($flow, 'if (evaluation.plan.kind === D.KIND.CURRENT_CYCLE) return { state: \'refused_by_rules\', reasons: [D.REASONS.CURRENT_CYCLE_UNPROVEN] };');
        $this->assertIsInt($refusal, 'the flow does not refuse «add to current cycle»');
        $this->assertLessThan(mb_strpos($flow, 'io.confirm('), $refusal, 'refused only after somebody confirmed it');
        $this->assertSame(1, substr_count($flow, 'io.send('), 'the Priority flow can send twice');
        $this->assertSame(1, substr_count($flow, 'io.claim('), 'the Priority flow can claim twice');
        $this->assertLessThan(mb_strpos($flow, 'io.claim('), mb_strpos($flow, 'io.confirm('));
        $this->assertLessThan(mb_strpos($flow, 'io.send('), mb_strpos($flow, 'io.claim('));
        // The grant must be exactly the confirmation, checked before the one write.
        $match = mb_strpos($flow, 'if (!D.grantMatches(execution.dataBlocks, confirmed)) {');
        $this->assertIsInt($match);
        $this->assertLessThan(mb_strpos($flow, 'io.send('), $match);
        $this->assertStringContainsString('const correlationId = execution.correlationId;', $flow);
        $this->assertStringNotContainsString('newId', $flow);
        // The request is asked again, and must be the same one, before the claim.
        $this->assertLessThan(mb_strpos($flow, 'io.claim('), mb_strpos($flow, 'if (!still || still.state !== \'ok\' || !D.sameRequest(still.request, approved)) return { state: \'request_changed\' };'));
        // A monthly change keeps its product: no follow-up proof by product.
        $this->assertStringContainsString('const followUp = confirmed.kind === D.KIND.SWITCH', $flow);
        // And never `verified` on this read's word: LEVANT refuses it, and
        // proves the execution from the correlated sync that follows.
        $this->assertSame(1, substr_count($flow, 'io.result(execution, scheduled ? \'scheduled\' : \'verification_unknown\','));
        // Three reports and no other: two refusals (a grant that differs,
        // Starlink's no) and the read-back's — none of them `verified`.
        $this->assertSame(2, substr_count($flow, "io.result(execution, 'refused', "));
        $this->assertSame(3, substr_count($flow, 'io.result('), 'another result report in the Priority flow');
        // The branch is taken only for LEVANT's own data-block request.
        $this->assertStringContainsString('if (D && D.requestOf(approved)) return runDataBlocks(io, gate);', $this->functionBody($this->entry('ops/plan-change-flow.js'), 'async function run(io) {'));

        // ops.js hands it the same send as every write; its read-back only reads.
        $ops = $this->entry('ops/ops.js');
        $adapter = $this->functionBody($ops, 'const runPlanChangeFlow = async (progress) => {');
        $this->assertStringContainsString('send: sendReactivation,', $adapter);
        $this->assertStringContainsString('verifyDataBlocks: (plan) => verifyDataBlockChange(sl, plan),', $adapter);
        $verify = $this->functionBody($ops, 'const verifyDataBlockChange = async (sl, plan) => {');
        foreach (['sendReactivation', 'fetch(', 'POST'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $verify, "the read-back reaches for {$forbidden}");
        }
        // The confirmation confirms only on a person's click.
        $this->assertStringContainsString('confirm.addEventListener("click", (e) => { if (e.isTrusted) finish(true); });', $this->functionBody($ops, 'const askDataBlockChange = ({ facts, plan, request, changed }) =>'));
        // Every monthly change answers `scheduled`, so the plan-change action
        // must say so — the branch once sat in the reactivation action, and a
        // scheduled change was shown as «not done».
        $this->assertStringContainsString('} else if (outcome.state === "scheduled") {', $this->functionBody($ops, 'const runPlanChangeAction = async (ctx) => {'));
        $this->assertStringNotContainsString('"scheduled"', $this->functionBody($ops, 'const runReactivationAction = async (ctx) => {'));
    }

    /**
     * The mail helper's code button inside the account is on Settings alone,
     * in a real Chromium: kept on sign-in and verification, gone from Home,
     * a line and billing, following Starlink's own navigation both ways.
     */
    public function test_the_code_button_follows_the_route_in_a_browser(): void
    {
        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/ops-content-routes.mjs')).' '.escapeshellarg(base_path('extension')).' 2>&1', $output, $exit);
        $report = implode("\n", $output);
        if (str_starts_with(trim($report), 'SKIPPED')) {
            $this->markTestSkipped($report);
        }

        $this->assertSame(0, $exit, "the code button is on the wrong page:\n".$report);
        $this->assertMatchesRegularExpression('/^\d+ cases passed$/m', $report);

        $content = $this->entry('content.js');
        $this->assertStringContainsString('return /^\\/account\\/settings(\\/|$)/i.test(location.pathname);', $content);
        $this->assertStringContainsString('if (isAccountPage()) return isAccountSettingsPage();', $content);
    }

    /**
     * A Priority line's two block routes on Starlink's own editor (0.21.0)
     * are observed at exactly their paths and methods — PUT `recurring-data`
     * (Starlink's route table, and a real «add to current cycle» answered 200
     * `isValid: true`), POST `bulk-reserved-data-blocks` (Starlink's code) —
     * their bodies are read only as the page's own string and reduced to the
     * named facts, and nothing outside the data-block door ever sends either.
     */
    public function test_the_data_block_routes_are_observed_and_never_sent_by_the_observer(): void
    {
        $inject = $this->entry('inject.js');
        $this->assertStringContainsString('if (method === "PUT" && (hit = RECURRING_DATA.exec(url.pathname))) {', $inject);
        $this->assertStringContainsString('if (method === "POST" && (hit = BULK_RESERVED.exec(url.pathname))) {', $inject);
        $this->assertStringContainsString('const READS_BODY = new Set(["cancel_service", "recurring_data", "bulk_reserved"]);', $inject);
        // The body is reduced where it is read, and only by the three readers
        // of named facts — it is never handed to anything else, so no posted
        // fact can carry it.
        $observe = $this->functionBody($inject, 'const observe = (observed, status, json, requestBody) => {');
        $readers = ['(observed, status, json, requestBody)', 'immediacy(requestBody)', 'recurringData(requestBody)', 'bulkReserved(requestBody, observed.dataPoolId)'];
        foreach ($readers as $reader) {
            $this->assertStringContainsString($reader, $observe);
        }
        $this->assertSame(count($readers), substr_count($observe, 'requestBody'), 'the request body reaches something other than its fact readers');

        // The extension's own data-block write stays the door's alone, and the
        // observed path never names either route.
        foreach (['ops/ops.js', 'ops/operation-events.js', 'ops/post-operation-sync.js', 'background.js', 'auto-sync-queue.js'] as $file) {
            $this->assertStringNotContainsString('/recurring-data', $this->entry($file), "{$file} can reach recurring-data");
            $this->assertStringNotContainsString('/bulk-reserved-data-blocks', $this->entry($file), "{$file} can reach bulk-reserved-data-blocks");
        }
        $this->assertStringContainsString("'data_block_change'", $this->entry('background.js'));
    }

    /** Starlink's own Resume is observed at exactly its path and method, and never sent. */
    public function test_the_resume_endpoint_is_observed_and_never_sent(): void
    {
        $inject = $this->entry('inject.js');
        $this->assertStringContainsString('const RESUME = /^\\/api\\/webagg\\/v1\\/public\\/subscriptions\\/line\\/([A-Za-z0-9][A-Za-z0-9-]{2,63})\\/resume$/;', $inject);
        $this->assertStringContainsString('if (method === "PUT" && (hit = RESUME.exec(url.pathname))) {', $inject);

        foreach (['ops/ops.js', 'ops/reactivation.js', 'background.js'] as $file) {
            $this->assertStringNotContainsString('/resume', $this->entry($file), "{$file} can reach the resume endpoint");
        }
        $this->assertStringContainsString("'service_pause_cancelled'", $this->entry('background.js'));
    }

    // ---- «سجل عمليات Starlink» ------------------------------------------------------

    public function test_the_page_observer_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-page-observer.mjs', 'the page observer is wrong');
    }

    public function test_observed_operations_are_classified_and_validated(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-operation-events.mjs', 'observed operations are classified wrongly');
    }

    /**
     * The page observer reads no credential and no storage, and the content
     * script accepts its facts only from this window on this origin.
     */
    public function test_the_page_observer_is_narrow_and_its_messages_are_checked(): void
    {
        $inject = $this->entry('inject.js');
        foreach (['document.cookie', 'getAllResponseHeaders', 'getResponseHeader', 'localStorage', 'chrome.', '.headers'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $inject, "the page observer reaches for more than facts: {$forbidden}");
        }
        $this->assertStringContainsString('window.postMessage(Object.assign({ source: OBSERVER_SOURCE, v: 1 }, fact), window.location.origin)', $inject);

        $ops = $this->entry('ops/ops.js');
        $this->assertStringContainsString('if (message.source !== window || message.origin !== location.origin) return;', $ops);
        $this->assertStringContainsString('OPS_OPERATION_EVENTS.fromObserved(message.data)', $ops);
    }

    /**
     * Events go to LEVANT through the worker, rebuilt, naming nobody — and,
     * since the final review, through the durable outbox: the handler keeps
     * the rebuilt body and the outbox's delivery function is the only POST.
     * It used to POST directly, so an event whose answer was lost was gone.
     */
    public function test_operation_events_reach_levent_only_through_the_worker_rebuilt(): void
    {
        $path = '/api/starlink/operations/events';
        $this->assertStringNotContainsString($path, $this->entry('ops/ops.js'));

        $background = $this->entry('background.js');
        $handler = $this->functionBody($background, 'async function handleOpsReportEvent({ event }) {');
        $this->assertStringContainsString('const body = opsEventBody(event);', $handler);
        $this->assertStringContainsString('await operationEvents.submit(body);', $handler);
        $this->assertStringNotContainsString('opsRequest(', $handler, 'an event is sent without being kept first');
        // The one POST sends the stored body plus THIS attempt's clock reading —
        // added here, never stored, and outside the server's fingerprint. Since
        // 2026-09-28 it is also sent only with the token of the event's OWN
        // pairing (`settings`, read with the marker): a delivery that read the
        // token at request time sent the last person's event with the next
        // person's token when the browser was paired again mid-flush.
        $this->assertSame(1, substr_count($background, "opsRequest('POST', '/api/starlink/operations/events', attempt, settings)"));
        $deliver = $this->functionBody($background, 'async function deliverOperationEvent(body, pairing) {');
        $this->assertStringContainsString('const attempt = { ...body, client_sent_at: new Date(Date.now()).toISOString() };', $deliver);
        $settings = mb_strpos($deliver, 'const settings = await settingsForPairing(pairing);');
        $refuse = mb_strpos($deliver, "if (!settings) return { kind: 'pairing_ended' };");
        $post = mb_strpos($deliver, "opsRequest('POST', '/api/starlink/operations/events', attempt, settings)");
        $this->assertIsInt($settings);
        $this->assertIsInt($refuse);
        $this->assertIsInt($post);
        $this->assertLessThan($refuse, $settings);
        $this->assertLessThan($post, $refuse);
        $this->assertStringContainsString('answer = await deliver(entry.body, entry.pairing);', $this->entry('event-outbox.js'));

        $body = $this->functionBody($background, 'function opsEventBody(event) {');
        // The operation's own time travels as the CLIENT's claim, strictly shaped.
        $this->assertStringContainsString("client_occurred_at: typeof e.occurredAt === 'string' && OPS_EVENT_INSTANT.test(e.occurredAt) ? e.occurredAt : null,", $body);
        // ...and only as that claim: with it set aside, the server-decided
        // `occurred_at` itself must still appear nowhere in the body.
        $body = str_replace('client_occurred_at', 'client_time', $body);
        foreach (['account_number', 'starlink_account_id', 'performed_by', 'observed_by', 'user_id', 'occurred_at', '...e'] as $derived) {
            $this->assertStringNotContainsString($derived, $body, "the worker sends what the server decides: {$derived}");
        }
        $this->assertStringContainsString('extension_version: chrome.runtime.getManifest().version', $body);

        $snapshot = $this->functionBody($background, 'function opsSnapshotBody(snapshot) {');
        $this->assertStringContainsString("correlation_id: typeof s.correlation_id === 'string' && OPS_SYNC_UUID.test(s.correlation_id)", $snapshot);
        // The Standby flags travel raw, as booleans or nothing — in the
        // evidence a sync and the panel share (0.10.10).
        $evidence = $this->functionBody($background, 'function opsSnapshotEvidence(snapshot) {');
        $this->assertStringContainsString('is_standby: opsFlag(subscription.is_standby),', $evidence);
        $this->assertStringContainsString('is_standby_pending: opsFlag(subscription.is_standby_pending),', $evidence);

        // The two 0.8.0 details are validated, not forwarded.
        $this->assertStringContainsString("if (typeof d.effective_at === 'string' && OPS_EVENT_TIMESTAMP.test(d.effective_at)) details.effective_at = d.effective_at;", $body);
        $this->assertStringContainsString('if (OPS_EVENT_PATHS.has(d.reactivation_path)) details.reactivation_path = d.reactivation_path;', $body);
    }

    /**
     * An operation's time is stamped ONCE, when Starlink's answer is in, and
     * travels with its id: never when a dialog opened and never when LEVANT
     * finally receives it from the outbox.
     */
    public function test_the_operation_time_is_stamped_once_at_the_answer(): void
    {
        $ops = $this->entry('ops/ops.js');

        $report = $this->functionBody($ops, 'const reportOperation = async (event, knownContext) => {');
        $stamp = mb_strpos($report, 'const occurredAt = event.occurredAt || new Date().toISOString();');
        $context = mb_strpos($report, 'await operationContext(');
        $this->assertIsInt($stamp);
        $this->assertIsInt($context);
        $this->assertLessThan($context, $stamp, 'the time is taken after seconds of context reads');
        $this->assertStringContainsString('occurredAt: occurredAt,', $report);

        // Every report names its own time — taken as Starlink answered, as a
        // person decided, or as the observer's message arrived — so none
        // falls back to a `now` taken after later calls. Each call's object
        // literal is read to its closing brace.
        $calls = 0;
        for ($at = mb_strpos($ops, 'await reportOperation({'); $at !== false; $at = mb_strpos($ops, 'await reportOperation({', $at + 1)) {
            $call = $this->functionBody(mb_substr($ops, $at), 'await reportOperation({');
            $this->assertStringContainsString('occurredAt: ', $call, "a report relies on the fallback time:\n{$call}");
            $calls++;
        }
        // 2026-11-20: the billing flow's create, roles and replacement events
        // moved to `reportBillingEvent` (below); the keep decision stays here.
        $this->assertSame(6, $calls, 'a report was added or removed: check it names its time');
        $billingEvents = $this->functionBody($ops, 'const reportBillingEvent = (event, context, correlationId) => {');
        $this->assertSame(3, substr_count($billingEvents, 'return reportOperation({'));
        $this->assertSame(3, substr_count($billingEvents, 'occurredAt: event.occurredAt,'));
        // ...and the flow stamps each as Starlink answered, before its read.
        $flow = $this->entry('ops/billing-replacement.js');
        $this->assertSame(2, substr_count($flow, "const answeredAt = new Date(io.now()).toISOString();"));
        $this->assertSame(3, substr_count($flow, 'occurredAt: answeredAt'));
        // The replacement is stamped as its final read decides it.
        $this->assertSame(1, substr_count($flow, 'occurredAt: new Date(io.now()).toISOString(),'));

        // Each provider write stamps the moment its call resolves, before anything else.
        foreach (['await updateDataSharingPreference();', 'result = await pauseSubscription(sl);'] as $write) {
            $this->assertStringContainsString($write."\n", $ops);
            $after = mb_substr($ops, (int) mb_strpos($ops, $write) + mb_strlen($write), 80);
            $this->assertMatchesRegularExpression('/^\s*answeredAt = new Date\(\)\.toISOString\(\);/', $after, "{$write} is not stamped as it resolves");
        }

        // The page observer: stamped as the message arrives, before any await.
        $this->assertStringContainsString("const observedAt = new Date().toISOString();\n", $ops);
        $this->assertStringContainsString('occurredAt: observedAt,', $ops);
        $this->assertLessThan(mb_strpos($ops, 'occurredAt: observedAt,'), mb_strpos($ops, 'const observedAt = new Date().toISOString();'));

        // The reactivation: at the provider's answer, carried by every report after it.
        $flow = $this->functionBody($this->entry('ops/reactivation-flow.js'), 'async function run(io) {');
        $send = mb_strpos($flow, 'const sent = await io.send(request);');
        $answered = mb_strpos($flow, 'const answered = { ...event, occurredAt: new Date(io.now()).toISOString() };');
        $this->assertIsInt($send);
        $this->assertIsInt($answered);
        $this->assertLessThan($answered, $send);
        $this->assertStringNotContainsString('io.report({ ...event', $flow);

        // The outbox keeps it with the body, and it is part of what a retry repeats.
        $this->assertStringContainsString("'event_id', 'client_occurred_at',", $this->entry('event-outbox.js'));
    }

    /**
     * The sync after an operation says which operation it follows — its own
     * fresh sync, and the employee's later «مزامنة LEVANT» when that one
     * failed — so LEVANT does not log the employee's own change as nobody's.
     */
    public function test_a_later_sync_carries_the_operation_it_follows(): void
    {
        $ops = $this->entry('ops/ops.js');

        $sync = $this->functionBody($ops, 'const runProviderSync = async ({ fresh, correlationId = null, serviceLineId = null, lineAccount = false, lease = null, reviewedUpgradeConfirmation = null }) => {');
        $this->assertStringContainsString('correlationId: correlationId || (await recentCorrelation(sl)),', $sync);

        // The sequence moved to reactivation-flow.js; ops.js binds the line.
        $this->assertStringContainsString(
            'rememberCorrelation: (correlationId) => rememberCorrelation(sl, correlationId),',
            $this->functionBody($ops, 'const runReactivationFlow = async (progress) => {'),
        );
        $flow = $this->functionBody($this->entry('ops/reactivation-flow.js'), 'async function run(io) {');
        $remember = mb_strpos($flow, 'await io.rememberCorrelation(correlationId);');
        $unknown = mb_strpos($flow, 'RESULTS.VERIFICATION_UNKNOWN');
        $this->assertIsInt($remember);
        $this->assertIsInt($unknown);
        $this->assertLessThan($unknown, $remember, 'an unverified reactivation leaves no correlation for the retry');

        $this->assertStringContainsString('const RECENT_CORRELATION_MS = 23 * 60 * 60 * 1000;', $ops);
    }

    /** Every existing Starlink write in the menu records its outcome. */
    public function test_every_extension_write_records_success_and_failure(): void
    {
        $ops = $this->entry('ops/ops.js');

        foreach ([
            'const reportBillingEvent = (event, context, correlationId) => {' => ['BILLING_CONTACT_CREATE', 'BILLING_CONTACT_ACCESS', 'BILLING_CONTACT_REPLACE'],
            'const runDataSharingFlow = async () => {' => ['DATA_SHARING_CHANGE'],
            'const runPauseSubscriptionFlow = async (progress = () => {}) => {' => ['SERVICE_PAUSE'],
        ] as $opening => $operations) {
            $flow = $this->functionBody($ops, $opening);
            foreach ($operations as $operation) {
                $this->assertStringContainsString("OPS_OPERATION_EVENTS.OPERATIONS.{$operation}", $flow);
            }
            $this->assertStringContainsString('RESULTS.FAILURE', $flow, "{$opening} records no failure");
        }
        // The keep decision is a person's, never a failure; it is recorded where it is made.
        $this->assertStringContainsString('OPS_OPERATION_EVENTS.OPERATIONS.BILLING_CONTACT_KEEP', $this->functionBody($ops, 'const runBillingFlowLocked = async () => {'));
        // Every write the billing flow makes reports through that adapter.
        $flow = $this->entry('ops/billing-replacement.js');
        foreach (["kind: 'roles'", "kind: 'create'", "kind: 'replace'"] as $kind) {
            $this->assertStringContainsString($kind, $flow);
        }

        // The reactivation sequence lives in its own module and records through `io.report`.
        $reactivation = $this->functionBody($this->entry('ops/reactivation-flow.js'), 'async function run(io) {');
        $this->assertStringContainsString('OPS.OPERATIONS.SERVICE_REACTIVATE', $reactivation);
        $this->assertStringContainsString('result: OPS.RESULTS.FAILURE', $reactivation);
        $this->assertStringContainsString('report: reportOperation,', $this->functionBody($ops, 'const runReactivationFlow = async (progress) => {'));
    }

    /**
     * The outbox, through the real worker: stored before the first attempt,
     * retried under the same id and body, never retried after a refusal that
     * is an answer, bounded, and never sent under another pairing.
     */
    public function test_the_operation_event_outbox_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-event-outbox.mjs', 'the operation-event outbox is wrong');
    }

    /**
     * The worker is an ES module: an import the package does not ship is a
     * service worker that never starts, and every operation with it. Nothing
     * caught that when `event-outbox.js` was first imported.
     */
    public function test_every_module_the_worker_imports_is_shipped(): void
    {
        preg_match_all("/^import\\s+(?:[^'\"]+\\s+from\\s+)?['\"]\\.\\/([^'\"]+)['\"]/m", $this->entry('background.js'), $m);
        $this->assertContains('event-outbox.js', $m[1]);
        $this->assertContains('auto-sync-queue.js', $m[1]);
        $names = $this->entryNames();
        foreach ($m[1] as $import) {
            $this->assertContains($import, $names, "background.js imports {$import}, which the package does not ship");
        }
    }

    /** The outbox decides and stores; it cannot reach Starlink, LEVANT or chrome on its own. */
    public function test_the_outbox_is_pure_and_holds_no_credential(): void
    {
        $outbox = $this->entry('event-outbox.js');
        foreach (['fetch(', 'XMLHttpRequest', 'chrome.', 'Authorization', 'apiToken', 'starlink.com'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $outbox, "the outbox reaches for more than storage: {$forbidden}");
        }

        // A sync waits for the operation it follows, after trying to deliver it.
        $sync = $this->functionBody($this->entry('background.js'), 'async function handleOpsProviderSync({ snapshot, autoSync, reviewedUpgradeConfirmation }) {');
        $flush = mb_strpos($sync, 'await operationEvents.flush({ eager: true });');
        $pending = mb_strpos($sync, 'operationEvents.pendingFor(body.correlation_id)');
        $post = mb_strpos($sync, "opsRequest('POST', '/api/starlink/operations/provider-sync', body, settings)");
        $this->assertIsInt($flush);
        $this->assertIsInt($pending);
        $this->assertIsInt($post);
        $this->assertLessThan($pending, $flush);
        $this->assertLessThan($post, $pending);
    }

    /**
     * Every token change is a new pairing, written in the same storage call as
     * the token — an event made under one person is never delivered under the
     * next person to pair this browser.
     *
     * Since 2026-09-28 the WORKER is the only writer of either key. options.js
     * used to write them itself, and an expired token's end in the worker
     * (check the marker, then remove the token, in separate calls) could remove
     * a token the options page had just saved. Now every change runs through
     * one chain, `pairingMutation`, and options.js asks by message.
     */
    public function test_every_token_change_starts_a_new_pairing(): void
    {
        $options = $this->entry('options.js');
        // The options page writes neither key — it asks the worker.
        $this->assertStringNotContainsString('[KEY_TOKEN]:', $options, 'options.js writes the token again');
        $this->assertStringNotContainsString('KEY_PAIRING', $options, 'options.js writes the pairing marker again');
        $this->assertStringNotContainsString('storage.local.remove(', $options, 'options.js removes the token again');
        // Pairing is the one way a token arrives (0.10.9). The page also took a
        // token pasted by hand, for keys from `starlink:issue-extension-token`;
        // that command is deleted, so the field — and the second
        // pairingSetToken caller this test used to count — is gone too.
        $this->assertSame(1, substr_count($options, "askWorker({ type: 'pairingSetToken', token })"), 'a token reaches the worker other than by pairing');
        $this->assertStringContainsString("askWorker({ type: 'pairingClear' })", $this->functionBody($options, 'async function onUnpair() {'));
        $this->assertStringContainsString("askWorker({ type: 'pairingSetToken', token })", $this->functionBody($options, 'async function onPair() {'));
        $page = $this->entry('options.html');
        foreach (['saveLegacyToken', "el('api-token')", 'issue-extension-token'] as $legacy) {
            $this->assertStringNotContainsString($legacy, $options, "options.js still carries the manual-token path ({$legacy})");
        }
        foreach (['id="api-token"', 'id="save"', 'issue-extension-token'] as $legacy) {
            $this->assertStringNotContainsString($legacy, $page, "options.html still offers the manual-token path ({$legacy})");
        }
        $this->assertStringContainsString('id="pair-code"', $page, 'the pairing field itself is gone');

        // The worker writes each key only inside the chain.
        $background = $this->entry('background.js');
        $this->assertSame(1, substr_count($background, 'chrome.storage.local.remove(LOCAL_KEY_TOKEN);'), 'a token is removed outside endPairing()');
        $this->assertSame(1, substr_count($background, '[LOCAL_KEY_TOKEN]: token'), 'a token is written outside pairToken()');
        $this->assertSame(3, substr_count($background, '[LOCAL_KEY_PAIRING]:'), 'a pairing marker is written outside the chain');
        $pairToken = $this->functionBody($background, 'function pairToken(token) {');
        $this->assertStringContainsString('return pairingMutation(() => chrome.storage.local.set({ [LOCAL_KEY_TOKEN]: token, [LOCAL_KEY_PAIRING]: crypto.randomUUID() }));', $pairToken);
        $marker = $this->functionBody($background, 'async function pairingMarker() {');
        $this->assertStringContainsString('return pairingMutation(async () => {', $marker);
        $this->assertLessThan(mb_strpos($marker, 'await chrome.storage.local.set({ [LOCAL_KEY_PAIRING]: marker });'), mb_strpos($marker, 'return pairingMutation(async () => {'));

        // A refusal of a token read earlier (with its pairing) ends THAT pairing
        // only — never the next person's — and the check and the writes are one
        // step of the chain, so no pairing can land between them.
        $end = $this->functionBody($background, 'function endPairing(expected = null) {');
        $chain = mb_strpos($end, 'return pairingMutation(async () => {');
        $compare = mb_strpos($end, 'if (bag[LOCAL_KEY_PAIRING] !== expected) return;');
        $remove = mb_strpos($end, 'chrome.storage.local.remove(LOCAL_KEY_TOKEN);');
        $rotate = mb_strpos($end, 'chrome.storage.local.set({ [LOCAL_KEY_PAIRING]: crypto.randomUUID() });');
        foreach ([$chain, $compare, $remove, $rotate] as $at) {
            $this->assertIsInt($at);
        }
        $this->assertLessThan($compare, $chain);
        $this->assertLessThan($remove, $compare);
        $this->assertLessThan($rotate, $remove, 'the marker rotates before the token goes: a read could see a new marker with an old token');
        $this->assertStringContainsString('try { await endPairing(settings ? settings.pairing : null); } catch {}', $background);
    }

    /**
     * The pairing mutations, executed through the real worker: the exact race
     * (a pairing landing after an old expiry's check, before its writes) in both
     * orders, Pair against Unpair, two Pairs, the first marker, a restart, and
     * who may ask. Every case fails if any mutation runs outside the chain.
     */
    public function test_the_pairing_is_changed_by_the_worker_alone(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-pairing-mutation.mjs', 'a pairing mutation is unsafe');

        // Only the options page may ask, and the Starlink allow-list never names these.
        $background = $this->entry('background.js');
        $gate = $this->functionBody($background, 'function isOptionsPage(sender) {');
        $this->assertStringContainsString('sender.id !== chrome.runtime.id', $gate);
        $this->assertStringContainsString("return sender.url.split(/[?#]/)[0] === chrome.runtime.getURL('options.html');", $gate);
        $this->assertSame(1, preg_match('/const OPS_HANDLER_TYPES = new Set\(\[(.*?)\]\);/s', $background, $m));
        $types = $m[1];
        $this->assertStringContainsString("'opsAutoSync'", $types);
        $handlers = $this->functionBody($background, 'const HANDLERS = {');
        foreach (['pairingSetToken', 'pairingClear'] as $type) {
            $this->assertStringNotContainsString($type, $types, "{$type} is reachable from a Starlink page");
            $this->assertStringNotContainsString($type, $handlers, "{$type} is reachable through the per-page allow-lists");
        }
        $listener = $this->functionBody($background, 'chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {');
        $this->assertLessThan(mb_strpos($listener, 'const handler = message'), mb_strpos($listener, 'if (!isOptionsPage(sender)) {'));
    }

    /**
     * The automatic post-operation sync, executed: kept per line until LEVANT
     * answers, after the operation's event, with its correlation, and never a
     * second Starlink write (a real reactivation left LEVANT wrong until the
     * employee pressed «مزامنة LEVANT», 2026-09-28). Since the review of PR
     * #29 it runs against the real worker queue shared by several simulated
     * tabs, and a scheduled pause is followed at its effective time too.
     */
    public function test_the_post_operation_sync_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-post-operation-sync.mjs', 'the automatic post-operation sync is wrong');
    }

    /**
     * The queue's races, executed — directly and through the real worker's
     * message handler: two tabs neither lose each other's lines nor both take
     * one line's attempt, and an older attempt cannot delete a newer operation.
     * The storage in the harness yields on every read and write, so each race
     * fails if the queue's serialisation is removed.
     */
    public function test_the_auto_sync_queue_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-auto-sync-queue.mjs', 'the automatic-sync queue is wrong');
    }

    /**
     * ONE owner. PR #29 first kept this queue in each Starlink tab, and two
     * tabs doing read → modify → write on one map lost each other's lines. The
     * worker is one instance: it creates the queue once, nothing else writes
     * its key, and the queue module can reach nothing but the storage handed
     * to it.
     */
    public function test_the_auto_sync_queue_is_owned_by_the_worker_alone(): void
    {
        $queue = $this->entry('auto-sync-queue.js');
        foreach (['fetch(', 'XMLHttpRequest', 'chrome.', 'Authorization', 'apiToken', 'starlink.com'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $queue, "the queue reaches for more than storage: {$forbidden}");
        }
        $this->assertStringContainsString("export const AUTO_SYNC_KEY = 'opsAutoSyncQueue';", $queue);

        $background = $this->entry('background.js');
        $this->assertSame(1, substr_count($background, 'createAutoSyncQueue({'), 'more than one queue owner in the worker');
        $this->assertStringContainsString("  opsAutoSync: handleOpsAutoSync,\n", $background);
        $this->assertStringContainsString("  'opsAutoSync',\n  'opsAccountContext',\n  'opsPlanChangeClaim',\n  'opsPlanChangeResult',\n  'opsProviderProductsCapture',\n]);", $background);

        // The tabs ask; they never write the queue, and the old per-tab store is gone.
        foreach (['ops/ops.js', 'ops/post-operation-sync.js', 'content.js'] as $file) {
            $source = $this->entry($file);
            $this->assertStringNotContainsString('opsPendingAutoSync', $source, "{$file} still keeps the per-tab queue");
            $this->assertStringNotContainsString('set({ opsAutoSyncQueue', $source, "{$file} writes the worker's queue");
            $this->assertStringNotContainsString('[\'opsAutoSyncQueue\']:', $source, "{$file} writes the worker's queue");
        }
        // An open tab re-arms when the queue changes, so it can take over from a tab that closed.
        $this->assertStringContainsString('if (area === "local" && changes && Object.prototype.hasOwnProperty.call(changes, "opsAutoSyncQueue")) void postSync.arm();', $this->entry('ops/ops.js'));
    }

    /**
     * A kept sync belongs to the pairing it was made under — the outbox's own
     * `opsPairingEpoch` — and is never run under the next person to pair the
     * browser. The queue drops other pairings' entries inside its chain (the
     * harnesses execute that); these pins hold the worker's half: the queue is
     * handed the outbox's marker, a pairing change purges at once, and an
     * automatic sync is sent only after `holds()`, with the token read in the
     * SAME storage call as the marker it is checked against.
     */
    public function test_the_auto_sync_queue_is_bound_to_the_pairing(): void
    {
        $background = $this->entry('background.js');
        $this->assertStringContainsString("  token: () => crypto.randomUUID(),\n  // The event outbox's own pairing identity: a sync belongs to the person\n  // whose operation it follows, exactly as that operation's event does.\n  pairing: pairingMarker,\n});", $background);
        $this->assertStringContainsString("if (area === 'local' && changes && Object.prototype.hasOwnProperty.call(changes, LOCAL_KEY_PAIRING)) void autoSyncQueue.purge();", $background);

        $sync = $this->functionBody($background, 'async function handleOpsProviderSync({ snapshot, autoSync, reviewedUpgradeConfirmation }) {');
        $flush = mb_strpos($sync, 'await operationEvents.flush({ eager: true });');
        $held = mb_strpos($sync, 'const held = await autoSyncQueue.holds({ serviceLineId: lease.serviceLineId, token: lease.token });');
        // The token read with its marker lives in one helper, shared with event delivery (2026-09-28).
        $read = mb_strpos($sync, 'settings = held ? await settingsForPairing(held.pairing) : null;');
        $compare = mb_strpos($sync, "if (!settings) {\n      return { ok: false, error: 'auto_sync_superseded'");
        $post = mb_strpos($sync, "opsRequest('POST', '/api/starlink/operations/provider-sync', body, settings)");
        foreach ([$flush, $held, $read, $compare, $post] as $at) {
            $this->assertIsInt($at);
        }
        $this->assertLessThan($held, $flush, 'the lease is checked before a slow event flush, not after it');
        $this->assertLessThan($read, $held);
        $this->assertLessThan($compare, $read);
        $this->assertLessThan($post, $compare);

        // ONE storage read gives the marker and the token together, and the token
        // it returns is the one from that read — no second lookup for a re-pair
        // to slip into. Every pairing-owned request goes through it.
        $helper = $this->functionBody($background, 'async function settingsForPairing(pairing) {');
        $this->assertSame(1, substr_count($helper, 'await chrome.storage.local.get('));
        $this->assertStringContainsString('const bag = await chrome.storage.local.get([LOCAL_KEY_API_BASE, LOCAL_KEY_TOKEN, LOCAL_KEY_PAIRING]);', $helper);
        $this->assertStringContainsString('if (bag[LOCAL_KEY_PAIRING] !== pairing) return null;', $helper);
        $this->assertStringContainsString("apiToken: bag[LOCAL_KEY_TOKEN] || '', pairing };", $helper);
        $this->assertSame(2, substr_count($background, 'await settingsForPairing('));

        // The tab sends the lease with every automatic sync, and only then.
        $ops = $this->entry('ops/ops.js');
        $this->assertStringContainsString('const res = await ops("opsProviderSync", lease ? { snapshot: snapshot, autoSync: lease } : { snapshot: snapshot, ...(reviewToken ? { reviewedUpgradeConfirmation: reviewToken } : {}) });', $ops);
        $this->assertStringContainsString('runProviderSync({ fresh: true, correlationId: correlationId, serviceLineId: serviceLineId, lineAccount: true, lease: lease }),', $ops);
    }

    /**
     * Product decision, 2026-09-28: a successful Billing Contact create or keep
     * is followed by the durable sync, because the sync reads billing contacts
     * back (a mismatch warning and case, a clean live sync closing the data-
     * entry item). Data Sharing is NOT: the snapshot carries no data-sharing
     * state, so a sync after it would do nothing. The contact is written ONCE —
     * the one `postBillingContact` call is inside `runBillingFlow`, which only
     * a button press reaches — and only the sync is ever retried.
     */
    public function test_a_billing_contact_is_followed_by_the_durable_sync_and_data_sharing_is_not(): void
    {
        $ops = $this->entry('ops/ops.js');

        $button = $this->functionBody($ops, 'const runBillingAction = async (ctx) => {');
        $success = mb_strpos($button, 'if (created || replaced || kept) {');
        $follow = mb_strpos($button, "const sync = await followBillingContact(serviceLineId, correlationId,\n          replaced ? \"billing_contact_replace\" : created ? \"billing_contact_create\" : \"billing_contact_keep\");");
        $failure = mb_strpos($button, '} catch (e) {');
        $this->assertIsInt($success);
        $this->assertIsInt($follow);
        $this->assertIsInt($failure);
        $this->assertLessThan($follow, $success);
        $this->assertLessThan($failure, $follow, 'a failed billing operation is followed by a sync');
        $this->assertSame(1, substr_count($button, 'followBillingContact('), 'the billing button syncs from more than its success path');
        $this->assertSame(1, substr_count($ops, 'followBillingContact(serviceLineId'), 'another path syncs after billing');

        $followBody = $this->functionBody($ops, 'const followBillingContact = async (serviceLineId, correlationId, operation) => {');
        $this->assertStringContainsString('return requestAutoSync(serviceLineId, correlationId, { operation: operation });', $followBody);

        // The flow names its events, and hands the correlation and the pinned line back.
        $flow = $this->functionBody($ops, 'const runBillingFlowLocked = async () => {');
        $this->assertMatchesRegularExpression("/occurredAt: decidedAt,\\n\\s+correlationId: correlationId,/", $flow, 'the keep event lost its correlation');
        // The flow's own events carry the run's correlation (2026-11-20).
        $this->assertSame(3, substr_count($this->functionBody($ops, 'const reportBillingEvent = (event, context, correlationId) => {'), "correlationId,\n"));
        $this->assertStringContainsString("      correlationId,\n      serviceLineId: context.serviceLineId,", $this->functionBody($ops, 'const billingOutcome = (result, context, correlationId) => {'));
        $this->assertStringContainsString("          kept: true,\n          access: access,\n          correlationId: correlationId,\n          serviceLineId: context.serviceLineId,", $flow);
        // Execute All shares the flow and syncs once, at its end: the flow requests nothing itself.
        $this->assertStringNotContainsString('requestAutoSync(', $flow);
        $this->assertStringNotContainsString('followBillingContact(', $flow);
        // A billing correlation is never the line's "recent" one a manual sync falls back to.
        $this->assertStringNotContainsString('rememberCorrelation(', $flow);

        // One write, one call site, reached by the two buttons only.
        $this->assertStringContainsString('contacts: fetchExistingContacts, post: postBillingContact,', $ops);
        // 2026-11-20: a create is the one flow's (guarded, read back); the old
        // pending-commit controller only settles what earlier runs left.
        $this->assertStringContainsString('create: postBillingContact,', $this->functionBody($ops, 'const billingIo = (context, correlationId) => {'));
        $this->assertStringNotContainsString('billingRecovery().create(', $ops);
        $this->assertSame(2, substr_count($ops, 'await runBillingFlow()'));

        // Data Sharing: its event, and no sync of its own.
        $this->assertStringNotContainsString('requestAutoSync(', $this->functionBody($ops, 'const runDataSharingFlow = async () => {'));
        $this->assertStringNotContainsString('requestAutoSync(', $this->functionBody($ops, 'const runDataSharingAction = async (ctx) => {'));
    }

    /**
     * Every successful operation whose effect a sync writes asks for the
     * durable sync, and nothing after a success sends the employee to the
     * manual button. The module itself can only read and ask: it has no path
     * to a Starlink write.
     */
    public function test_every_successful_operation_is_followed_by_the_durable_sync(): void
    {
        $module = $this->entry('ops/post-operation-sync.js');
        foreach (['update?schedule', '/resume', 'cancel-service', 'method:', 'fetch('] as $write) {
            $this->assertStringNotContainsString($write, $module, "the post-operation sync can reach a Starlink write: {$write}");
        }

        $ops = $this->entry('ops/ops.js');
        // The sync it runs is FRESH, pinned to the line, and names the line's own account.
        // …and carries the attempt's queue lease, so the worker sends it only under that attempt's pairing.
        $this->assertStringContainsString('runProviderSync({ fresh: true, correlationId: correlationId, serviceLineId: serviceLineId, lineAccount: true, lease: lease })', $ops);
        $this->assertStringContainsString('href: lineAccount ? null : location.href,', $ops);

        // Reactivation: at once when verified, proof-gated when not. The
        // unproven one no longer asks for a sync of the line as it is — only
        // for one once a read proves it (`syncNow: false`), as the worker queue
        // expresses what used to be the per-tab `awaitProof`.
        $adapter = $this->functionBody($ops, 'const runReactivationFlow = async (progress) => {');
        $this->assertStringContainsString('sync: (correlationId) => requestAutoSync(sl, correlationId, { operation: "service_reactivate" }),', $adapter);
        $this->assertStringContainsString('requestAutoSync(sl, correlationId, { operation: "service_reactivate", syncNow: false, effect: { kind: "reactivated", proof: proof } }),', $adapter);

        // Pause from the menu: recorded, remembered, then synced — now AND at
        // the effective time Starlink answered, which it passes as the effect
        // (was: one sync, and the stop weeks later reached LEVANT only if
        // somebody pressed the button then).
        $pause = $this->functionBody($ops, 'const runPauseSubscriptionFlow = async (progress = () => {}) => {');
        $recorded = mb_strpos($pause, 'result: OPS_OPERATION_EVENTS.RESULTS.SUCCESS');
        $synced = mb_strpos($pause, 'const sync = await requestAutoSync(sl, correlationId, { operation: pause.operation, effect: effect });');
        $this->assertIsInt($recorded);
        $this->assertIsInt($synced);
        $this->assertLessThan($synced, $recorded, 'the pause is synced before its event is recorded');
        $this->assertStringContainsString('correlationId: correlationId,', $pause);
        $this->assertStringContainsString('const effect = OPS_POST_SYNC.pauseEffect({ is_immediate: false, effective_at: result.effectiveAt });', $pause);

        // Starlink's own buttons: the line is fixed as the message arrives,
        // a queued event no longer ends the story at «press sync», and a
        // native pause's own effective time is followed too.
        $this->assertStringContainsString('const target = OPS_POST_SYNC.followTarget(observed, findServiceLineId());', $ops);
        // 0.21.0: the effect is given the time the answer was seen (a data-block
        // change's one-off cannot have started before it). A data-block change
        // with a known target was the only observed operation synced ONLY on a
        // read that shows it; a plan change or a reactivation made on
        // Starlink's page was synced `now`, and a read Starlink had not caught
        // up with synced the OLD plan, or the line still stopped, with nothing
        // after it (2026-11-11 review). Now every effect that is a proof waits
        // the same way; a pause still syncs now and again at its stop.
        $this->assertStringContainsString('const effect = OPS_POST_SYNC.effectFor(observed, observedAt);', $ops);
        $this->assertStringContainsString('const waits = !!effect && effect.kind !== "stopped";', $ops);
        $this->assertStringContainsString("const sync = await requestAutoSync(target, correlationId, {\n        operation: observed.operation, effect: effect, syncNow: !waits,\n      });", $ops);
        $this->assertStringNotContainsString('syncNow: !(blocks && effect)', $ops);
        // ...a plan change for the next cycle is shown pending or in place...
        $this->assertStringContainsString('OPS_PLAN_CHANGE.verifyLine(line, proof.subscriptionReferenceId, proof.productId, proof.timing === "next_cycle" ? "next_cycle" : "immediate", line.service_line_id).verified', $ops);
        // ...the wait reads the line's POOL, and only for that effect...
        $this->assertStringContainsString('if (!effect || effect.kind !== "data_blocks") return line;', $ops);
        $this->assertStringContainsString('return OPS_DATA_BLOCK_CHANGE.observedChangeShown(proof, { serviceLine: line, dataPool: line.data_pool, observedAt: line.observed_at });', $ops);
        // ...and a change Starlink never showed is SAID, not dropped in
        // silence — a block change, a plan change or a reactivation alike.
        $this->assertStringContainsString('const unproven = reason === "unproven" && claim.effect ? UNPROVEN_NOTICE[claim.effect.kind] : null;', $ops);
        foreach (['data_blocks: "ops_autosync_data_blocks_unproven"', 'plan_changed: "ops_autosync_plan_change_unproven"',
            'reactivated: "ops_autosync_reactivation_unproven"', 'plan_changed: "ops_autosync_plan_change_awaiting"'] as $notice) {
            $this->assertStringContainsString($notice, $ops);
        }
        // An observed operation LEVANT did not record is said as such, and
        // nothing is synced for it (it used to read «سُجّلت» whatever the answer).
        $this->assertStringContainsString("if (!(res && res.ok)) {\n        tell(OPS_SYNC_RESULT.fill(EXT_STRINGS.ops_observed_not_recorded, { operation: label }), false, true);\n        return;\n      }", $ops);
        $this->assertStringNotContainsString('if (!(res && res.ok) || !target) {', $ops);
        $this->assertStringNotContainsString('if (res && res.ok && res.queued) {', $ops);

        // A Starlink page loading resumes what is kept — and only that.
        $this->assertStringContainsString("  void postSync.resume();\n})();", $ops);
        // A manual sync LEVANT answered settles the sync of the line as it is;
        // a stop scheduled for later keeps its own (the queue's `settle`).
        $this->assertStringContainsString('if (outcome.answered) await postSync.settle(pinnedLine);', $ops);

        // After a success nothing tells the employee to press the sync button.
        $strings = $this->entry('strings.js');
        foreach (['ops_reactivate_unverified', 'ops_reactivate_uncertain', 'ops_reactivate_sync_queued', 'ops_reactivate_recent',
            'ops_observed_queued', 'ops_all_sync_queued', 'ops_all_sync_failed', 'ops_autosync_queued', 'ops_event_pending'] as $key) {
            $this->assertMatchesRegularExpression("/{$key}:\\s*\\n?\\s*'([^']*)'/", $strings, "{$key} is missing");
            preg_match("/{$key}:\\s*\\n?\\s*'([^']*)'/", $strings, $m);
            $this->assertStringNotContainsString('استخدم «🔄 مزامنة LEVANT»', $m[1], "{$key} sends the employee to the sync button");
            $this->assertStringNotContainsString('اضغط «🔄 مزامنة LEVANT»', $m[1], "{$key} sends the employee to the sync button");
            $this->assertStringNotContainsString('أعد «🔄 مزامنة LEVANT»', $m[1], "{$key} sends the employee to the sync button");
            $this->assertStringNotContainsString('نفّذ «🔄 مزامنة LEVANT»', $m[1], "{$key} sends the employee to the sync button");
        }

        // It says where it runs: while a Starlink page is open, or when one opens.
        preg_match("/ops_autosync_queued:\\s*\\n?\\s*'([^']*)'/", $strings, $m);
        $this->assertStringContainsString('صفحة ستارلينك', $m[1]);
    }

    // ---- 0.9.0: one action registry, shortcuts and the LEVANT panel ---------

    public function test_the_action_registry_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-action-registry.mjs', 'the action registry is wrong');
    }

    public function test_the_keyboard_shortcuts_behave(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-shortcuts.mjs', 'the keyboard shortcuts are wrong');
    }

    public function test_the_levant_panel_model_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-overlay-model.mjs', 'the LEVANT panel model is wrong');
    }

    /**
     * The shipped content scripts in a real Chromium: one host, one key
     * handler, the pause's confirmation, the fail-closed panel, the options
     * page. Skipped — never passed silently — where Playwright has no browser.
     */
    public function test_the_menu_shortcuts_and_panel_behave_in_a_browser(): void
    {
        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/ops-overlay-browser.mjs')).' '.escapeshellarg(base_path('extension')).' 2>&1', $output, $exit);
        $report = implode("\n", $output);
        if (str_starts_with(trim($report), 'SKIPPED')) {
            $this->markTestSkipped($report);
        }

        $this->assertSame(0, $exit, "the menu, shortcuts or panel are wrong in a browser:\n".$report);
        $this->assertMatchesRegularExpression('/^\d+ cases passed$/m', $report);
    }

    /**
     * The sign-in accessibility assist (0.12.0) on a two-step Starlink login in
     * a real Chromium: the stage-1 email survives into stage 2 and across a
     * full-page navigation to the OTP step, the 3s wait runs from the Sign In
     * press, an unverifiable code is refused, an expired attempt is not resumed,
     * a CAPTCHA stops it, it is inert when disabled, and tabs never cross — and
     * the extension never submits the form. Skipped where Playwright has no
     * browser.
     */
    public function test_the_sign_in_assist_behaves_in_a_browser(): void
    {
        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/sign-in-assist-browser.mjs')).' '.escapeshellarg(base_path('extension')).' 2>&1', $output, $exit);
        $report = implode("\n", $output);
        if (str_starts_with(trim($report), 'SKIPPED')) {
            $this->markTestSkipped($report);
        }

        $this->assertSame(0, $exit, "the sign-in assist misbehaves in a browser:\n".$report);
        $this->assertMatchesRegularExpression('/^\d+ cases passed$/m', $report);
    }

    public function test_the_action_modules_ship_and_load_before_their_callers(): void
    {
        $scripts = $this->manifest()['content_scripts'];
        $auth = $scripts[0]['js'];
        $ops = $scripts[1]['js'];

        foreach (['ops/action-catalog.js', 'ops/action-registry.js'] as $module) {
            $this->assertLessThan(array_search('content.js', $auth, true), array_search($module, $auth, true), "{$module} after content.js");
            $this->assertLessThan(array_search('ops/ops.js', $ops, true), array_search($module, $ops, true), "{$module} after ops.js");
        }
        foreach (['ops/shortcuts.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js'] as $module) {
            $this->assertLessThan(array_search('ops/ops.js', $ops, true), array_search($module, $ops, true), "{$module} after ops.js");
            $this->assertNotContains($module, $auth, "{$module} is loaded by the auth helper too");
        }
        // The workspace's parts load before what uses them.
        $order = array_map(fn (string $m) => array_search($m, $ops, true), ['ops/provider-snapshot.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js', 'ops/ops.js']);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'the workspace modules load out of order');
        $this->assertSame('ops/ops.js', end($ops));

        $names = $this->entryNames();
        foreach (['ops/action-catalog.js', 'ops/action-registry.js', 'ops/shortcuts.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js', 'options-shortcuts.js'] as $file) {
            $this->assertContains($file, $names, "{$file} is not shipped");
        }

        // The options page loads the same rules the pages listen with.
        $options = $this->entry('options.html');
        $catalog = strpos($options, '<script src="ops/action-catalog.js"></script>');
        $rules = strpos($options, '<script src="ops/shortcuts.js"></script>');
        $page = strpos($options, '<script src="options-shortcuts.js"></script>');
        $this->assertIsInt($catalog);
        $this->assertIsInt($rules);
        $this->assertIsInt($page);
        $this->assertLessThan($page, $catalog);
        $this->assertLessThan($page, $rules);

        // «تغيير الباقة» (0.10.4): its rules and its sequence load before ops.js,
        // after the reactivation module whose request and selection they reuse.
        foreach (['ops/plan-change.js', 'ops/plan-change-flow.js'] as $module) {
            $this->assertContains($module, $names, "{$module} is not shipped");
            $this->assertLessThan(array_search('ops/ops.js', $ops, true), array_search($module, $ops, true), "{$module} after ops.js");
            $this->assertLessThan(array_search($module, $ops, true), array_search('ops/reactivation.js', $ops, true), "{$module} before what it reuses");
            $this->assertNotContains($module, $auth, "{$module} is loaded by the auth helper too");
        }

        // The ONE line-state classifier (0.10.6) loads before everything that asks it.
        foreach (['ops/reactivation.js', 'ops/workspace-model.js'] as $user) {
            $this->assertLessThan(array_search($user, $ops, true), array_search('ops/line-state.js', $ops, true), "{$user} before the classifier it asks");
        }
        $this->assertNotContains('ops/line-state.js', $auth);

        // The sign-in accessibility assist (0.12.0) ships in the AUTH block,
        // after content.js, and is not loaded into the account/ops world.
        $this->assertContains('ops/sign-in-assist.js', $auth, 'the sign-in assist is not shipped in the auth block');
        $this->assertGreaterThan(array_search('content.js', $auth, true), array_search('ops/sign-in-assist.js', $auth, true), 'the assist loads before content.js');
        $this->assertNotContains('ops/sign-in-assist.js', $ops, 'the assist is loaded into the ops world too');

        // The Priority writes (0.17.0): pure rules, loaded before the flow
        // that branches into them and before ops.js.
        $this->assertContains('ops/data-block-change.js', $names, 'the data-block rules are not shipped');
        $this->assertLessThan(array_search('ops/plan-change-flow.js', $ops, true), array_search('ops/data-block-change.js', $ops, true));
        $this->assertNotContains('ops/data-block-change.js', $auth, 'the data-block rules are loaded by the auth helper too');

        // The one current-cycle rule (0.20.2) lives in provider-snapshot.js
        // (cycleOf / cycleOfPool): every module that judges a Priority cycle
        // must load after it, or it judges with no rule at all.
        foreach (['ops/data-block-change.js', 'ops/workspace-model.js', 'ops/subscription-evidence.js'] as $reader) {
            $this->assertLessThan(array_search($reader, $ops, true), array_search('ops/provider-snapshot.js', $ops, true), "{$reader} loads before the cycle rule it reads");
        }
        $rules = $this->entry('ops/data-block-change.js');
        $this->assertStringNotContainsString('RecurringPerBillingCycle', $rules, 'the Priority writes keep a second copy of the cycle rule');
        $this->assertStringContainsString('snapshot.cycleOfPool(doc, poolId, at)', $rules);

        // The subscription/data-block evidence module (0.18.0): loaded before
        // the inventory report that calls it, and before ops.js.
        $this->assertContains('ops/subscription-evidence.js', $names, 'the subscription evidence module is not shipped');
        $this->assertLessThan(array_search('ops/inventory-report.js', $ops, true), array_search('ops/subscription-evidence.js', $ops, true));
        $this->assertNotContains('ops/subscription-evidence.js', $auth, 'the evidence module is loaded by the auth helper too');

        // 0.20.0: exact fixed-plan read evidence and display. 0.20.1: the panel
        // shows the money comparison (`convergence.fields.plan`) and the linked
        // commercial plan (`commercial_plan`) under their own keys — the money
        // difference is explained on a linked account, and the commercial plan
        // id is never listed raw — and the background relays the authoritative
        // `fixed_plan_match` through to the panel (dropping it let a different
        // plan read as matched). The 0.19.0 automated-plan-change kill switch
        // remains independent and unchanged. 0.20.2: a Priority line's current
        // cycle is read by Starlink's `dataBlockType` — a OneTimePurchase of a
        // recurring block's SKU is never counted as recurring — the panel and
        // the inventory keep current capacity, what renews now and the next
        // configuration apart, and «add to current cycle» is designed and
        // verified on fake reads but refused before Confirm (never sendable).
        // 0.21.0: a Priority line's blocks changed on Starlink's OWN editor
        // (`recurring-data`, `bulk-reserved-data-blocks`) are observed and
        // recorded as `data_block_change` with their path, current-cycle flag
        // and target, and synced automatically only once a fresh read shows
        // them — the evidence LEVANT's current-cycle upgrade proof reads. The
        // extension still sends no data-block write of its own.
        // 0.21.5 observes the actual fetch(Request) body without consuming
        // or replaying the employee's provider request.
        // 0.22.0 reads the account's suspension categories into the sync
        // snapshot, so LEVANT can tell a billing hold from a pause (raw
        // numbers; the server decides, and keeps its status through a hold).
        // 0.22.1 words a suspension LEVANT could not confirm, once, instead
        // of the «تعذّرت قراءة حالة الخدمة» an older extension shows for it.
        // 0.23.0 completes the billing contact to Billing + Technical and
        // names a contact from another billing day (owner, 2026-11-16).
        // 0.23.1 leaves «تنفيذ الكل»'s outcome as evidence a worker reads.
        // 0.23.2 verifies provider creation and recovers without repeating POST.
        // 0.23.3 transports provider end schedules without claiming an immediate stop.
        // 0.24.0 runs ONE billing flow for Sync, Add Billing and Execute All:
        // a wrong-day contact is replaced, proven by reads (2026-11-20).
        // 0.24.1 settles an older build's journal by the read at once (no
        // five-minute wait), and keeps reading ~17 s after Starlink accepted a
        // create its list does not show yet (M1864, 2026-11-20).
        // 0.25.0: «تقرير الجرد» carries the dish's active alerts, when it last
        // reported, and the account's suspensions; LEVANT's verdict gains
        // `service_end`, a scheduled stop LEVANT lacks (2026-11-20).
        $this->assertSame('0.25.0', $this->manifest()['version']);
    }

    /**
     * The new modules reach nothing but what they are handed. The catalog
     * and registry cannot call LEVANT or Starlink; the shortcuts read storage
     * and never write it; the panel draws and never fetches.
     */
    public function test_the_action_modules_reach_nothing_on_their_own(): void
    {
        foreach (['ops/action-catalog.js', 'ops/action-registry.js', 'ops/shortcuts.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js'] as $file) {
            $source = $this->entry($file);
            foreach (['fetch(', 'XMLHttpRequest', 'sendMessage', 'apiToken', 'Authorization', 'innerHTML', 'insertAdjacentHTML', 'outerHTML', 'eval(', 'new Function'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "{$file} reaches for {$forbidden}");
            }
            // A surface never presses a button for another.
            $this->assertStringNotContainsString('.click()', $source, "{$file} clicks something");
        }
        foreach (['ops/action-catalog.js', 'ops/action-registry.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/\bchrome\.[a-z]+\./', $this->entry($file), "{$file} touches a chrome API");
        }

        $shortcuts = $this->entry('ops/shortcuts.js');
        $this->assertStringNotContainsString('storage.local.set', $shortcuts, 'the page listener writes the shortcut settings');
        $this->assertSame(1, substr_count($shortcuts, "window.addEventListener('keydown', handler, true);"));
        $this->assertStringContainsString('if (globalThis.__levantShortcutsInstalled) return globalThis.__levantShortcutsInstalled;', $shortcuts);
        // Matched by position, never by the character typed.
        $this->assertStringNotContainsString('event.key ===', $shortcuts);
        $this->assertStringNotContainsString('event.key.', $shortcuts);

        // The shortcut settings have one writer, and it writes its own key alone.
        $options = $this->entry('options-shortcuts.js');
        $this->assertSame(1, substr_count($options, 'chrome.storage.local.set('));
        $this->assertStringContainsString('chrome.storage.local.set({ [K.STORAGE_KEY]: next });', $options);
        foreach (['apiToken', 'opsPairingEpoch', 'pairingSetToken', 'innerHTML'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $options);
        }
        foreach (['ops/ops.js', 'content.js', 'background.js'] as $file) {
            $this->assertStringNotContainsString('levantShortcutSettings', $this->entry($file), "{$file} touches the shortcut settings");
        }

        // The panel: a CLOSED root, built from text, one host id.
        $overlay = $this->entry('ops/overlay.js');
        $this->assertSame(1, substr_count($overlay, "attachShadow({ mode: 'closed' })"));
        $this->assertStringNotContainsString("mode: 'open'", $overlay);
        $this->assertStringContainsString("const HOST_ID = 'levant-overlay-host';", $overlay);
        // Every control in it answers a person's click only, like the menu's:
        // it had one listener per control (five) until the details view; now
        // every control is bound through ONE helper that asks isTrusted, and
        // nothing else in the file listens.
        //
        // 0.10.4 adds ONE keyboard listener, and it can only CLOSE «⋯»: Escape,
        // while the menu is open, and nothing else — no action runs from it.
        $this->assertSame(2, substr_count($overlay, 'addEventListener('), 'a control listens outside onPress: check it asks isTrusted');
        $this->assertStringContainsString("const onPress = (node, fn) => node.addEventListener('click', (event) => { if (event.isTrusted) fn(); });", $overlay);
        $escape = $this->functionBody($overlay, "app.addEventListener('keydown', (event) => {");
        $this->assertStringContainsString("if (event.key !== 'Escape' || !moreOpen) return;", $escape);
        $this->assertStringContainsString('setMoreOpen(false, true);', $escape);
        $this->assertStringNotContainsString('invoke', $escape);
        // pill, a view tab, refresh, minimize, an action, a details tab, a line
        // card — and «⋯»: its trigger, backdrop, close, and an item
        $this->assertSame(11, substr_count($overlay, 'onPress('), 'a control was added or removed: check it goes through onPress');
        // «⋯» runs what it offers through the registry, as every surface does.
        $this->assertStringContainsString('io.invoke(id);', $overlay);
    }

    /**
     * Every surface reaches an operation through the registry, and the menu
     * no longer carries operations of its own: one id, one implementation.
     */
    public function test_every_surface_invokes_the_registry_and_never_the_flow(): void
    {
        $ops = $this->entry('ops/ops.js');

        foreach (['btn', 'addBtn', 'dsBtn', 'pauseBtn', 'reactivateBtn', 'allBtn', 'accBtn', 'syncBtn', 'logoutBtn'] as $button) {
            $this->assertStringNotContainsString("{$button}.addEventListener(\"click\", async", $ops, "{$button} still runs an operation itself");
        }
        $this->assertStringContainsString('el.addEventListener("click", (e) => { if (e.isTrusted) void invokeAction(id, "menu"); });', $ops);
        $this->assertStringContainsString('logoutBtn.addEventListener("click", (e) => { if (e.isTrusted) void invokeAction("starlink.logout", "menu"); });', $ops);
        $this->assertStringContainsString('onInvoke: (id) => void invokeAction(id, "shortcut"),', $ops);
        $this->assertStringContainsString('invoke: (id) => void invokeAction(id, "overlay"),', $ops);
        $this->assertSame(1, substr_count($ops, 'await actions.invoke('), 'a second way into the registry appeared');

        // Each implementation is bound once.
        foreach ([
            'ops.executeAll' => 'runExecuteAllAction', 'ops.syncLevant' => 'runSyncAction', 'ops.pause' => 'runPauseAction',
            'ops.reactivate' => 'runReactivationAction', 'ops.dataSharing' => 'runDataSharingAction',
            'ops.billingContact' => 'runBillingAction', 'ops.copyReport' => 'runReportAction',
            'ops.usageAnalysis' => 'runUsageAnalysisAction',
            'ops.exportAccounts' => 'runExportAccountsAction', 'starlink.logout' => 'runLogoutAction',
        ] as $id => $function) {
            $this->assertSame(1, substr_count($ops, "actions.register(\"{$id}\""), $id);
            $this->assertSame(1, substr_count($ops, "const {$function} = async"), $function);
            $this->assertSame(1, substr_count($ops, "execute: {$function},"), "{$function} is bound more than once, or not at all");
        }

        // No button is pressed for anybody: the only .click() left is the
        // download anchor the export builds for itself.
        $this->assertSame(1, substr_count($ops, '.click()'));
        $this->assertStringContainsString('a.click();', $this->functionBody($ops, 'const downloadBytes = (filename, bytes, mime) => {'));

        // The auth helper's buttons are actions in the same registry.
        $content = $this->entry('content.js');
        $this->assertStringContainsString("btn.addEventListener('click', (e) => { if (e.isTrusted) void actions.invoke('auth.fetchCode', { source: 'button' }); });", $content);
        $this->assertStringContainsString("resetBtn.addEventListener('click', (e) => { if (e.isTrusted) void actions.invoke('auth.resetPassword', { source: 'button' }); });", $content);
        $this->assertStringNotContainsString("addEventListener('click', onGetCodeClicked)", $content);
        $this->assertStringNotContainsString("addEventListener('click', onResetPasswordClicked)", $content);

        // One route coordinator: still one interval, and no new key listener on the page.
        $this->assertSame(1, substr_count($ops, 'setInterval('));
        $this->assertStringNotContainsString('window.addEventListener("keydown"', $ops);
        $this->assertSame(1, substr_count($ops, 'window.addEventListener("popstate", reconcileRoute);'));
    }

    /**
     * The pause asked nothing and stopped a customer's service on one click.
     * It asks now, inside the flow every surface reaches, before the write.
     */
    public function test_the_pause_asks_before_it_writes(): void
    {
        $ops = $this->entry('ops/ops.js');
        $flow = $this->functionBody($ops, 'const runPauseSubscriptionFlow = async (progress = () => {}) => {');

        $ask = mb_strpos($flow, 'const confirmed = await askPause({');
        $cancel = mb_strpos($flow, 'if (!confirmed) return { paused: false, cancelled: true };');
        $write = mb_strpos($flow, 'result = await pauseSubscription(sl);');
        $this->assertIsInt($ask);
        $this->assertIsInt($cancel);
        $this->assertIsInt($write);
        $this->assertLessThan($cancel, $ask);
        $this->assertLessThan($write, $cancel, 'the stop is sent before the employee confirmed');
        // The page may have moved while the dialog was open.
        $this->assertStringContainsString('if (findServiceLineId() !== sl) throw new Error(EXT_STRINGS.ops_reactivate_refused_service_line_changed);', $flow);
        $this->assertSame(1, substr_count($ops, 'await pauseSubscription('), 'a second path sends the stop');

        // Cancel has the focus and Escape cancels: a stray Enter is not a stop.
        $dialog = $this->functionBody($ops, 'const askPause = ({ serviceLineId, accountReference }) =>');
        $this->assertStringContainsString('cancel.focus();', $dialog);
        $this->assertStringContainsString('finish(false);', $dialog);
        $this->assertStringNotContainsString('innerHTML', $dialog);
    }

    /**
     * Execute All asks LEVANT which account the page is BEFORE it writes, and
     * a definite "no" stops it; the panel's read of the page asks through the
     * worker with the evidence the page read, never an account it names.
     */
    public function test_the_panel_and_execute_all_ask_levant_through_the_worker(): void
    {
        $ops = $this->entry('ops/ops.js');
        $resolve = $this->functionBody($ops, 'const resolveLevantAccount = async (pinnedLine = null) => {');
        $this->assertStringContainsString('await ops("opsAccountContext", { aliasEvidence: logins.evidence, identity: identity })', $resolve);
        $this->assertStringContainsString('if (logins.failed) return { state: OPS_WORKSPACE_MODEL.STATE.UNAVAILABLE', $resolve);
        // Twice: the panel's account, and LEVANT's naming of one read for the
        // writes that pick a product (a Standby reactivation, «تغيير الباقة»)
        // — the same evidence, plus the line's own product and every product
        // Starlink offers (0.10.6, both writes since 0.10.7).
        $this->assertSame(2, substr_count($ops, 'await ops("opsAccountContext"'));
        $packages = $this->functionBody($ops, 'const levantPlans = async (state) => {');
        $this->assertStringContainsString("const res = await ops(\"opsAccountContext\", {\n      aliasEvidence: logins.evidence,\n      identity: device.ok ? device : null,\n      plan: current ?", $packages);
        $this->assertStringContainsString('      offered: offered,', $packages);
        $this->assertStringContainsString('current: res.providerPlan ? res.providerPlan.package : null,', $packages);
        // Bound to the product LEVANT's answer says it named — never to what
        // this file remembers asking (0.10.7).
        $this->assertStringContainsString('currentProductId: res.providerPlan ? res.providerPlan.productId : null,', $packages);
        // ... and how LEVANT knows that product, the server's word alone (0.10.8).
        $this->assertStringContainsString('currentSource: res.providerPlan ? res.providerPlan.source : null,', $packages);
        $this->assertStringNotContainsString('englishDescription', $packages, 'a field no change-options read was seen to carry');
        $this->assertStringContainsString('levantPlans: levantPlans,', $this->functionBody($ops, 'const runPlanChangeFlow = async (progress) => {'));
        $this->assertStringContainsString('if (logins.failed) return null;', $packages);
        $this->assertStringContainsString('.filter((r) => r && typeof r.productId === "string" && r.isStandby !== true)', $packages);
        $this->assertStringContainsString('return (await levantRefusal()) || true;', $ops);

        // The screen's read is the workspace's, handed the page's GET and the
        // worker — and the worker is asked one thing.
        $controller = $this->entry('ops/workspace-controller.js');
        $this->assertStringContainsString("    get: apiGet,\n    telemetry: queryTelemetry,\n    worker: ops,\n", $ops);
        $this->assertSame(1, substr_count($controller, 'io.worker('));
        // 0.10.3: the SELECTED line's product rides along, raw, so LEVANT can
        // name the live plan and the screen compare it with LEVANT's record.
        // It comes from the line the read selected and from nowhere else.
        // 0.10.10: the whole read goes too — the same `snapshot` this run
        // collected — so «متزامن» is LEVANT's verdict on every provider-backed
        // field, not a subset compared on the screen.
        $this->assertStringContainsString("await io.worker('opsAccountContext', { aliasEvidence: snapshot.alias_evidence, identity, plan, snapshot })", $controller);
        $this->assertStringContainsString('const subscription = line && line.subscription ? line.subscription : null;', $controller);
        $this->assertStringContainsString('const plan = subscription ? { productId: subscription.product_id, productDescription: subscription.product_description } : null;', $controller);
        $refresh = $this->functionBody($controller, 'async function run(reason) {');
        $this->assertStringContainsString('P.collect({', $refresh, 'the screen scrapes Starlink a second way');
        $this->assertStringContainsString('if (!current()) return;', $refresh);
        foreach (['fetch(', 'method:', 'opsProviderSync', 'opsReserveBilling', 'pauseSubscription', 'sendReactivation', 'postBillingContact', 'invoke('] as $write) {
            $this->assertStringNotContainsString($write, $refresh, "the screen's read reaches a write: {$write}");
            $this->assertStringNotContainsString($write, $controller, "the workspace reaches a write: {$write}");
        }

        $background = $this->entry('background.js');
        $this->assertStringContainsString("  opsAccountContext: handleOpsAccountContext,\n", $background);
        $handler = $this->functionBody($background, 'async function handleOpsAccountContext({ identity, aliasEvidence, plan, offered, snapshot }) {');
        $request = $this->functionBody($handler, "opsRequest('POST', '/api/starlink/operations/account-context', {");
        // Exactly the device the worker rebuilds, the line's product as two
        // bounded raw strings (0.10.3), the offered products only when asked
        // (0.10.6), the page's read rebuilt as a sync's evidence when the
        // workspace has one (0.10.10), and the bounded logins.
        $this->assertSame(
            "opsRequest('POST', '/api/starlink/operations/account-context', {\n    ...opsIdentityBody(identity),\n    ...opsPlanEvidence(plan),\n    ...(offeredProducts ? { offered_products: offeredProducts } : {}),\n    // The whole page read, for LEVANT to judge «متزامن» with Provider Sync's\n    // own decision (0.10.10). Only when the workspace has one.\n    ...(opsObject(snapshot) ? { provider_snapshot: opsSnapshotEvidence(snapshot) } : {}),\n    alias_evidence: aliases,\n  }",
            $request,
        );
        $offered = $this->functionBody($background, 'function opsOfferedProducts(offered) {');
        $this->assertStringContainsString('if (!Array.isArray(offered) || offered.length > OPS_OFFERED_MAX) return null;', $offered);
        $this->assertStringContainsString('const OPS_OFFERED_MAX = 24;', $background);
        $this->assertSame(OperationsAccountContextRequest::OFFERED_MAX, 24, 'the worker and the server bound the list differently');
        // The answer names only what was asked, as one of the two packages.
        $plans = $this->functionBody($background, 'function opsOfferedPlans(plans, asked) {');
        $this->assertStringContainsString('...(Number.isInteger(p.commercial_plan_id) && p.commercial_plan_id > 0 ? { commercial_plan_id: p.commercial_plan_id } : {}),', $plans);
        // How LEVANT names products: known ids, descriptions, or an admin mapping bound to a published plan.
        $this->assertStringContainsString("const OPS_PRODUCT_PLAN_SOURCES = new Set(['known_product_id', 'description', 'unknown', 'commercial_mapping']);", $background);
        $this->assertStringContainsString('providerPlan: live ? { productId: opsText(live.product_id, 128), package: opsPlanPackage(live.package), source: opsProductPlanSource(live.source),', $handler);
        $this->assertStringContainsString('commercialPlanId: live.commercial_plan_id', $handler);
        // The claim carries both product ids, checked against the id grammar.
        $claimHandler = $this->functionBody($background, 'async function handleOpsPlanChangeClaim({ identity, aliasEvidence, serviceLineId, request, products }) {');
        $this->assertStringContainsString('current_product_id: currentProduct,', $claimHandler);
        $this->assertStringContainsString('target_product_id: targetProduct,', $claimHandler);
        $this->assertStringContainsString('service_line_id: pinnedServiceLineId,', $claimHandler);
        $this->assertStringContainsString('subscription_reference_id: subscriptionReferenceId,', $claimHandler);
        // Two different products, save one case (0.17.0): a change of a
        // Priority line's monthly blocks keeps its product, so it names the
        // same one twice — and only it may, with two distinct configurations.
        $this->assertStringContainsString('|| !currentProduct || !targetProduct || (currentProduct === targetProduct) !== recurring || !subscriptionReferenceId || !pinnedServiceLineId) {', $claimHandler);
        $this->assertStringContainsString("const recurring = !!(blocks && blocks.kind === 'recurring' && Number.isSafeInteger(r.current_configuration_id)\n    && Number.isSafeInteger(r.target_configuration_id) && r.current_configuration_id !== r.target_configuration_id);", $claimHandler);
        $this->assertStringContainsString('!askedIds.has(p.product_id)', $plans);
        $evidence = $this->functionBody($background, 'function opsPlanEvidence(plan) {');
        $this->assertStringContainsString('const id = opsText(p.productId, 128);', $evidence);
        $this->assertStringContainsString('const description = opsText(p.productDescription, OPS_CONTEXT_TEXT_MAX);', $evidence);
        $this->assertStringNotContainsString('package', $evidence, 'the page names a plan to LEVANT');
        // The answer is rebuilt from known keys, never handed on whole — the
        // plans only as LEVANT's two packages.
        $this->assertStringContainsString('const account = opsAccountContextView(res.data.account);', $handler);
        $this->assertStringContainsString('const live = opsObject(res.data.provider_plan);', $handler);
        $this->assertStringContainsString("const OPS_PLAN_PACKAGES = new Set(['100gb', 'unlimited']);", $background);
        // 0.10.4: a server that does not send `plan` leaves it ABSENT — "not
        // reported" — instead of null, which the panel says as "withheld".
        $view = $this->functionBody($background, 'function opsAccountContextView(account) {');
        $this->assertStringContainsString("...(Object.prototype.hasOwnProperty.call(details, 'plan') ? {", $view);
        // 0.10.6: the device comparison reaches the panel — it was dropped
        // here once, so the chip could never see it — rebuilt from the three
        // known fields and states.
        $this->assertStringContainsString('device_comparison: opsDeviceComparison(details.device_comparison),', $view);
        $device = $this->functionBody($background, 'function opsDeviceComparison(raw) {');
        $this->assertStringContainsString("state: OPS_DEVICE_FIELD_STATES.has(f.state) ? f.state : 'unknown',", $device);
        $this->assertStringContainsString("const OPS_DEVICE_FIELDS = ['serial', 'kit', 'ut'];", $background);
        $this->assertStringNotContainsString('res.data,', $handler);
    }

    /**
     * The worker's account-context relay, executed (0.10.6): the device
     * comparison rebuilt and passed on — it was once dropped here, so the
     * panel could never see it — the offered products sent raw and bounded,
     * and LEVANT's naming returned only for what was asked.
     */
    public function test_the_worker_relays_account_context_exactly(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-account-context-worker.mjs', 'the worker\'s account-context relay is wrong');
    }

    /**
     * Home alone names the line, from the account's own list (observed on the
     * live site 2026-10-02: Starlink's Home reads it before drawing anything),
     * and several lines are a question — never row zero.
     */
    public function test_home_names_the_line_from_the_accounts_own_list(): void
    {
        $snapshot = $this->entry('ops/provider-snapshot.js');
        $this->assertStringContainsString("const LINES_URL = '/api/webagg/v2/accounts/service-lines';", $snapshot);
        // The only place a list's first line may become THE line: one line, on a list that finished.
        $this->assertSame(1, substr_count($snapshot, 'lines[0].service_line_id'));
        $this->assertStringContainsString("if (lines.length === 1 && list.complete) return answer('single', lines[0].service_line_id);", $snapshot);
        $this->assertStringNotContainsString('results[0]', $snapshot);

        // The line bootstrap moved from ops.js into the workspace (0.10.0);
        // what it must do did not move with it.
        $ops = $this->entry('ops/ops.js');
        $this->assertStringNotContainsString('const readLineContext', $ops);
        $controller = $this->entry('ops/workspace-controller.js');
        $read = $this->functionBody($controller, 'async function run(reason) {');
        $this->assertStringContainsString('await Promise.all([P.listServiceLines(read), P.collectAliasEvidence(read)]);', $read);
        $this->assertStringContainsString('P.chooseServiceLine({', $this->functionBody($controller, 'function contextFrom(href, list, logins, confirmed = true) {'));
        $this->assertStringContainsString('const current = () => g === generation && io.onPage() && io.href() === href;', $read, 'an answer for a page already left is kept');
        // Every line-bound action reads the lines first when this page has not
        // been read — on a press. The screen asking which buttons to offer
        // reads nothing more: once per button against a broken session was a
        // burst of reads.
        $this->assertStringContainsString('if (await lineFor(context)) return true;', $this->functionBody($ops, 'const onAccountLine = async (context) => {'));
        $this->assertStringContainsString('const lineFor = async (context) => (context && context.phase === "display" ? findServiceLineId() : ensureServiceLine());', $ops);
        $this->assertStringContainsString('const ensureServiceLine = async () => (workspace ? workspace.ensureServiceLine() : null);', $ops);

        $this->assertLessThan(
            mb_strpos($read, 'P.collect({'),
            mb_strpos($read, 'P.listServiceLines(read)'),
            'the snapshot is read before the line is known',
        );
        $this->assertStringContainsString('serviceLineId: sl,', $read);
        $this->assertStringContainsString('const sl = context.serviceLineId;', $read);
    }

    /**
     * LEVANT is the screen: full viewport, expanded unless the employee
     * minimized it on this visit, one layer below this extension's own dialogs.
     */
    public function test_levant_is_the_full_screen_and_its_dialogs_stay_above_it(): void
    {
        $overlay = $this->entry('ops/overlay.js');
        $this->assertStringContainsString('let minimized = false;', $overlay);
        $this->assertStringContainsString('.app { position: fixed; inset: 0; z-index: 2147483646;', $overlay);
        // The dialogs, the toast and the menu are at the top layer, above it.
        $this->assertStringNotContainsString('2147483647', $overlay);
        $this->assertGreaterThan(0, substr_count($this->entry('ops/ops.css'), 'z-index: 2147483647;'));
        // The minimized choice is not stored: arriving on the page opens LEVANT again.
        $this->assertStringNotContainsString('chrome.storage', $overlay);
        $ops = $this->entry('ops/ops.js');
        $follow = $this->functionBody($ops, 'const overlayFollowRoute = () => {');
        $this->assertStringContainsString('if (arriving) overlay.setMinimized(false, false);', $follow);
        $this->assertStringContainsString("      overlay.resetView();\n      void workspace.arrive();", $follow);
        $this->assertStringContainsString('if (overlayPage !== null) workspace.leave();', $follow);
        $this->assertStringNotContainsString('levantOverlayCollapsed', $ops);
    }

    // ---- 0.10.0: the workspace — bounded bootstrap, main view and details ---

    public function test_the_workspace_bootstrap_behaves(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-workspace.mjs', 'the workspace bootstrap is wrong');
    }

    public function test_the_provider_reads_behave(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-provider-reads.mjs', 'a provider read is wrong');
    }

    /**
     * 0.9.1 drew the first answer of a session that was not up yet and never
     * read again: the employee pressed «تحديث» on every sign-in. The fix is a
     * bounded retry — never a poll — and it must stay bounded.
     */
    public function test_the_start_up_retry_is_bounded_and_never_a_poll(): void
    {
        $controller = $this->entry('ops/workspace-controller.js');
        $this->assertStringContainsString('const RETRY_DELAYS_MS = Object.freeze([1000, 2000, 3000, 5000]);', $controller);
        $this->assertStringContainsString('const READY_WINDOW_MS = 30000;', $controller);
        $this->assertStringContainsString('const READY_READS = 2;', $controller);
        $this->assertStringContainsString('const TRANSIENT_REASON = /^(?:http_401|http_403|http_408|http_425|http_429|http_5\\d\\d|network|unreadable)$/;', $controller);
        // One timer, scheduled only while the budget lasts; no interval anywhere.
        $this->assertSame(1, substr_count($controller, 'io.setTimer('));
        $this->assertStringContainsString('if (attempts < RETRY_DELAYS_MS.length) {', $controller);
        $this->assertStringNotContainsString('setInterval', $controller);
        $this->assertStringContainsString('if (transientAt === null || io.now() > readyUntil || readyReads >= READY_READS) return;', $controller);

        // Readiness is Starlink's own read finishing: timing and status only, no body.
        $ops = $this->entry('ops/ops.js');
        $observe = $this->functionBody($ops, 'const observeReadiness = (callback) => {');
        $this->assertStringContainsString('observer.observe({ type: "resource" });', $observe);
        $this->assertStringContainsString('entry.responseStatus === 200 && READINESS_READ.test(entry.name)', $observe);
        $this->assertStringContainsString('return () => observer.disconnect();', $observe);
        foreach (['fetch(', '.json(', 'body', 'serverTiming'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $observe, "readiness reads {$forbidden}");
        }
        $this->assertSame(1, substr_count($ops, 'setInterval('), 'a second interval appeared');
        // An action asked while Starlink is still coming up says so, and runs nothing.
        $this->assertStringContainsString('if (!lines || lines.verdict === "transient") return refuse("starlink_loading", EXT_STRINGS.act_refused_starlink_loading);', $ops);
    }

    /**
     * What the workspace shows is narrowed where it is read: a payment method
     * is present or not, a payment row names nobody, no card detail has a
     * field to land in, and nothing here can change a plan or command a dish.
     */
    public function test_the_workspace_shows_no_payment_detail_and_writes_nothing(): void
    {
        $reads = $this->entry('ops/provider-reads.js');
        $paymentRow = $this->functionBody($reads, 'function payments(payload) {');
        foreach (['customerFullName', 'customerEmail', 'customerPhone', 'processorChargeId', 'paymentMethod', 'publicId'] as $field) {
            $this->assertStringNotContainsString($field, $paymentRow, "a payment row reads {$field}");
        }
        $method = $this->functionBody($reads, 'function paymentMethodPresent(payload) {');
        $this->assertStringContainsString('return Boolean(', $method);
        foreach (['ops/provider-reads.js', 'ops/workspace-model.js', 'ops/workspace-controller.js', 'ops/overlay.js'] as $file) {
            $source = $this->entry($file);
            foreach (['last4', 'lastFour', 'cardType', 'cardholder', 'cardBrand', 'expiration'] as $field) {
                $this->assertStringNotContainsStringIgnoringCase($field, $source, "{$file} names {$field}");
            }
        }

        // Plans are SHOWN in the details, never chosen there: the details read
        // no write URL. Automated plan change is no longer an employee action.
        $catalog = $this->entry('ops/action-catalog.js');
        $ids = array_values(array_filter(explode("\n", $catalog), fn (string $l) => str_contains($l, "id: '")));
        $this->assertSame([], array_values(array_filter($ids, fn (string $l) => preg_match('/plan/i', $l) === 1)));
        $this->assertStringNotContainsString('actions.register("ops.planChange"', $this->entry('ops/ops.js'));
        $this->assertStringNotContainsString('slrc-plan-btn', $this->entry('ops/ops.js'));
        $this->assertStringNotContainsString('/update', $reads);
        // Device health: the device COMMAND channel (Device/Handle, which also
        // carries reboot and stow) is never used. Starlink's telemetry CACHE
        // query is — it was shown to be a read on the live site before it was
        // (a filter body, a cache path, telemetry columns back, sent by
        // Starlink's own page on view) — through ONE fixed door in ops.js:
        // fixed URL, body built there from checked device ids.
        foreach (['ops/provider-reads.js', 'ops/workspace-controller.js', 'ops/ops.js'] as $file) {
            $this->assertStringNotContainsString('Device/Handle', $this->entry($file), "{$file} reaches the device command channel");
        }
        $ops = $this->entry('ops/ops.js');
        $this->assertSame(1, substr_count($ops, '/api/device-data/'), 'a second telemetry route appeared');
        $this->assertStringContainsString('const TELEMETRY_URL = "/api/device-data/cache/v1/telemetry/external";', $ops);
        $door = $this->functionBody($ops, 'const queryTelemetry = async (deviceIds) => {');
        $this->assertStringContainsString('const ids = (Array.isArray(deviceIds) ? deviceIds : []).filter((id) => typeof id === "string" && TELEMETRY_DEVICE.test(id)).slice(0, 5);', $door);
        $this->assertStringContainsString('body: JSON.stringify({ filters: [{ operator: "in", field: "DeviceId", value: ids }] }),', $door);
        $this->assertStringContainsString('const TELEMETRY_DEVICE = /^(?:ut[0-9a-f]{8}-[0-9a-f]{8}-[0-9a-f]{8}|Router-[0-9A-Fa-f]{16,32})$/;', $ops);
        $this->assertStringContainsString('    telemetry: queryTelemetry,', $ops);
        $controller = $this->entry('ops/workspace-controller.js');
        $this->assertSame(1, substr_count($controller, 'io.telemetry('), 'the workspace asks for telemetry twice per read');
    }

    /**
     * 0.10.1: after a billing contact from its shortcut every account button
     * stayed disabled («هذا الإجراء غير متاح الآن») long after the cool-down —
     * the screen had read the page inside it and stored the registry's
     * "another operation is running" as each action's availability. What an
     * action says about the page and whether it can start this instant are
     * now two answers: the first is kept, the second is asked live and its
     * end is broadcast. `ops-action-registry.mjs` and the Chromium harness
     * run the owner's case; this pins the shape that makes it hold.
     */
    public function test_a_lock_is_never_stored_as_an_actions_availability(): void
    {
        $registry = $this->entry('ops/action-registry.js');
        $semantic = $this->functionBody($registry, 'async function semanticAvailability(id, context = {}) {');
        foreach (['lockRefusal', 'locked', 'groupHolder', 'contextAlive'] as $transient) {
            $this->assertStringNotContainsString($transient, $semantic, "semantic availability reads {$transient}");
        }
        $this->assertStringNotContainsString('async function availability(', $registry);
        $this->assertStringContainsString("      semanticAvailability,\n", $registry);
        // Every lock taken and every lock given back is broadcast.
        $invoke = $this->functionBody($registry, 'async function invoke(id, { source = \'unknown\', context = {} } = {}) {');
        $this->assertStringContainsString("      if (group) groupHolder.set(group, id);\n      notify(id);", $invoke);
        $this->assertStringContainsString("        if (group && groupHolder.get(group) === id) groupHolder.delete(group);\n        notify(id);", $invoke);

        $ops = $this->entry('ops/ops.js');
        $this->assertStringContainsString('answers[entry.id] = await actions.semanticAvailability(entry.id, display);', $ops);
        $this->assertStringNotContainsString('actions.availability(', $ops);

        $overlay = $this->entry('ops/overlay.js');
        $render = $this->functionBody($overlay, 'function renderActions() {');
        $this->assertStringContainsString('const blocked = io.registry.blocked(id);', $render);
        $this->assertStringContainsString('b.disabled = blocked !== null || refused || !answer;', $render);
        $this->assertStringContainsString("act_wait_current_operation: 'انتظر انتهاء العملية الحالية',", $this->entry('strings.js'));
    }

    /**
     * 0.10.2: a line out of priority data. Starlink says it in ONE place — its
     * own alert on the dish in the telemetry cache answer, named
     * `data_overage_rate_limited` by the enum that answer carries (live,
     * 2026-10-03, code 97: "Starlink is rate limited as it is out of priority
     * data."). It is read by that name, never inferred from usage numbers,
     * and never becomes the service's status. The executed cases are in
     * `ops-provider-reads.mjs`, `ops-overlay-model.mjs` and the Chromium harness.
     */
    public function test_out_of_priority_data_is_starlinks_own_alert_read_by_name(): void
    {
        $reads = $this->entry('ops/provider-reads.js');
        $this->assertStringContainsString("const RATE_LIMITED = 'data_overage_rate_limited';", $reads);
        $this->assertStringContainsString("alertCodes('u', dishRow.cell('ActiveAlerts')).includes(RATE_LIMITED)", $reads);
        $this->assertDoesNotMatchRegularExpression('/includes\(97\)|=== 97\b/', $reads, 'the alert is matched by number');
        $model = $this->entry('ops/workspace-model.js');
        $this->assertStringContainsString('const rateLimited = Boolean(dishRead && dishRead.rateLimited === true);', $model);
        // The service's own status row is untouched by it.
        $this->assertStringContainsString("row('overlay_field_provider_status', lineValue(state ? S['overlay_provider_' + state] : null)),", $model);
    }

    /**
     * One `Object.assign(Object.create(null), { 'id': 'value', ... })` table
     * from a module, as id => value — bounded by its own braces.
     *
     * @return array<string, string>
     */
    private function planTable(string $module, string $name): array
    {
        $start = strpos($module, "const {$name} = Object.assign(Object.create(null), {");
        $this->assertIsInt($start, "{$name} is not a plain table any more");
        $block = substr($module, $start, (int) strpos($module, '});', $start) - $start);
        preg_match_all("/'(cy-[a-z0-9-]+)': '([^']+)'/u", $block, $m);

        return array_combine($m[1], $m[2]);
    }

    /**
     * 0.11.0: «تحليل الاستهلاك». The policy, the parser and the report are
     * executed by `ops-usage-analysis.mjs`; the cached read, the line switch
     * and the details tab by `ops-workspace.mjs`; the copy and the panel by
     * `ops-overlay-browser.mjs`. Pinned here: it is a read in the catalog, it
     * reaches Starlink only through the read the screen already makes, and
     * it writes nothing anywhere.
     */
    public function test_the_usage_analysis_is_a_read_that_asks_nothing_new(): void
    {
        $this->assertHarnessPasses('tests/Support/ops-usage-analysis.mjs', 'the usage analysis is wrong');

        $catalog = $this->entry('ops/action-catalog.js');
        $entry = substr($catalog, (int) strpos($catalog, "id: 'ops.usageAnalysis',"), 400);
        $this->assertStringContainsString("risk: 'read',", $entry);
        $this->assertStringContainsString('exclusive: null,', $entry);
        $this->assertStringContainsString("shortcut: '',", $entry);

        // The policy module is handed cycles: it can ask nobody anything.
        $policy = $this->entry('ops/usage-analysis.js');
        foreach (['fetch(', 'XMLHttpRequest', 'sendMessage', 'apiGet', 'read(', 'clipboard', 'document.'] as $reach) {
            $this->assertStringNotContainsString($reach, $policy, "usage-analysis.js reaches for {$reach}");
        }
        foreach (['GREEN_RECENT_MAX_GB: 80,', 'GREEN_RECENT_AVG_GB: 70,', 'HIGH_GB: 100,', 'RED_MIN_HIGH_CYCLES: 2,', 'GREEN_MAX_HIGH_CYCLES: 1,', 'REVIEW_FIRST_MONTH: 1,', 'REVIEW_LAST_MONTH: 9,'] as $threshold) {
            $this->assertSame(1, substr_count($policy, $threshold), "{$threshold} is not the policy's one constant");
        }

        // The history is the screen's own usage document, through this read's reader.
        $controller = $this->entry('ops/workspace-controller.js');
        $analysis = $this->functionBody($controller, 'async function usageAnalysisOf(read, g, acc, sl) {');
        $this->assertStringContainsString('cycles = R.usageCycles(await read(R.URLS.usage(acc, sl)));', $analysis);
        // Two readers of the URL — the screen's settle and this — and no third path.
        $this->assertSame(2, substr_count($controller, 'R.URLS.usage('), 'a new usage read path appeared');
        $this->assertStringContainsString('if (g !== generation || read !== reader || readerAccount !== acc || readerLine !== sl) return { stale: true };', $analysis);

        // The action copies and shows; it requests nothing itself.
        $ops = $this->entry('ops/ops.js');
        $run = $this->functionBody($ops, 'const runUsageAnalysisAction = async (ctx) => {');
        foreach (['fetch(', 'apiGet(', 'apiPost(', 'opsRequest(', 'ops("', 'sendMessage'] as $request) {
            $this->assertStringNotContainsString($request, $run, "the usage action makes a request ({$request})");
        }
        $this->assertStringContainsString('await workspace.analyzeUsage()', $run);
        $this->assertStringContainsString('await copyToClipboard(report);', $run);
        $this->assertStringContainsString('actions.register("ops.usageAnalysis", { available: onAccountLine, execute: runUsageAnalysisAction, cooldownMs: 2000 });', $ops);
    }

    private function assertHarnessPasses(string $script, string $message): void
    {
        $this->assertFileExists(base_path($script));

        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path($script)).' '.escapeshellarg(base_path('extension')).' 2>&1', $output, $exit);
        $report = implode("\n", $output);

        $this->assertSame(0, $exit, "{$message}:\n".$report);
        $this->assertStringContainsString('cases passed', $report);
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array<string,mixed> */
    private function manifest(): array
    {
        return json_decode($this->entry('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function entry(string $name): string
    {
        $zip = $this->zip();
        $contents = $zip->getFromName($name);
        $zip->close();

        $this->assertIsString($contents, "the package is missing {$name}");

        return $contents;
    }

    /**
     * One function's source, so an assertion can be about THAT function.
     *
     * A whole-file `assertStringNotContainsString` is the check that cannot
     * fail usefully: it passes only while no other function in a 2,000-line
     * file happens to contain the string, and it fails for reasons that have
     * nothing to do with what is being asserted.
     *
     * Brace-counted from the opening line to its matching close. Adequate here
     * because these are ordinary function bodies with no braces inside string
     * literals; it is a test helper, not a parser.
     */
    private function functionBody(string $source, string $opening): string
    {
        $start = strpos($source, $opening);
        $this->assertIsInt($start, "the source no longer contains: {$opening}");

        $depth = 0;
        for ($i = $start + strlen($opening) - 1, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        $this->fail("unbalanced braces after: {$opening}");
    }

    /** @return list<string> */
    private function entryNames(): array
    {
        $zip = $this->zip();
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    /** @return array<string,string> every shipped text file, keyed by name */
    private function textEntries(): array
    {
        $zip = $this->zip();
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('/\.(js|json|html|css|md)$/', $name) === 1) {
                $out[$name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();

        $this->assertNotEmpty($out, 'the package has no readable files — the scan would pass vacuously');

        return $out;
    }

    private function zip(): ZipArchive
    {
        $path = storage_path('app/private/extensions/starlink-mail-helper.zip');
        $this->assertFileExists($path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'the package could not be opened');

        return $zip;
    }
}
