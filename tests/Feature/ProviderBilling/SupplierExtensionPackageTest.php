<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use Tests\TestCase;

/**
 * The supplier package: what ships, and what must never.
 *
 * This folder goes to an external party who unzips it and loads it themselves.
 * There is no such thing as a secret in a folder somebody else opened — the
 * ops-report bot token proved that here already
 * (`.claude/rules/chrome-extension.md`) — so the package is scanned
 * rather than trusted.
 */
final class SupplierExtensionPackageTest extends TestCase
{
    private const KEY = 'levant-supplier-billing';

    public function test_the_recipe_exists_and_is_its_own_package(): void
    {
        $recipes = config('extensions_packaging.extensions');

        $this->assertArrayHasKey(self::KEY, $recipes);
        $this->assertSame('extensions/levant-supplier-billing', $recipes[self::KEY]['source']);

        $outputs = array_map(static fn (array $r): string => $r['output'], $recipes);
        $this->assertSame(count($outputs), count(array_unique($outputs)),
            'each extension writes its own ZIP; a shared path would overwrite one with another');

        $this->assertNotSame(
            $recipes['starlink-mail-helper']['output'],
            $recipes[self::KEY]['output'],
            'the supplier package is separate from the employee one',
        );
    }

    public function test_no_shipped_file_carries_a_credential(): void
    {
        $patterns = [
            'telegram bot token' => '/\b\d{8,10}:AA[A-Za-z0-9_\-]{30,}\b/',
            'hardcoded bearer' => '/Bearer\s+[A-Za-z0-9]{16,}/',
            'sanctum token' => '/\b\d+\|[A-Za-z0-9]{40,}\b/',
            'assigned secret' => '/(?:api[_-]?key|bot[_-]?token|client[_-]?secret|password)\s*[:=]\s*[\'"][^\'"]{8,}[\'"]/i',
        ];

        foreach ($this->shippedFiles() as $relative => $path) {
            $contents = (string) file_get_contents($path);
            foreach ($patterns as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $contents),
                    "{$relative} looks like it contains a {$label}");
            }
        }
    }

    public function test_every_allowed_file_exists_and_nothing_ships_unlisted(): void
    {
        $recipe = config('extensions_packaging.extensions.'.self::KEY);
        $source = base_path($recipe['source']);

        foreach ($recipe['allowed_files'] as $file) {
            $this->assertFileExists($source.'/'.$file);
        }

        $onDisk = array_values(array_filter(
            scandir($source) ?: [],
            static fn (string $f): bool => is_file($source.'/'.$f),
        ));

        sort($onDisk);
        $allowed = $recipe['allowed_files'];
        sort($allowed);

        $this->assertSame($allowed, $onDisk,
            'a file on disk that the recipe does not list is either missing from the package '
            .'or should not be in the folder');
    }

    public function test_the_manifest_holds_the_mv3_invariants(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(base_path('extensions/levant-supplier-billing/manifest.json')),
            true,
        );

        $this->assertSame(3, $manifest['manifest_version']);
        $this->assertArrayHasKey('service_worker', $manifest['background']);

        // Never <all_urls>. The provider's origin is what this tool touches; the
        // LEVANT host is requested at pairing time and granted by the user.
        foreach ($manifest['host_permissions'] as $origin) {
            $this->assertStringContainsString('starlink.com', $origin);
        }

        // The package must not name a third-party service in its display copy —
        // an installed extension's name is visible outside the company.
        foreach (['name', 'description'] as $field) {
            $this->assertStringNotContainsStringIgnoringCase('starlink', $manifest[$field]);
            $this->assertStringNotContainsStringIgnoringCase('telegram', $manifest[$field]);
        }

        // A pinned key would tie the supplier's install to a stable extension ID
        // for no benefit; only the mail helper needs that, and its pairing
        // depends on it.
        $this->assertArrayNotHasKey('key', $manifest);
    }

    public function test_the_panel_never_writes_untrusted_markup(): void
    {
        foreach ($this->shippedFiles() as $relative => $path) {
            if (! str_ends_with($relative, '.js')) {
                continue;
            }
            // Comments are stripped first. The panel's own code explains why it
            // uses `textContent` and NEVER `innerHTML`, and a scan that read
            // that sentence as a violation would make the honest comment the
            // thing that fails the build.
            $code = $this->withoutComments((string) file_get_contents($path));

            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write'] as $sink) {
                $this->assertStringNotContainsString($sink, $code,
                    "{$relative} uses {$sink}; provider-controlled text must go through textContent");
            }
        }
    }

    /**
     * Block and line comments removed, so a scan reads code rather than prose.
     *
     * Crude on purpose: it does not understand strings or regex literals, which
     * means it can only ever remove MORE than it should — and removing more can
     * only make this test miss a violation, never invent one. A missed violation
     * is caught by review; a false one trains people to disable the check.
     */
    /**
     * The billing day is COERCED, never gated on its JavaScript type.
     *
     * The defect this pins: the payload read
     * `typeof state.provider.billingDayOfMonth === 'number'` and dropped
     * anything else, so a provider response serialising the day as `"7"` sent
     * no day at all — and تاريخ الاستحقاق stayed empty on a row whose cycle had
     * resolved perfectly well. The server has always accepted a numeric string;
     * the client was the strict half, which is the wrong way round for evidence
     * it merely relays.
     *
     * `extension/ops/account-context.js` has coerced this since it was written,
     * and the two extensions read the same field off the same endpoint.
     *
     * Static, because what is being proved is the absence of a comparison.
     *
     * ## What changed when the transition payload was retired
     *
     * The coercing helper existed for the TOP-LEVEL `billing_day_of_month` key,
     * which was transitional and now has no reader on the server. Both are
     * gone, so there is no client-side gate left to get wrong: the day travels
     * inside `provider_current_cycle` exactly as the provider serialised it and
     * `BillingDueDate::day()` does the coercion, on the side where it is tested.
     *
     * The type-gate assertion stays, because the defect it records is about a
     * CLIENT deciding what counts as a day, and that would be just as wrong
     * applied to the cycle document.
     */
    public function test_the_billing_day_is_relayed_rather_than_type_gated(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringNotContainsString(
            "typeof state.provider.billingDayOfMonth === 'number'",
            $panel,
            'the billing day is gated on its JavaScript type again',
        );

        $this->assertStringNotContainsString(
            'billing_day_of_month:',
            $panel,
            'the retired transitional billing-day key is being sent again',
        );

        $this->assertStringContainsString(
            'billingDayOfMonth: c.billingDayOfMonth',
            $panel,
            'the cycle document no longer relays the provider billing day',
        );
    }

    /**
     * The 1-28 rule is the SERVER's and is not duplicated in the client.
     *
     * A client that silently dropped a 29 would hide a provider anomaly instead
     * of letting the boundary refuse it and say so.
     */
    public function test_the_panel_does_not_enforce_the_provider_day_ceiling(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringNotContainsString('> 28', $panel);
        $this->assertStringNotContainsString('<= 28', $panel);
    }

    private function withoutComments(string $source): string
    {
        $noBlocks = preg_replace('#/\*.*?\*/#s', '', $source) ?? $source;

        return preg_replace('#(^|\s)//[^\n]*#', '$1', $noBlocks) ?? $noBlocks;
    }

    /**
     * The daily view, run under Node against the file that ships.
     *
     * A static scan cannot tell whether a money view is calculating; this feeds
     * the module a payload whose subtotals are arithmetically WRONG and asserts
     * it prints them anyway. A view that recomputed would "fix" them and fail.
     *
     * It also covers the invoice selector and the date table, for the same
     * reason: "the panel renders a dropdown" is not the property that matters —
     * "the label says 13 سبتمبر 2026 while the value sent stays 2026-09-13" is.
     */
    /**
     * The payment-history walk actually runs.
     *
     * The defect it exists for: `readPaymentHistory` referenced `A` — a `const`
     * declared inside a DIFFERENT function — so the first page threw
     * `ReferenceError`, the caller's blanket catch turned it into an empty
     * array, and every capture since the feature shipped recorded
     * `no_payment_history`. It never worked in 0.8.0, 0.8.1 or 0.8.2.
     *
     * No static check could see it: the identifier is there, on a line that
     * reads correctly. Only executing the function finds an unbound name, which
     * is what this harness does against the shipped file.
     */
    public function test_the_retired_payment_history_guard_runs_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-payment-history.mjs');

        $this->assertFileExists($harness);

        $process = proc_open(
            ['node', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-payment-history.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    /**
     * The current-cycle read, executed rather than scanned.
     *
     * A static scan cannot see a `ReferenceError` on a line that reads
     * correctly — which is exactly how the payment-history walk shipped broken
     * three times behind a blanket catch. This runs the shipped function.
     */
    public function test_the_current_cycle_read_runs_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-current-cycle.mjs');

        $this->assertFileExists($harness);

        $process = proc_open(
            ['node', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-current-cycle.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('ok', $stdout);
    }

    /**
     * The Needs Review queue, executed rather than scanned.
     *
     * The decision module runs as shipped, and the panel's own `recheckRow` and
     * `applyProposal` are lifted out and driven with an account switch in the
     * middle of their awaits. Checkpoint 2 cost two rounds on guards that read
     * correctly in a diff and sat in the wrong place; a static check passes on
     * both shapes, and only running them with a switch mid-flight does not.
     */
    /**
     * How long Record may wait, executed rather than argued about.
     *
     * The retry schedule was ten seconds of `setTimeout` for every operation,
     * and measurement showed the supplier paid all ten in exactly the cases
     * that resolve nothing. The policy is now the operation's: one immediate
     * attempt for the register-before-pay workflow, the bounded schedule kept
     * for `new_activation`, which pays first.
     *
     * A static check cannot tell those apart — both spellings contain the same
     * array. The harness injects `setTimeout` and asserts which delays the
     * shipped code ASKS for, so the suite proves a timing rule without
     * enduring it.
     */
    public function test_the_capture_latency_policy_runs_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-capture-latency.mjs');

        $this->assertFileExists($harness);

        $process = proc_open(
            ['node', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-capture-latency.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    /**
     * The supplier's manual cycle start, executed rather than scanned.
     *
     * The visibility rule and the payload rule have to agree about the same
     * account: if they drift, a control appears for a capture the server then
     * refuses with a 422, or a date reaches a payload the panel never offered.
     * A static check reads both as present and says nothing about agreement.
     */
    public function test_the_cycle_fallback_runs_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-cycle-fallback.mjs');

        $this->assertFileExists($harness);

        $process = proc_open(
            ['node', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-cycle-fallback.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    public function test_the_review_queue_runs_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-review-queue.mjs');

        $this->assertFileExists($harness);

        $process = proc_open(
            ['node', $harness],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-review-queue.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    public function test_the_daily_view_module_behaves_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-daily-view.mjs');
        $dates = base_path('extensions/levant-supplier-billing/date-format.js');
        $module = base_path('extensions/levant-supplier-billing/daily-view.js');

        $this->assertFileExists($harness);
        $this->assertFileExists($dates);
        $this->assertFileExists($module);

        $process = proc_open(
            ['node', $harness, $dates, $module],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-daily-view.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('ok', $stdout);
    }

    /**
     * The invoice attribution decisions, under Node.
     *
     * The same reasoning as the daily view and a worse failure mode. Attaching
     * the wrong invoice to a real payment produces a screen that looks entirely
     * normal, permanent financial history, and no error anywhere — so the
     * decisions are asserted rather than the structure: an identical amount
     * does not identify a payment, a `Failed` one settles nothing, and the walk
     * through invoice history does not stop before an old invoice is found.
     *
     * The fixtures carry the provider's SHAPE and none of its values.
     */
    public function test_the_invoice_attribution_module_behaves_under_node(): void
    {
        $harness = base_path('tests/Support/supplier-invoice-attribution.mjs');
        $module = base_path('extensions/levant-supplier-billing/invoice-attribution.js');

        $this->assertFileExists($harness);
        $this->assertFileExists($module);

        $process = proc_open(
            ['node', $harness, $module],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status,
            'supplier-invoice-attribution.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    /**
     * The two credentials never meet.
     *
     * The panel holds a LEVANT bearer token and rides the browser's own
     * Starlink session, and invoice attribution added three new Starlink reads
     * — which is exactly the moment somebody makes one of them "work" by
     * attaching the token they already have.
     *
     * So: the provider helper sends no `Authorization` at all (the Starlink
     * session is same-origin cookies, which is the browser's to hold), and the
     * attribution module does no fetching and touches no storage. What reaches
     * LEVANT is a snapshot built key by key, asserted in the Node harness.
     */
    public function test_the_two_credentials_never_meet(): void
    {
        $panel = $this->stripComments((string) file_get_contents(
            base_path('extensions/levant-supplier-billing/content.js'),
        ));

        // The provider helper, isolated: everything from its declaration to the
        // closing brace of its fetch options.
        $this->assertMatchesRegularExpression(
            '/const providerGet = async \(path\) => \{\s*const res = await fetch\(path, \{\s*'
            .'credentials: \'include\',\s*headers: \{ Accept: \'application\/json\' \},\s*\}\);/',
            $panel,
            'providerGet must send only Accept — never the LEVANT token to Starlink',
        );

        $module = $this->stripComments((string) file_get_contents(
            base_path('extensions/levant-supplier-billing/invoice-attribution.js'),
        ));

        foreach (['fetch(', 'chrome.storage', 'Authorization', 'Bearer ', 'document.cookie'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $module,
                "invoice-attribution.js is pure: it must not contain {$forbidden}");
        }
    }

    /**
     * No financial arithmetic in the browser.
     *
     * The server sends exact decimal strings computed in integer cents. A panel
     * that multiplied `115.00 * 100` in JavaScript would sometimes produce
     * 11500.000000000002 and disagree with the ledger — and a reconciliation
     * total that is off by a fraction of a cent sends somebody looking for a
     * discrepancy that does not exist.
     *
     * The scan is deliberately narrow: it looks for numeric coercion applied to
     * a MONEY-named value, not for arithmetic in general. Counts, indices and
     * timers are ordinary numbers and are none of its business.
     */
    public function test_no_money_is_computed_in_javascript(): void
    {
        $moneyish = 'amount|subtotal|total|grand|usd|price|cents';

        $patterns = [
            'numeric coercion of a money value' => '/(?:Number|parseFloat|parseInt)\s*\(\s*[^)]*(?:'.$moneyish.')/i',
            'arithmetic on a money value' => '/(?:'.$moneyish.')[A-Za-z_]*\s*[*\/]\s*[A-Za-z0-9_.]/i',
            'money accumulated with +=' => '/(?:'.$moneyish.')[A-Za-z_]*\s*\+=/i',
            'toFixed on anything' => '/\.toFixed\s*\(/',
        ];

        foreach ($this->shippedFiles() as $relative => $path) {
            if (! str_ends_with($relative, '.js')) {
                continue;
            }
            $code = $this->withoutComments((string) file_get_contents($path));

            foreach ($patterns as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code),
                    "{$relative} looks like it performs {$label}; money is computed on the server "
                    .'and rendered here as an exact string');
            }
        }
    }

    /**
     * The panel's copy, where a wrong word is a wrong instruction.
     *
     * The owner tested V1 against a real Starlink Billing login and reported
     * that the currency row read "عملة المورد" — the SUPPLIER's currency — for
     * a field that is the currency of the ACCOUNT being viewed. On a login
     * holding accounts billed in several currencies that is not a wording
     * preference: it says the number belongs to the wrong party.
     *
     * Static, because what is asserted is which string ships.
     */
    public function test_the_panel_names_the_currency_as_the_accounts_own(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringContainsString('عملة الحساب', $panel);
        $this->assertStringNotContainsString('عملة المورد', $panel,
            'the currency shown is the currency of the account being viewed, not the supplier');
    }

    /**
     * The note is OPTIONAL, and says so where the supplier reads it.
     *
     * A required-looking note field on a per-account form fifty times a sitting
     * is a field somebody fills with "-", which is worse than an empty column:
     * it looks like data.
     */
    public function test_the_supplier_note_is_offered_as_optional(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringContainsString('ملاحظة (اختياري)', $panel);

        // Sent absent rather than empty: the server distinguishes "no note"
        // from a note, and `''` is neither of them.
        $this->assertStringContainsString('supplier_note: note || undefined', $panel);
    }

    /**
     * The note travels with the payment, not with the retry.
     *
     * `render()` runs before the request and rebuilds the field, so reading the
     * input after that point reads a fresh empty one — the note would be
     * dropped silently on every capture. It is captured once, before the state
     * change, and that captured value is what a retry re-sends under the same
     * idempotency key.
     */
    public function test_the_note_is_read_before_the_panel_re_renders(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $submit = substr($panel, (int) strpos($panel, 'const submit = async ()'));
        $readAt = strpos($submit, 'const note = (noteInput');
        $renderAt = strpos($submit, 'state.busy = true;');

        $this->assertIsInt($readAt);
        $this->assertIsInt($renderAt);
        $this->assertLessThan($renderAt, $readAt,
            'the note must be captured before the panel re-renders and clears the field');
    }

    /**
     * The panel floats from the BOTTOM-LEFT and is dragged from there.
     *
     * It replaced a top-offset model that never worked: 96px overlapped
     * Starlink's own sidebar controls, 160px still did, and the next number
     * would have been another guess about a layout that changes when they
     * redeploy. Two things are asserted — the corner it starts in, and that the
     * old model is gone rather than sitting alongside the new one, because two
     * placement rules in one stylesheet is how a fixed offset creeps back.
     */
    public function test_the_panel_defaults_to_the_bottom_left_and_is_draggable(): void
    {
        $css = (string) file_get_contents(base_path('extensions/levant-supplier-billing/styles.css'));

        // Logical edges, so the corner is correct under the RTL it renders in.
        $this->assertStringContainsString('inset-inline-start: 16px;', $css);
        $this->assertStringContainsString('inset-block-end: 16px;', $css);

        // The old model, gone.
        $this->assertStringNotContainsString('--lsb-top', $css,
            'the retired top-offset variable is still present');
        $this->assertStringNotContainsString('inset-block-start:', $css,
            'a top-based placement rule survived beside the new one');

        // Long content still scrolls inside the panel rather than off-screen.
        $this->assertStringContainsString('overflow-y: auto;', $css);
        // And the grip advertises itself.
        $this->assertStringContainsString('.lsb-grip', $css);
        $this->assertStringContainsString('cursor: grab;', $css);
    }

    /**
     * Dragging is bound to the GRIP, never to the header or the panel.
     *
     * If the listener sat on the header, the badge beside the title would drag
     * the panel; if it sat on the panel, so would the amount field. The
     * supplier types in this thing — a control that sometimes moves the window
     * instead of accepting input is worse than no drag at all.
     */
    public function test_dragging_is_bound_only_to_the_grip(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringContainsString('attachDrag(handle);', $panel);
        $this->assertStringContainsString("handle.addEventListener('pointerdown'", $panel);

        foreach (["head.addEventListener('pointerdown'", "root.addEventListener('pointerdown'"] as $wrong) {
            $this->assertStringNotContainsString($wrong, $panel,
                'the drag gesture is bound above the grip and would swallow ordinary clicks');
        }

        // Pointer events, so pen and touch behave like the mouse, and capture so
        // the drag survives crossing one of the host page's own elements.
        $this->assertStringContainsString('setPointerCapture', $panel);
    }

    /**
     * A restored position is always clamped, and stores nothing but coordinates.
     *
     * A position saved on a wide monitor is off-screen on a laptop, and a panel
     * whose header is off-screen cannot be dragged back — so restoring without
     * clamping would strand it permanently. The stored value is two numbers: no
     * ACC, no mailbox, no provider identity goes into browser storage for a UI
     * preference.
     */
    public function test_the_stored_position_is_clamped_and_carries_only_coordinates(): void
    {
        $panel = (string) file_get_contents(base_path('extensions/levant-supplier-billing/content.js'));

        $this->assertStringContainsString('POSITION.resolve(stored', $panel,
            'a stored position is restored without going through the clamp');
        $this->assertStringContainsString('{ x: pos.x, y: pos.y }', $panel,
            'the persisted value must be coordinates and nothing else');
        $this->assertStringContainsString("window.addEventListener('resize'", $panel,
            'a shrinking viewport must re-clamp the panel');

        /*
         * The extension's own storage, not the host page's — the host can read
         * `localStorage` and this is the extension's state.
         *
         * Asserted on USE rather than on the word, because the file explains in
         * a comment why `localStorage` is the wrong choice here, and a check
         * that forbids naming the thing you are rejecting is a check that
         * punishes the explanation.
         */
        $this->assertStringContainsString('chrome.storage.local', $panel);

        foreach (['localStorage.setItem', 'localStorage.getItem', 'window.localStorage['] as $use) {
            $this->assertStringNotContainsString($use, $panel);
        }
    }

    /**
     * The panel, actually rendered.    /**
     * The panel, actually rendered.
     *
     * Every other assertion in this file is static, and static assertions catch
     * a missing RULE while being blind to a missing METHOD. A `TypeError` inside
     * `render()` leaves the panel blank — the failure a supplier reports as "the
     * tool stopped working", and the one a grep can never see.
     *
     * The harness executes the shipped `content.js` against a small DOM, drives
     * it through a real account selection, and asserts the rewritten layout
     * actually reaches the page: the dated invoice label, the optional note, and
     * the day's totals visible without opening anything.
     */
    public function test_the_panel_renders_under_a_dom(): void
    {
        $harness = base_path('tests/Support/supplier-panel-smoke.mjs');
        $this->assertFileExists($harness);

        $process = proc_open(
            [
                'node',
                $harness,
                base_path('extensions/levant-supplier-billing/date-format.js'),
                base_path('extensions/levant-supplier-billing/daily-view.js'),
                base_path('extensions/levant-supplier-billing/panel-position.js'),
                base_path('extensions/levant-supplier-billing/content.js'),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            $this->markTestSkipped('node is unavailable in this environment');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $this->assertSame(0, $status, 'supplier-panel-smoke.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('ok', $stdout);
    }

    /**
     * The pure modules ship, and ship BEFORE the panel.
     *
     * `content.js` reads `globalThis.LSB_DAILY_VIEW` and `LSB_DATE_FORMAT` at
     * load, and `daily-view.js` reads the date table when it labels an invoice
     * option. Reversing any of it leaves the panel silently without its daily
     * section, or with invoice options whose dates are missing, rather than
     * failing loudly — so the order is asserted rather than assumed.
     *
     * The list grew to three when the invoice selector started naming dates, and
     * to four when the panel became draggable and needed its clamping rule in a
     * pure module. The assertion is exact rather than a subset precisely so each
     * addition has to be a deliberate edit here.
     */
    public function test_the_view_module_is_loaded_before_the_panel(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(base_path('extensions/levant-supplier-billing/manifest.json')),
            true,
        );

        $panel = null;
        foreach ($manifest['content_scripts'] as $script) {
            if (in_array('content.js', $script['js'], true)) {
                $panel = $script['js'];
            }
        }

        $this->assertNotNull($panel);
        $this->assertSame(
            [
                'date-format.js',
                'daily-view.js',
                // Invoice attribution joined the list when the panel started
                // reading which Starlink invoice a payment actually settled.
                // Order still matters for the same reason: `content.js` calls
                // into every module above it at load time, so a module listed
                // after it is undefined when the panel first renders.
                'invoice-attribution.js',
                'panel-position.js',
                // The Needs Review queue's decision module, added with the
                // supplier review UX. Same reason it is ABOVE `content.js`:
                // `renderReview()` reads `LSB_REVIEW` on the first draw, and a
                // module listed after the panel is undefined when that happens
                // — the queue would silently render nothing.
                'review-queue.js',
                // The supplier's manual cycle start, added with 0.11.0. ABOVE
                // `content.js` for the same reason as its neighbours:
                // `renderFallback()` and the payload both read
                // `LSB_CYCLE_FALLBACK` on the first draw, and a module listed
                // after the panel is undefined when that happens — the controls
                // would never appear and the date would never be sent.
                'cycle-fallback.js',
                'content.js',
            ],
            $panel,
        );
    }

    /**
     * Source with its comments removed.
     *
     * The scans above look for words that must not appear in shipped CODE, and
     * these files EXPLAIN why those words must not appear — a comment saying
     * "never forward Authorization" would otherwise fail the check that
     * enforces it.
     */
    private function stripComments(string $source): string
    {
        return (string) preg_replace(['#/\*.*?\*/#s', '#(^|\s)//.*$#m'], ' ', $source);
    }

    /** @return array<string,string> */
    private function shippedFiles(): array
    {
        $recipe = config('extensions_packaging.extensions.'.self::KEY);
        $source = base_path($recipe['source']);

        $files = [];
        foreach ($recipe['allowed_files'] as $file) {
            $files[$file] = $source.'/'.$file;
        }

        return $files;
    }
}
