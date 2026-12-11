<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The console surface of the one-off repair.
 *
 * The rules that keep it safe are all here rather than in the planner: dry run
 * is the default, apply demands the exact count typed back, and an aborted
 * confirmation leaves the estate untouched.
 */
final class ProviderBillingRepairCommandTest extends TestCase
{
    use RefreshDatabase;

    private const ACC = 'ACC-SYNTH-1000001-20002-13';

    private const PAY = '11111111-2222-4333-8444-555555555555';

    private User $operator;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->dir = storage_path('app/private/provider-billing-repair-test-'.Str::random(8));
        @mkdir($this->dir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    // ---- the manifest --------------------------------------------------------

    public function test_the_export_lists_legacy_rows_and_carries_no_secrets(): void
    {
        $entry = $this->legacyEntry();
        $entry->supplier_note = 'ملاحظة خاصة';
        $entry->provider_login_snapshot = 'bg-9@example.test';
        $entry->save();

        // An already-attributed row is not a candidate and must not be listed.
        $done = $this->legacyEntry();
        $done->invoice_attribution_state = ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED;
        $done->save();

        $path = $this->dir.'/manifest.json';
        $this->artisan('provider-billing:repair-export', ['--out' => $path])->assertExitCode(0);

        $manifest = json_decode((string) file_get_contents($path), true);

        $this->assertSame(1, $manifest['entry_count'], 'only the legacy row');
        $this->assertSame([self::ACC], $manifest['accounts']);
        $this->assertSame($entry->public_id, $manifest['entries'][0]['entry_public_id']);

        // The collector needs an ACC and a capture instant. It needs nothing
        // else, and the file travels to a browser, so it carries nothing else.
        $flat = (string) file_get_contents($path);
        foreach (['ملاحظة خاصة', 'bg-9@example.test', 'recorded_by', 'token', 'cookie'] as $secret) {
            $this->assertStringNotContainsString($secret, $flat, "manifest leaked {$secret}");
        }
    }

    // ---- dry run -------------------------------------------------------------

    /** The default run reads, reports, and writes nothing at all. */
    public function test_a_dry_run_mutates_nothing(): void
    {
        $entry = $this->legacyEntry();
        $before = $entry->fresh()->getRawOriginal();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
        ])
            ->expectsOutputToContain('Total legacy rows: 1')
            ->expectsOutputToContain('Exact repairable:    1')
            ->expectsOutputToContain('Dry run')
            ->assertExitCode(0);

