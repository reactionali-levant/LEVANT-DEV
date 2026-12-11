<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The two operational commands, and the promises their output has to keep.
 *
 * Health output gets scraped, logged, pasted into tickets and shipped to
 * dashboards. So the assertions that matter most here are not about the numbers
 * being right — they are about what must never appear beside them. An identifier
 * that reaches a metric reaches every system that ever consumed that metric, and
 * there is no recalling it.
 *
 * The other property is the exit code. Both commands are meant to be wired to
 * something that pages a human, which only works if "unusual" stays quiet and
 * "actionable" does not.
 */
final class ProductionReadinessCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('account_imports');
    }

    // -- runtime verifier ------------------------------------------------------

    public function test_the_runtime_verifier_reports_json_with_both_verdicts(): void
    {
        $exit = Artisan::call('production:verify-runtime', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        // Two verdicts, deliberately separate: a disabled rollout flag must not
        // read as a broken deployment.
        $this->assertArrayHasKey('deployment_ready', $payload);
        $this->assertArrayHasKey('feature_ready', $payload);
        $this->assertIsArray($payload['checks']);
        $this->assertSame($payload['deployment_ready'] ? 0 : 1, $exit);
    }

    public function test_a_disabled_feature_flag_is_not_a_deployment_failure(): void
    {
        // The flag is meant to be off until the estate is ready. If that failed
        // the verifier, its exit code would stop meaning anything and people
        // would learn to ignore it.
        config(['starlink_intake.entity_bound.enabled' => false]);

        $this->assertSame(0, Artisan::call('production:verify-runtime', ['--json' => true]));
    }

    public function test_the_verifier_never_prints_a_secret_value(): void
    {
        config([
            'app.key' => 'base64:SUPERSECRETAPPKEYVALUE0000000000000000000000=',
            'starlink_intake.bot_token' => '1234567890:SUPERSECRETBOTTOKEN',
            // This line used to read `telegram.webhook_secret`, the same
            // nonexistent key the command itself read. So the secret it planted
            // was never loaded by anything, and asserting it did not leak proved
            // nothing at all — the test passed because the value was unreachable,
            // not because it was withheld.
            'starlink_intake.webhook_secret' => 'SUPERSECRETWEBHOOKSECRET',
        ]);

        Artisan::call('production:verify-runtime', ['--json' => true]);
        $output = Artisan::output();

        foreach (['SUPERSECRETAPPKEYVALUE', 'SUPERSECRETBOTTOKEN', 'SUPERSECRETWEBHOOKSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $output, 'a secret value reached the preflight output');
        }

        // But it must still say whether they are configured, or the check is
        // useless.
        $this->assertStringContainsString('configured', $output);
    }

    public function test_the_verifier_reports_a_sync_queue_without_blocking(): void
    {
        // `sync` means jobs run inside the request that dispatched them. Worth
        // saying out loud, but it is the platform's current configuration rather
        // than a fault, so it must not fail the preflight.
        config(['queue.default' => 'sync']);

        $exit = Artisan::call('production:verify-runtime', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $queue = collect($payload['checks'])->firstWhere('check', 'queue driver');
        $this->assertNotNull($queue);
        $this->assertFalse($queue['ok']);
        $this->assertFalse($queue['blocking'], 'a sync queue blocked the deployment verdict');
        $this->assertSame(0, $exit);
    }

    /*
     * The 2026-11 release ran in a shell left on `umask 077` by a private
     * backup: the caches and the build became owner-only, this command (run
     * as the deploy user) could still read them, and the web server could
     * not. The umask of the shell is said, as a warning — it cannot know the
     * web server's user, so it never blocks — and an ordinary umask is the
     * control that clears it.
     */
    public function test_a_shell_left_on_umask_077_is_reported_without_blocking(): void
    {
        $previous = umask(0o077);
        try {
            $exit = Artisan::call('production:verify-runtime', ['--json' => true]);
            $payload = json_decode(Artisan::output(), true);
        } finally {
            umask($previous);
        }

        $check = collect($payload['checks'])->firstWhere('check', 'shell umask');
        $this->assertNotNull($check, 'the umask is not reported at all');
        $this->assertFalse($check['ok']);
        $this->assertFalse($check['blocking'], 'a warning the command cannot be sure of blocked the deployment verdict');
        $this->assertStringStartsWith('0077', $check['detail']);
        $this->assertNotNull(collect($payload['checks'])->firstWhere('check', 'generated files readable beyond their owner'));
        $this->assertSame(0, $exit);

        $previous = umask(0o022);
        try {
            Artisan::call('production:verify-runtime', ['--json' => true]);
            $payload = json_decode(Artisan::output(), true);
        } finally {
            umask($previous);
        }
        $this->assertTrue(collect($payload['checks'])->firstWhere('check', 'shell umask')['ok']);
    }

    // -- feature readiness -----------------------------------------------------

    public function test_an_empty_estate_is_not_feature_ready(): void
    {
        // The defect this replaces, stated as a test. `feature_ready` was derived
        // from "no active place lacks a public code", and with no places at all
        // that count is 0, the condition holds, and the command announced
        // `feature ready : yes` on an estate with nothing in it — while
        // `intake:verify-entity-bound-readiness` exited 1 on the same database.
        //
        // Nothing is created here. That is the fixture.
        Artisan::call('production:verify-runtime', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertFalse($payload['feature_ready'], 'an estate with no places and no senders reported itself ready');
        // And it must still be deployable: an unready estate is not a broken build.
        $this->assertTrue($payload['deployment_ready']);
    }

    public function test_feature_readiness_never_disagrees_with_the_dedicated_verifier(): void
    {
        // The guard that matters. Two commands answering the same question on the
        // same database gave opposite answers in production, and the reassuring
        // one was the one that had checked least — it owned a second, weaker
        // implementation of a third of the rule.
        //
        // They now share `EntityBoundReadinessService`, and this fails if anyone
        // reintroduces a local judgement here.
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة'])->save();

        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'is_active' => true]);
        $sender->forceFill(['entity_id' => $entity->id])->save();

        Artisan::call('production:verify-runtime', ['--json' => true]);
        $featureReady = json_decode(Artisan::output(), true)['feature_ready'];

        $verifierExit = Artisan::call('intake:verify-entity-bound-readiness');

        $this->assertSame(
            $verifierExit === 0,
            $featureReady,
            'production:verify-runtime and intake:verify-entity-bound-readiness disagree about the same estate',
        );
    }

    public function test_feature_readiness_reports_senders_as_well_as_places(): void
    {
        // A place with a code and nothing else used to be enough. It is not: a
        // sender that no platform user stands behind cannot file anything, and
        // that is the condition entity-bound intake turns into a lockout.
        IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'is_active' => true]);

        Artisan::call('production:verify-runtime', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $senders = $this->check($payload, 'active senders ready to file');
        $this->assertFalse($senders['ok']);
        $this->assertStringContainsString('1 senders', $senders['detail']);

        // Counts, never the sender ids the service hands back — this output gets
        // pasted into tickets.
        $this->assertStringNotContainsString('700100', json_encode($payload['checks']));
    }

    // -- estate health ---------------------------------------------------------

    public function test_health_reports_counts_as_json(): void
    {
        Artisan::call('production:health', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('healthy', $payload);
        $this->assertArrayHasKey('metrics', $payload);
        $this->assertArrayHasKey('thresholds', $payload);

        foreach (['imports_pending', 'stuck_imports', 'orphan_artifacts', 'preview_storage_bytes'] as $metric) {
            $this->assertArrayHasKey($metric, $payload['metrics']);
        }
    }

    public function test_health_output_carries_no_identifier(): void
    {
        // The whole point. Every value below exists in the database and none of
        // it may appear in a metric.
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $reference = str_repeat('a', 40);
        $this->batch($reference, 'processing', now()->subDays(2));

        Artisan::call('production:health', ['--json' => true]);
        $output = Artisan::output();

        foreach ([$reference, 'شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'audit.csv'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $output, 'an identifier reached the health output');
        }
    }

    public function test_a_stuck_import_makes_health_exit_non_zero(): void
    {
        // Threshold zero: a stuck import always needs a human, so it must page.
        $this->batch(str_repeat('b', 40), 'processing', now()->subDays(2));

        $exit = Artisan::call('production:health', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertSame(1, $exit);
        $this->assertFalse($payload['healthy']);
        $this->assertSame(1, $payload['metrics']['stuck_imports']);
        $this->assertContains('stuck_imports', array_column($payload['breaches'], 'metric'));
    }

    public function test_a_recently_started_import_is_not_reported_as_stuck(): void
    {
        // An import that is merely running is not a problem. Confusing the two is
        // how an alert becomes noise and then becomes ignored.
        $this->batch(str_repeat('c', 40), 'processing', now());

        $exit = Artisan::call('production:health', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exit);
        $this->assertSame(0, $payload['metrics']['stuck_imports']);
        $this->assertSame(1, $payload['metrics']['imports_processing']);
    }

    public function test_a_healthy_estate_exits_zero(): void
    {
        $this->assertSame(0, Artisan::call('production:health', ['--json' => true]));
    }

    public function test_health_survives_unreadable_storage(): void
    {
        // A dashboard that dies when one of its inputs is unavailable tells you
        // nothing at the exact moment you need it most.
        config(['filesystems.disks.account_imports.root' => '/nonexistent/path/for/this/test']);

        $exit = Artisan::call('production:health', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('preview_storage_bytes', $payload['metrics']);
        $this->assertContains($exit, [0, 1]);
    }

    // -- identity counters -----------------------------------------------------
    //
    // These four exist because both of these checks were, for a while, reading
    // names that do not exist. The health command counted
    // `intake_supervisors.platform_user_id` — no such table, no such column — and
    // so reported a fully linked estate on an estate where nothing was linked.
    // The runtime verifier read `telegram.webhook_secret`, and there is no root
    // `telegram` config namespace, so it warned "not configured" no matter what
    // was configured.
    //
    // Neither could ever fail, and a check that cannot fail is quoted as evidence.

    public function test_the_health_command_counts_identities_that_have_no_platform_user(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);

        $linkedSender = IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل مربوط', 'is_active' => true,
        ]);
        $linkedSender->forceFill(['user_id' => User::factory()->create()->getKey()])->save();

        IntakeSender::create([
            'telegram_id' => '700200', 'label' => 'مرسل بلا حساب', 'is_active' => true,
        ]);
        IntakeSender::create([
            'telegram_id' => '700300', 'label' => 'مرسل آخر بلا حساب', 'is_active' => true,
        ]);

        IntakePartySupervisor::create([
            'classification_id' => $classification->id, 'name' => 'مشرف', 'telegram_id' => '800100', 'is_active' => true,
        ]);

        Artisan::call('production:health', ['--json' => true]);
        $metrics = json_decode(Artisan::output(), true)['metrics'];

        // Two of three senders and the only supervisor are unlinked. The version
        // this replaces answered 0 and 0 to exactly this fixture.
        $this->assertSame(2, $metrics['unlinked_senders']);
        $this->assertSame(1, $metrics['unlinked_supervisors']);
    }

    public function test_an_identity_counter_is_never_silently_zero_on_a_migrated_database(): void
    {
        // The structural guard. On a fully migrated database every one of these
        // must be a real measurement, so -1 here means the code is reading a
        // table, column or name that is not there — which is precisely how the
        // original defect presented, and it presented as a green dashboard.
        //
        // Point any of these three at something that does not exist and this test
        // fails, without needing to know what the wrong name was.
        Artisan::call('production:health', ['--json' => true]);
        $metrics = json_decode(Artisan::output(), true)['metrics'];

        foreach (['unlinked_senders', 'unlinked_supervisors', 'places_missing_public_code'] as $key) {
            $this->assertArrayHasKey($key, $metrics);
            $this->assertNotSame(-1, $metrics[$key], "{$key} could not be measured: it is reading a name that does not exist.");
        }
    }

    public function test_an_unmeasurable_identity_counter_reports_minus_one_rather_than_zero(): void
    {
        // The other half of the guarantee. When the schema genuinely is not there
        // — a pre-migration estate — the answer must be "cannot measure", not
        // "measured, and it is none". Those are different claims and only one of
        // them is honest here.
        // The whole table, not the column: SQLite refuses to drop a column that
        // carries a foreign key, and what is being simulated — a database that
        // predates the identity migration — is the table's absence anyway.
        Schema::drop('intake_identity_provisionings');
        Schema::drop('intake_senders');

        Artisan::call('production:health', ['--json' => true]);
        $metrics = json_decode(Artisan::output(), true)['metrics'];

        $this->assertSame(-1, $metrics['unlinked_senders']);
        // And an unmeasurable counter still must not page anybody: `healthy` is
        // derived from the import and storage thresholds alone.
        $this->assertTrue(json_decode(Artisan::output(), true)['healthy'] ?? true);
    }

    public function test_the_webhook_secret_check_reads_the_key_that_actually_holds_it(): void
    {
        config(['starlink_intake.webhook_secret' => 'a-configured-secret']);

        Artisan::call('production:verify-runtime', ['--json' => true]);
        $configured = $this->check(json_decode(Artisan::output(), true), 'intake webhook secret');

        config(['starlink_intake.webhook_secret' => '']);

        Artisan::call('production:verify-runtime', ['--json' => true]);
        $absent = $this->check(json_decode(Artisan::output(), true), 'intake webhook secret');

        // Read the wrong key and both of these are "not configured", because the
        // wrong key is null in both worlds. The check has to move.
        $this->assertTrue($configured['ok'], 'a configured secret was still reported as missing');
        $this->assertFalse($absent['ok']);
        $this->assertSame('configured', $configured['detail']);

        // Presence only, never the value — this output ends up in deploy transcripts.
        $this->assertStringNotContainsString('a-configured-secret', json_encode($configured));
    }

    /**
     * One check out of the verifier payload, by label.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function check(array $payload, string $label): array
    {
        foreach ($payload['checks'] as $check) {
            if ($check['check'] === $label) {
                return $check;
            }
        }

        $this->fail("the verifier no longer reports a check called '{$label}'");
    }

    private function batch(string $reference, string $status, \DateTimeInterface $startedAt): AccountImportBatch
    {
        $batch = new AccountImportBatch;
        $batch->forceFill([
            'reference' => $reference,
            'mode' => AccountImportBatch::MODE_UPSERT,
            'storage_key' => "previews/{$reference}.csv",
            'file_hash' => str_repeat('0', 64),
            'original_filename' => 'audit.csv',
            'actor_user_id' => User::factory()->create()->getKey(),
            'status' => $status,
            'summary' => [],
            'expires_at' => now()->addHour(),
            'processing_started_at' => $startedAt,
        ])->save();

        return $batch;
    }
}
