<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Naming the platform user behind a historical request.
 *
 * The rule these tests exist to hold: attribution comes from an exact chat-id
 * match and from nothing else. A row that cannot be resolved that way stays
 * null — an unattributed request is a smaller problem than a misattributed one,
 * because only one of them is visible to the wrong person.
 */
final class RequestAttributionTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'app/Modules/StarlinkIntake/Database/migrations/2026_08_03_000001_attribute_intake_submissions_to_platform_users.php';

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    // -- schema ----------------------------------------------------------------

    public function test_the_column_exists_and_starts_null(): void
    {
        $this->assertTrue(Schema::hasColumn('intake_submissions', 'created_by_user_id'));
        $this->assertNull($this->submission('700100')->created_by_user_id);
    }

    public function test_up_down_up_leaves_every_request_intact(): void
    {
        $submission = $this->submission('700100');
        $before = DB::table('intake_submissions')->where('id', $submission->id)
            ->first(['id', 'reference', 'command', 'identifier_value', 'status', 'approval_status', 'owner_operator_id']);

        $this->rollback();
        $this->assertFalse(Schema::hasColumn('intake_submissions', 'created_by_user_id'));
        $this->assertDatabaseHas('intake_submissions', ['id' => $submission->id]);

        $this->rerun();

        $after = DB::table('intake_submissions')->where('id', $submission->id)
            ->first(['id', 'reference', 'command', 'identifier_value', 'status', 'approval_status', 'owner_operator_id']);
        $this->assertEquals($before, $after, 'the migration changed a request');
    }

    public function test_rollback_drops_only_the_attribution_column(): void
    {
        $this->submission('700100');

        $this->rollback();

        foreach (['id', 'reference', 'command', 'status', 'approval_status', 'sender_telegram_id', 'owner_operator_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('intake_submissions', $column), "[{$column}] was dropped");
        }
        $this->assertFalse(Schema::hasColumn('intake_submissions', 'created_by_user_id'));

        $this->rerun();
    }

    public function test_up_down_up_is_repeatable(): void
    {
        foreach (range(1, 3) as $_) {
            $this->rollback();
            $this->assertFalse(Schema::hasColumn('intake_submissions', 'created_by_user_id'));
            $this->rerun();
            $this->assertTrue(Schema::hasColumn('intake_submissions', 'created_by_user_id'));
        }
    }

    // -- report ----------------------------------------------------------------

    public function test_the_report_separates_resolvable_from_unresolvable(): void
    {
        $user = $this->linkedSender('700100');
        $this->submission('700100');            // resolvable
        $this->submission('700200');            // no sender row at all
        $this->unlinkedSender('700300');
        $this->submission('700300');            // sender row, no user

        $report = $this->service()->report();

        $this->assertSame(3, $report['total']);
        $this->assertSame(0, $report['attributed']);
        $this->assertSame(1, $report['resolvable']);
        $this->assertCount(2, $report['unresolved']);

        $reasons = array_column($report['unresolved'], 'reason');
        $this->assertContains(RequestAttributionService::UNRESOLVED_NO_SENDER_ROW, $reasons);
        $this->assertContains(RequestAttributionService::UNRESOLVED_SENDER_UNLINKED, $reasons);
        $this->assertNotNull($user);
    }

    public function test_the_report_carries_no_names_or_request_contents(): void
    {
        $this->linkedSender('700100');
        $this->submission('700100', 'ut-secret-identifier', 'اسم العميل السري');

        $encoded = (string) json_encode($this->service()->report(), JSON_UNESCAPED_UNICODE);

        foreach (['ut-secret-identifier', 'اسم العميل السري', 'مرسل', '700100'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded, "[{$leak}] leaked into the report");
        }
    }

    public function test_the_report_command_always_exits_zero(): void
    {
        $this->submission('700100');

        $this->artisan('intake:report-request-attribution --json')->assertExitCode(0);
    }

    // -- backfill --------------------------------------------------------------

    public function test_the_dry_run_writes_nothing(): void
    {
        $this->linkedSender('700100');
        $submission = $this->submission('700100');

        $result = $this->service()->backfill(false);

        $this->assertFalse($result['applied']);
        $this->assertSame(1, $result['candidates']);
        $this->assertNull($submission->fresh()->created_by_user_id);
        $this->assertDatabaseMissing('audit_events', ['action' => 'intake.request_attribution.backfilled']);
    }

    public function test_apply_attributes_only_exact_chat_matches(): void
    {
        $user = $this->linkedSender('700100');
        $resolvable = $this->submission('700100');
        $orphan = $this->submission('700200');

        $result = $this->service()->backfill(true);

        $this->assertSame(1, $result['attributed']);
        $this->assertSame($user->id, $resolvable->fresh()->created_by_user_id);
        $this->assertNull($orphan->fresh()->created_by_user_id, 'an unmatched row was guessed');
    }

    public function test_nothing_is_inferred_from_a_label_or_a_customer_name(): void
    {
        // Same label, same holder name, different chat. If attribution ever
        // looked at either, this row would be handed to the wrong person.
        $user = $this->linkedSender('700100', 'مرسل الشام');
        $decoy = $this->submission('999999', 'ut-decoy', 'Ahmad Ali');
        $decoy->forceFill(['sender_label' => 'مرسل الشام'])->save();

        $this->service()->backfill(true);

        $this->assertNull($decoy->fresh()->created_by_user_id);
        $this->assertNotNull($user);
    }

    public function test_apply_is_idempotent(): void
    {
        $this->linkedSender('700100');
        $submission = $this->submission('700100');

        $first = $this->service()->backfill(true);
        $attributed = $submission->fresh()->created_by_user_id;
        $second = $this->service()->backfill(true);

        $this->assertSame(1, $first['attributed']);
        $this->assertSame(0, $second['attributed']);
        $this->assertSame($attributed, $submission->fresh()->created_by_user_id);
    }

    public function test_an_existing_attribution_is_never_overwritten(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_SENDER]);
        $this->linkedSender('700100');
        $submission = $this->submission('700100');
        DB::table('intake_submissions')->where('id', $submission->id)
            ->update(['created_by_user_id' => $other->id]);

        $this->service()->backfill(true);

        $this->assertSame($other->id, $submission->fresh()->created_by_user_id);
    }

    public function test_the_backfill_changes_no_request_state(): void
    {
        $this->linkedSender('700100');
        $submission = $this->submission('700100');
        $before = DB::table('intake_submissions')->where('id', $submission->id)
            ->first(['status', 'approval_status', 'owner_operator_id', 'reference', 'identifier_value', 'updated_at']);

        $this->service()->backfill(true);

        $after = DB::table('intake_submissions')->where('id', $submission->id)
            ->first(['status', 'approval_status', 'owner_operator_id', 'reference', 'identifier_value', 'updated_at']);
        $this->assertEquals($before, $after, 'the backfill touched request state');
    }

    public function test_the_backfill_audits_counts_only(): void
    {
        $this->linkedSender('700100');
        $this->submission('700100');

        $this->service()->backfill(true);

        $row = DB::table('audit_events')->where('action', 'intake.request_attribution.backfilled')->first();
        $this->assertNotNull($row);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'intake.request_attribution.backfilled')->count());
        $this->assertStringNotContainsString('700100', (string) $row->metadata);
    }

    public function test_the_commands_fail_clearly_before_the_migration(): void
    {
        $this->submission('700100');
        $this->rollback();

        try {
            $this->artisan('intake:backfill-request-attribution --apply')->assertExitCode(1);
            $this->artisan('intake:report-request-attribution')->assertExitCode(0);
            $this->assertTrue($this->service()->report()['migration_pending']);
        } finally {
            $this->rerun();
        }
    }

    // -- helpers ---------------------------------------------------------------

    private function service(): RequestAttributionService
    {
        return app(RequestAttributionService::class);
    }

    private function submission(string $chatId, string $identifier = 'ut-x', string $holder = 'Ahmad'): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'command' => 'fault',
            'reference' => 'REF-'.$chatId.'-'.$identifier,
            'identifier_type' => 'serial',
            'identifier_value' => $identifier,
            'holder_name' => $holder,
            'sender_telegram_id' => $chatId,
            'sender_label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ])->save();

        return $submission;
    }

    private function linkedSender(string $chatId, string $label = 'مرسل'): User
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => $chatId]);
        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $chatId,
            'label' => $label,
            'classification_id' => $this->classification->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user;
    }

    private function unlinkedSender(string $chatId): void
    {
        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $chatId,
            'label' => 'مرسل بلا حساب',
            'classification_id' => $this->classification->id,
            'is_active' => true,
        ])->save();
    }

    private function rollback(): void
    {
        require_once base_path(self::MIGRATION);
        (require base_path(self::MIGRATION))->down();
    }

    private function rerun(): void
    {
        (require base_path(self::MIGRATION))->up();
    }
}