        $this->assertSame($before, $entry->fresh()->getRawOriginal());
        $this->assertSame(0, ProviderBillingEntryInvoice::query()->count());
        $this->assertSame(0, DB::table('audit_events')
            ->where('action', 'provider_billing.entry.attribution_repaired')->count());
    }

    /** The report names every row and its outcome, with no secrets. */
    public function test_the_dry_run_writes_a_report(): void
    {
        $entry = $this->legacyEntry();
        $report = $this->dir.'/report.csv';

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $report,
        ])->assertExitCode(0);

        $csv = (string) file_get_contents($report);

        $this->assertStringContainsString('entry_public_id,acc,previous_due_date,repaired_due_date', $csv);
        $this->assertStringContainsString($entry->public_id, $csv);
        $this->assertStringContainsString('2026-10-09', $csv, 'what it said');
        $this->assertStringContainsString('2026-09-02', $csv, 'what it should say');
        $this->assertStringContainsString('repaired', $csv);
    }

    /** A row with no provider evidence is reported and left alone. */
    public function test_a_row_with_no_snapshot_is_reported_as_payment_not_found(): void
    {
        $this->legacyEntry();
        $empty = $this->dir.'/empty.json';
        file_put_contents($empty, json_encode(['accounts' => []]));

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $empty,
            '--report' => $this->dir.'/report.csv',
        ])
            ->expectsOutputToContain('Payment not found:   1')
            ->assertExitCode(0);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY,
            ProviderBillingEntry::query()->sole()->invoice_attribution_state);
    }

    // ---- apply ---------------------------------------------------------------

    public function test_apply_requires_the_exact_confirmation(): void
    {
        $entry = $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
            '--apply' => true,
            '--actor' => $this->operator->email,
        ])
            ->expectsQuestion('Type "REPAIR 1" to write these repairs', 'yes')
            ->expectsOutputToContain('Aborted')
            ->assertExitCode(1);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY,
            $entry->fresh()->invoice_attribution_state);
        $this->assertSame('2026-10-09', $entry->fresh()->due_date->toDateString());
    }

    /** A near-miss count aborts too — it means the plan moved underfoot. */
    public function test_a_wrong_count_in_the_confirmation_aborts(): void
    {
        $entry = $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
            '--apply' => true,
            '--actor' => $this->operator->email,
        ])
            ->expectsQuestion('Type "REPAIR 1" to write these repairs', 'REPAIR 2')
            ->assertExitCode(1);

        $this->assertNull($entry->fresh()->provider_payment_public_id);
    }

    public function test_the_exact_confirmation_applies_the_repair(): void
    {
        $entry = $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
            '--apply' => true,
            '--actor' => $this->operator->email,
        ])
            ->expectsQuestion('Type "REPAIR 1" to write these repairs', 'REPAIR 1')
            ->expectsOutputToContain('Repaired 1 of 1')
            ->assertExitCode(0);

        $entry->refresh();

        $this->assertSame('2026-09-02', $entry->due_date->toDateString());
        $this->assertSame(self::PAY, $entry->provider_payment_public_id);
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state);
        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'provider_billing.entry.attribution_repaired')->count());
    }

    /** Applying without naming an actor is refused: a repair must be attributable. */
    public function test_apply_without_an_actor_is_refused(): void
    {
        $entry = $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
            '--apply' => true,
        ])
            ->expectsOutputToContain('--actor is required')
            ->assertExitCode(1);

        $this->assertNull($entry->fresh()->provider_payment_public_id);
    }

    // ---- idempotency ---------------------------------------------------------

    /** The second apply finds nothing to do and changes nothing. */
    public function test_running_the_repair_twice_is_safe(): void
    {
        $entry = $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/r1.csv',
            '--apply' => true,
            '--actor' => $this->operator->email,
        ])->expectsQuestion('Type "REPAIR 1" to write these repairs', 'REPAIR 1')->assertExitCode(0);

        $after = $entry->fresh()->getRawOriginal();

        // The row is no longer `legacy`, so the second pass does not even
        // consider it — which is the cheapest possible form of idempotency.
        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/r2.csv',
            '--apply' => true,
            '--actor' => $this->operator->email,
        ])
            ->expectsOutputToContain('Total legacy rows: 0')
            ->expectsOutputToContain('Nothing is proven repairable')
            ->assertExitCode(0);

        $this->assertSame($after, $entry->fresh()->getRawOriginal());
        $this->assertSame(1, ProviderBillingEntryInvoice::query()->count());
    }

    /**
     * Two legacy rows, one payment: only one is repaired.
     *
     * The claim set grows as the pass plans, so the second row finds nothing
     * unclaimed. Without it both would match the same payment and one real
     * payment would be recorded twice.
     */
    public function test_two_rows_cannot_be_repaired_onto_one_payment(): void
    {
        $this->legacyEntry();
        $this->legacyEntry();

        $this->artisan('provider-billing:repair', [
            '--snapshots' => $this->snapshotFile(),
            '--report' => $this->dir.'/report.csv',
        ])
            ->expectsOutputToContain('Total legacy rows: 2')
            ->expectsOutputToContain('Exact repairable:    1')
            ->expectsOutputToContain('Payment not found:   1')
            ->assertExitCode(0);
    }

    // ---- the local collector -------------------------------------------------

    /**
     * The browser-side collector's decisions, under Node.
     *
     * Its likeliest failure is stopping the invoice walk one page early, and
     * that fails SILENTLY: the row later reports `payment_not_found` and looks
     * like an account with no history rather than a truncated read. Run here so
     * a tool that only ever executes during a maintenance window cannot rot
     * unnoticed between windows.
     */
    public function test_the_local_collector_behaves_under_node(): void
    {
        $harness = base_path('tests/Support/repair-collector.mjs');
        $module = base_path('tools/provider-billing-repair/collect.js');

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

        $this->assertSame(0, $status, 'repair-collector.mjs failed:'.PHP_EOL.$stderr.$stdout);
        $this->assertStringContainsString('all checks passed', $stdout);
    }

    /** The collector reads the provider and writes a file. It never posts. */
    public function test_the_collector_sends_nothing_anywhere(): void
    {
        $source = (string) file_get_contents(base_path('tools/provider-billing-repair/collect.js'));
        // Comments explain what must not happen, so they are stripped before
        // the scan looks for it happening.
        $code = (string) preg_replace(['#/\*.*?\*/#s', '#(^|\s)//.*$#m'], ' ', $source);

        foreach ([
            "method: 'POST'", 'method: "POST"', 'Authorization', 'document.cookie',
            // The LEVANT side of the world has no business in this file.
            'chrome.storage', 'api/starlink', 'api/accounts',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code,
                "the collector must not contain {$forbidden}");
        }
    }

    // ---- helpers -------------------------------------------------------------

    private function legacyEntry(): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC,
            'billing_account' => 'bg.9',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'paid_on' => '2026-09-09',
            'due_date' => '2026-10-09',
            'provider_currency' => 'EUR',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $this->operator->id,
            'recorded_at' => '2026-09-09 13:05:00',
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function snapshotFile(): string
    {
        $path = $this->dir.'/snapshots.json';
        file_put_contents($path, json_encode(['accounts' => [
            self::ACC => [
                'payments' => [[
                    'publicId' => self::PAY,
                    'status' => 'Captured',
                    'amount' => 95,
                    'currencyCode' => 'EUR',
                    'paymentDate' => '2026-09-09T12:48:16',
                    'appliedInvoiceNumbers' => ['INV-SYNTH-SEP'],
                ]],
                'invoices' => [[
                    'payableEntityReferenceId' => 'INV-SYNTH-SEP',
                    'accountNumber' => self::ACC,
                    'paymentDueDate' => '2026-09-02T02:24:21.838679+00:00',
                    'payableEntityCreatedDate' => '2026-09-02T02:24:21.988951+00:00',
                    'totalAmount' => 95,
                    'isoCurrencyCode' => 'EUR',
                    'payableEntityType' => 5,
                    'payableEntityStatus' => 2,
                ]],
            ],
        ]]));

        return $path;
    }
}
