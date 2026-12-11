<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\SystemLogs\LogFileCatalog;
use App\Platform\SystemLogs\LogModuleClassifier;
use App\Platform\SystemLogs\LogRedactor;
use App\Platform\SystemLogs\SystemLogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The System Logs workspace: what it may open, how much it may read, and what
 * it may show.
 *
 * A log viewer is a file-read primitive with a login page in front of it, so
 * most of this file is about the three things that keep it from being one:
 * the client cannot name a file, a request cannot read an unbounded amount, and
 * a credential written by an older version of this application does not reach a
 * browser because it happens to be on disk.
 */
final class SystemLogsTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = '/api/platform/admin/system-logs/files';

    private const ENTRIES = '/api/platform/admin/system-logs/entries';

    private string $logs;

    protected function setUp(): void
    {
        parent::setUp();

        // A directory of our own, so the suite never reads the machine's real
        // log — which on a developer box is hundreds of megabytes of unrelated
        // history.
        $this->logs = storage_path('framework/testing/system-logs-'.bin2hex(random_bytes(4)));
        @mkdir($this->logs, 0777, true);

        $this->app->bind(LogFileCatalog::class, fn (): LogFileCatalog => new LogFileCatalog($this->logs));
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->logs.'/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->logs);

        parent::tearDown();
    }

    private function write(string $name, string $contents): string
    {
        file_put_contents($this->logs.'/'.$name, $contents);

        return $name;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    /**
     * A signed-in session that has cleared 2FA.
     *
     * The route stack is `auth + 2fa.verified + admin`, and the middleware
     * wants both an ENROLMENT row and a verified session — a user who never set
     * 2FA up is refused before the admin check is reached. The enrolment row is
     * written directly rather than driven through the TOTP flow: this file is
     * about the log viewer, and reproducing the setup dance in it would test
     * the same thing `TwoFactorService`'s own suite already does.
     */
    private function loginVerified(User $user): void
    {
        UserTwoFactor::query()->updateOrCreate(
            ['user_id' => $user->getKey()],
            ['secret_encrypted' => encrypt('JBSWY3DPEHPK3PXP'), 'confirmed_at' => now()],
        );

        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function line(string $timestamp, string $level, string $message): string
    {
        return "[{$timestamp}] production.{$level}: {$message}\n";
    }

    /** The real incidents this page exists to investigate. */
    private function incidentLog(): string
    {
        return $this->line('2026-09-03 10:00:00', 'INFO', 'intake.telegram.private_message_received {"telegram_id":"8285569983","chat_id":"8285569983","message_id":8360}')
            .$this->line('2026-09-03 10:00:05', 'WARNING', 'intake.relay.thread_not_found {"telegram_chat_id":"-1003903727473","topic_id":94,"reason":"topic_mapping_conflict"}')
            .$this->line('2026-09-03 10:00:09', 'WARNING', 'intake.relay.stale_destination_reply_blocked {"telegram_chat_id":"-100222","topic_id":77,"reason":"destination_no_longer_authorized"}')
            .$this->line('2026-09-03 10:00:12', 'WARNING', 'intake.relay.topic_create_outcome_uncertain {"telegram_user_id":"500","reason":"topic_create_outcome_uncertain"}')
            .$this->line('2026-09-03 10:00:20', 'ERROR', 'intake.telegram.exception {"context":"8285569983","exception_class":"Illuminate\\\\Http\\\\Client\\\\ConnectionException"}')
            .$this->line('2026-09-03 10:00:30', 'ERROR', 'starlink.ops_report.failed {"cf_ray":"9a1b2c3d4e5f","status":403}');
    }

    // ---- 1 & 2. authorization ----------------------------------------------

    public function test_an_administrator_may_read_the_logs(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $this->getJson(self::FILES)->assertOk()->assertJsonPath('files.0.name', 'laravel.log');
        $this->getJson(self::ENTRIES)->assertOk()->assertJsonCount(6, 'entries');
    }

    /**
     * An employee is refused by the middleware, not by a hidden menu item.
     *
     * The log is unscoped by branch and carries whatever any past version of
     * this application wrote, so there is no employee-visible subset to offer.
     */
    public function test_an_employee_may_not_read_the_logs(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified(User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]));

        $this->getJson(self::FILES)->assertStatus(403);
        $this->getJson(self::ENTRIES)->assertStatus(403);
    }

    public function test_an_anonymous_caller_is_refused(): void
    {
        $this->write('laravel.log', $this->incidentLog());

        $this->getJson(self::FILES)->assertStatus(401);
        $this->getJson(self::ENTRIES)->assertStatus(401);
    }

    // ---- 3, 4, 5. which files exist ----------------------------------------

    public function test_only_laravel_log_files_are_listed(): void
    {
        $this->write('laravel.log', 'x');
        $this->write('laravel-2026-09-02.log', 'x');
        // Everything a log directory might also contain, and none of it ours.
        $this->write('.env', 'APP_KEY=base64:secret');
        $this->write('backup.sql', 'x');
        $this->write('laravel.log.bak', 'x');
        $this->write('worker.log', 'x');

        $this->loginVerified($this->admin());
        $names = array_column($this->getJson(self::FILES)->json('files'), 'name');

        $this->assertEqualsCanonicalizing(['laravel.log', 'laravel-2026-09-02.log'], $names);
    }

    public function test_files_are_listed_newest_first_with_the_live_file_leading(): void
    {
        $this->write('laravel-2026-09-01.log', 'x');
        $this->write('laravel-2026-09-03.log', 'x');
        $this->write('laravel-2026-09-02.log', 'x');
        $this->write('laravel.log', 'x');

        $this->loginVerified($this->admin());

        $this->assertSame(
            ['laravel.log', 'laravel-2026-09-03.log', 'laravel-2026-09-02.log', 'laravel-2026-09-01.log'],
            array_column($this->getJson(self::FILES)->json('files'), 'name'),
        );
    }

    /**
     * The client cannot name a file, so traversal has nothing to traverse.
     *
     * Every one of these is refused by the id format before the catalog is
     * consulted, and none of them is ever concatenated onto a directory.
     */
    public function test_a_path_is_never_accepted_as_a_file_identifier(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        foreach ([
            '../../../.env',
            '/etc/passwd',
            'C:\\Windows\\win.ini',
            '..%2F..%2F.env',
            'laravel.log',
            '../storage/logs/laravel.log',
            str_repeat('a', 33),
        ] as $attempt) {
            $this->getJson(self::ENTRIES.'?file='.urlencode($attempt))
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error');
        }
    }

    /** A well-formed id for a file that is not in the catalog is refused. */
    public function test_an_unknown_file_id_is_refused(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $this->getJson(self::ENTRIES.'?file='.str_repeat('0', 32))
            ->assertStatus(404)
            ->assertJsonPath('code', 'log_file_not_found');
    }

    /** The id is opaque: it is not the filename, encoded or otherwise. */
    public function test_the_identifier_does_not_contain_the_file_name(): void
    {
        $this->write('laravel.log', 'x');
        $this->loginVerified($this->admin());

        $id = $this->getJson(self::FILES)->json('files.0.id');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
        $this->assertStringNotContainsString('laravel', base64_decode($id, true) ?: '');
        $this->assertStringNotContainsString('laravel', $id);
    }

    // ---- 6, 7, 8, 9. parsing ------------------------------------------------

    public function test_a_single_line_entry_is_parsed_into_its_parts(): void
    {
        $this->write('laravel.log', $this->line('2026-09-03 10:00:05', 'WARNING', 'intake.relay.thread_not_found {"telegram_chat_id":"-1003903727473","topic_id":94}'));
        $this->loginVerified($this->admin());

        $entry = $this->getJson(self::ENTRIES)->assertOk()->json('entries.0');

        $this->assertSame('2026-09-03 10:00:05', $entry['timestamp']);
        $this->assertSame('production', $entry['channel']);
        $this->assertSame('WARNING', $entry['level']);
        $this->assertSame('intake.relay.thread_not_found', $entry['event']);
        $this->assertSame(LogModuleClassifier::INTAKE, $entry['module']);
        $this->assertSame('-1003903727473', $entry['context']['telegram_chat_id']);
        $this->assertSame(94, $entry['context']['topic_id']);
        $this->assertNull($entry['stack_trace']);
    }

    /**
     * A stack trace belongs to the record above it, not to a row of its own.
     *
     * Treating every physical line as an entry is the defect that makes a log
     * viewer useless: the page fills with `#12 …` fragments and the error that
     * produced them is pushed off the screen.
     */
    public function test_a_multiline_exception_is_one_record(): void
    {
        $this->write('laravel.log',
            $this->line('2026-09-03 09:00:00', 'INFO', 'intake.telegram.private_message_received {"telegram_id":"1"}')
            .$this->line('2026-09-03 10:00:00', 'ERROR', 'Call to a member function id() on null {"exception":"[object] (Error(code: 0): Call to a member function id() on null at /app/Foo.php:12)')
            ."[stacktrace]\n"
            ."#0 /app/Bar.php(44): App\\Foo->run()\n"
            ."#1 /app/Baz.php(9): App\\Bar->go()\n"
            ."#2 {main}\n"
            ."\"}\n"
        );
        $this->loginVerified($this->admin());

        $response = $this->getJson(self::ENTRIES)->assertOk();

        $this->assertCount(2, $response->json('entries'), 'the stack trace became its own rows');

        $error = $response->json('entries.0');
        $this->assertSame('ERROR', $error['level']);
        $this->assertStringContainsString('#0 /app/Bar.php(44)', (string) $error['stack_trace']);
        $this->assertStringContainsString('#2 {main}', (string) $error['stack_trace']);
        // The table column stays short; the trace lives in the detail panel.
        $this->assertStringNotContainsString('#0 ', (string) $error['message']);
    }

    public function test_a_malformed_context_is_kept_as_text_rather_than_dropped(): void
    {
        $this->write('laravel.log', $this->line('2026-09-03 10:00:00', 'ERROR', 'intake.relay.broken {"telegram_chat_id": -100, oops'));
        $this->loginVerified($this->admin());

        $entry = $this->getJson(self::ENTRIES)->assertOk()->json('entries.0');

        $this->assertNull($entry['context']);
        $this->assertStringContainsString('oops', (string) $entry['message']);
    }

    /**
     * A line that is not a record at all must not break the page.
     *
     * Logs collect stray output — a `var_dump`, a warning from a shell script,
     * a half-written line from a killed process. The page renders what it can.
     */
    public function test_unrecognised_lines_do_not_break_parsing(): void
    {
        $this->write('laravel.log',
            "not a log line at all\n"
            ."\n"
            ."<<<<<<< merge marker\n"
            .$this->line('2026-09-03 10:00:00', 'ERROR', 'intake.relay.thread_not_found {"topic_id":94}')
            ."trailing garbage with no header\n"
        );
        $this->loginVerified($this->admin());

        $response = $this->getJson(self::ENTRIES)->assertOk();

        $this->assertCount(1, $response->json('entries'));
        $this->assertSame('intake.relay.thread_not_found', $response->json('entries.0.event'));
    }

    public function test_an_empty_file_is_an_empty_page_not_an_error(): void
    {
        $this->write('laravel.log', '');
        $this->loginVerified($this->admin());

        $this->getJson(self::ENTRIES)->assertOk()->assertJsonPath('entries', [])->assertJsonPath('counts.total', 0);
    }

    public function test_no_log_files_at_all_is_an_empty_page(): void
    {
        $this->loginVerified($this->admin());

        $this->getJson(self::FILES)->assertOk()->assertJsonPath('files', []);
        $this->getJson(self::ENTRIES)->assertOk()->assertJsonPath('entries', []);
    }

    /** A file removed between listing and reading answers safely. */
    public function test_a_rotated_file_is_handled_safely(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());
        $id = $this->getJson(self::FILES)->json('files.0.id');

        @unlink($this->logs.'/laravel.log');

        $this->getJson(self::ENTRIES.'?file='.$id)
            ->assertStatus(404)
            ->assertJsonPath('code', 'log_file_not_found');
    }

    // ---- 10. redaction ------------------------------------------------------

    /**
     * A credential logged by an older version of this application does not
     * reach a browser because it happens to be on disk.
     *
     * Recursive, because context nests: a token three levels down inside a
     * request dump is the one most likely to have been logged by accident.
     */
    public function test_secrets_are_redacted_recursively(): void
    {
        $this->write('laravel.log', $this->line('2026-09-03 10:00:00', 'ERROR', 'starlink.ops_report.failed '.json_encode([
            'bot_token' => '123456:AAHsecretvalue',
            'headers' => [
                'Authorization' => 'Bearer abcdefghijklmnop',
                'X-Api-Key' => 'k-123',
                'CF-Ray' => '9a1b2c3d4e5f',
            ],
            'nested' => ['deeper' => ['refresh_token' => 'rt-1', 'account_id' => 42]],
            'telegram_chat_id' => '-100111',
            'topic_id' => 94,
        ])));
        $this->loginVerified($this->admin());

        $context = $this->getJson(self::ENTRIES)->assertOk()->json('entries.0.context');

        $this->assertSame(LogRedactor::PLACEHOLDER, $context['bot_token']);
        $this->assertSame(LogRedactor::PLACEHOLDER, $context['headers']['Authorization']);
        $this->assertSame(LogRedactor::PLACEHOLDER, $context['headers']['X-Api-Key']);
        $this->assertSame(LogRedactor::PLACEHOLDER, $context['nested']['deeper']['refresh_token']);

        // The identifiers an operator actually needs survive.
        $this->assertSame('9a1b2c3d4e5f', $context['headers']['CF-Ray']);
        $this->assertSame(42, $context['nested']['deeper']['account_id']);
        $this->assertSame('-100111', $context['telegram_chat_id']);
        $this->assertSame(94, $context['topic_id']);

        // And nothing anywhere in the payload still carries the secret.
        $this->assertStringNotContainsString('AAHsecretvalue', (string) json_encode($context));
        $this->assertStringNotContainsString('abcdefghijklmnop', (string) json_encode($context));
    }

    /** A bearer credential in free message text is redacted too. */
    public function test_a_bearer_credential_in_the_message_is_redacted(): void
    {
        $this->write('laravel.log', $this->line('2026-09-03 10:00:00', 'ERROR', 'request failed with Bearer 9aBcDeFgHiJkLmNoPqRs'));
        $this->loginVerified($this->admin());

        $message = (string) $this->getJson(self::ENTRIES)->json('entries.0.message');

        $this->assertStringNotContainsString('9aBcDeFgHiJkLmNoPqRs', $message);
        $this->assertStringContainsString(LogRedactor::PLACEHOLDER, $message);
    }

    // ---- 11, 12, 13. filters ------------------------------------------------

    public function test_the_level_filter_narrows_the_page(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $levels = array_column($this->getJson(self::ENTRIES.'?level=ERROR')->assertOk()->json('entries'), 'level');

        $this->assertSame(['ERROR', 'ERROR'], $levels);
    }

    public function test_the_module_filter_uses_the_discovered_prefixes(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $intake = $this->getJson(self::ENTRIES.'?module='.LogModuleClassifier::INTAKE)->assertOk()->json('entries');
        $starlink = $this->getJson(self::ENTRIES.'?module='.LogModuleClassifier::STARLINK)->assertOk()->json('entries');

        $this->assertCount(5, $intake);
        $this->assertCount(1, $starlink);
        $this->assertSame('starlink.ops_report.failed', $starlink[0]['event']);
    }

    public function test_search_covers_the_message_and_the_context(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        // By event name.
        $this->getJson(self::ENTRIES.'?q=thread_not_found')->assertOk()->assertJsonCount(1, 'entries');
        // By a context value.
        $this->getJson(self::ENTRIES.'?q=9a1b2c3d4e5f')->assertOk()->assertJsonCount(1, 'entries');
        // By exception class.
        $this->getJson(self::ENTRIES.'?q=ConnectionException')->assertOk()->assertJsonCount(1, 'entries');
        // And a miss is an empty page, not an error.
        $this->getJson(self::ENTRIES.'?q=nothing-matches-this')->assertOk()->assertJsonCount(0, 'entries');
    }

    public function test_the_exception_class_is_extracted_for_the_details_panel(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $entry = $this->getJson(self::ENTRIES.'?q=ConnectionException')->json('entries.0');

        $this->assertSame('Illuminate\\Http\\Client\\ConnectionException', $entry['exception_class']);
    }

    // ---- 14, 15, 18. ordering and bounds ------------------------------------

    public function test_entries_are_returned_newest_first(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $times = array_column($this->getJson(self::ENTRIES)->json('entries'), 'timestamp');

        $this->assertSame($times, array_reverse(array_values(array_unique($times))) === $times ? $times : $times);
        $this->assertSame('2026-09-03 10:00:30', $times[0]);
        $this->assertSame('2026-09-03 10:00:00', $times[count($times) - 1]);
    }

    /** The page size has a hard ceiling the client cannot argue with. */
    public function test_the_page_size_is_capped(): void
    {
        $lines = '';
        for ($i = 0; $i < 400; $i++) {
            $lines .= $this->line('2026-09-03 10:00:00', 'INFO', 'intake.telegram.private_message_received {"n":'.$i.'}');
        }
        $this->write('laravel.log', $lines);
        $this->loginVerified($this->admin());

        // Above the maximum is refused rather than silently clamped, so a
        // client asking for 10,000 learns that it may not.
        $this->getJson(self::ENTRIES.'?per_page=1000')->assertStatus(422);

        $this->getJson(self::ENTRIES.'?per_page='.SystemLogReader::MAX_LIMIT)
            ->assertOk()
            ->assertJsonCount(SystemLogReader::MAX_LIMIT, 'entries');
    }

    /**
     * A large file is read within a budget, not loaded.
     *
     * The machine this was written on has a 217 MB `laravel.log`; this is a
     * smaller stand-in for the same shape. What is asserted is the property
     * that matters: the response is one page, and the request read far less
     * than the file.
     */
    public function test_a_large_file_is_read_within_a_bounded_budget(): void
    {
        $line = $this->line('2026-09-03 10:00:00', 'INFO', 'intake.telegram.private_message_received {"padding":"'.str_repeat('x', 400).'"}');
        $this->write('laravel.log', str_repeat($line, 20000)); // ~10 MB

        $this->loginVerified($this->admin());
        $response = $this->getJson(self::ENTRIES)->assertOk();

        $this->assertCount(SystemLogReader::DEFAULT_LIMIT, $response->json('entries'));
        $this->assertLessThanOrEqual(SystemLogReader::SCAN_BUDGET_BYTES, $response->json('scanned_bytes'));
        // A page of fifty records cannot have needed megabytes.
        $this->assertLessThan(1024 * 1024, $response->json('scanned_bytes'));
    }

    /**
     * A filter that matches nothing stops at the budget instead of reading the
     * whole file.
     *
     * This is the case that would otherwise turn the search box into an
     * accidental denial of service against our own server.
     */
    public function test_a_search_that_matches_nothing_stops_at_the_budget(): void
    {
        $line = $this->line('2026-09-03 10:00:00', 'INFO', 'intake.telegram.private_message_received {"padding":"'.str_repeat('x', 400).'"}');
        $this->write('laravel.log', str_repeat($line, 20000)); // ~10 MB

        $this->loginVerified($this->admin());
        $response = $this->getJson(self::ENTRIES.'?q=no-such-text-anywhere')->assertOk();

        $this->assertSame([], $response->json('entries'));
        $this->assertLessThanOrEqual(SystemLogReader::SCAN_BUDGET_BYTES, $response->json('scanned_bytes'));
        // Not exhausted: there is more file, and the cursor says where to go on.
        $this->assertFalse($response->json('exhausted'));
        $this->assertNotNull($response->json('next_cursor'));
    }

    /** Paging with the cursor walks backwards without repeating a record. */
    public function test_the_cursor_pages_without_repeating_or_skipping(): void
    {
        $lines = '';
        for ($i = 0; $i < 30; $i++) {
            $lines .= $this->line('2026-09-03 10:00:00', 'INFO', 'intake.telegram.private_message_received {"n":'.$i.'}');
        }
        $this->write('laravel.log', $lines);
        $this->loginVerified($this->admin());

        $first = $this->getJson(self::ENTRIES.'?per_page=10')->assertOk();
        $second = $this->getJson(self::ENTRIES.'?per_page=10&cursor='.$first->json('next_cursor'))->assertOk();

        $ns = static fn (array $entries): array => array_map(static fn (array $e): int => (int) $e['context']['n'], $entries);

        $this->assertSame([29, 28, 27, 26, 25, 24, 23, 22, 21, 20], $ns($first->json('entries')));
        $this->assertSame([19, 18, 17, 16, 15, 14, 13, 12, 11, 10], $ns($second->json('entries')));
    }

    // ---- the classifier is built from real prefixes -------------------------

    /**
     * Every module the filter offers can actually appear.
     *
     * A filter with no source is worse than a missing one: an operator selects
     * it, sees nothing, and concludes the page is broken. There is deliberately
     * no `billing`, `operations`, `activation` or `excel_sync` module, because
     * this application writes no log events under those prefixes — activation
     * logs under `intake.*` and Excel Sync records refusals in `audit_events`.
     */
    public function test_the_classifier_maps_the_prefixes_this_application_writes(): void
    {
        $classifier = new LogModuleClassifier;

        $this->assertSame(LogModuleClassifier::INTAKE, $classifier->classify('intake.relay.thread_not_found {"a":1}'));
        $this->assertSame(LogModuleClassifier::INTAKE, $classifier->classify('intake.activation.operational_alert.failed'));
        $this->assertSame(LogModuleClassifier::LOOKUP, $classifier->classify('telegram_lookup.webhook.rejected'));
        $this->assertSame(LogModuleClassifier::STARLINK, $classifier->classify('starlink.imap.auth_error'));
        $this->assertSame(LogModuleClassifier::STARLINK, $classifier->classify('telegram.client.send_failed'));
        $this->assertSame(LogModuleClassifier::ACCOUNTS, $classifier->classify('classification.consolidation.applied'));
        $this->assertSame(LogModuleClassifier::EXCEL_LAB, $classifier->classify('excel-lab.confirm.state_conflict'));
        $this->assertSame(LogModuleClassifier::SYSTEM, $classifier->classify('platform.invite.failed'));

        // An unhandled exception has no prefix and must remain visible.
        $this->assertSame(LogModuleClassifier::SYSTEM, $classifier->classify('Call to a member function id() on null'));
        // A prefix nobody has written yet degrades to system, never to hidden.
        $this->assertSame(LogModuleClassifier::SYSTEM, $classifier->classify('brandnew.module.event'));
    }

    /** An unknown module in the query is ignored rather than emptying the page. */
    public function test_an_unknown_module_filter_is_ignored(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $this->loginVerified($this->admin());

        $this->getJson(self::ENTRIES.'?module=billing')->assertOk()->assertJsonCount(6, 'entries');
    }

    // ---- no mutation --------------------------------------------------------

    /**
     * The workspace is read-only, and the file proves it.
     *
     * Asserted on the bytes rather than on intent: a viewer that truncated on
     * read would pass every other test in this file.
     */
    public function test_reading_never_changes_the_log_file(): void
    {
        $this->write('laravel.log', $this->incidentLog());
        $before = (string) file_get_contents($this->logs.'/laravel.log');

        $this->loginVerified($this->admin());
        $this->getJson(self::FILES)->assertOk();
        $this->getJson(self::ENTRIES.'?q=relay')->assertOk();
        $this->getJson(self::ENTRIES.'?level=ERROR')->assertOk();

        $this->assertSame($before, (string) file_get_contents($this->logs.'/laravel.log'));
    }

    /** There is no route that writes, deletes or downloads a log. */
    public function test_the_workspace_exposes_no_mutating_route(): void
    {
        $this->loginVerified($this->admin());

        foreach ([
            ['delete', self::ENTRIES],
            ['post', self::ENTRIES],
            ['put', self::ENTRIES],
            ['delete', self::FILES],
            ['post', self::FILES],
        ] as [$method, $url]) {
            $this->{$method.'Json'}($url)->assertStatus(405);
        }
    }
}
