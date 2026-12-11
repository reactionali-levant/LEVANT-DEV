<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\IdentityBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The backfill's whole value is what it refuses to do. These cover the refusals
 * first: no name matching, no guessed entity, no linking into ambiguity, and
 * nothing written at all unless somebody asked for it.
 */
final class IdentityBackfillTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'تصنيف أ']);
    }

    // ---- refusals -----------------------------------------------------------------

    public function test_a_matching_name_is_not_evidence_and_does_not_link(): void
    {
        $sender = $this->senderRow('70001', 'سامي');
        // Same display name, different chat. A name is chosen by its owner.
        User::factory()->create([
            'name' => 'سامي', 'role' => User::ROLE_SENDER, 'telegram_chat_id' => '99999',
        ]);

        $applied = $this->service()->apply(null);

        $this->assertSame(0, $applied['senders']);
        $this->assertNull($sender->fresh()->user_id);
    }

    public function test_a_user_with_the_wrong_role_is_never_adopted(): void
    {
        $sender = $this->senderRow('70002');
        User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '70002']);

        $report = $this->service()->report();

        $this->assertSame(IdentityBackfillService::ROLE_MISMATCH, $report['senders']['conflicts'][0]['reason']);
        $this->service()->apply(null);
        $this->assertNull($sender->fresh()->user_id);
    }

    public function test_a_disabled_user_is_reported_rather_than_linked(): void
    {
        $this->senderRow('70003');
        User::factory()->create([
            'role' => User::ROLE_SENDER, 'telegram_chat_id' => '70003', 'disabled_at' => now(),
        ]);

        $report = $this->service()->report();

        $this->assertSame(IdentityBackfillService::USER_DISABLED, $report['senders']['conflicts'][0]['reason']);
        $this->assertSame(0, $this->service()->apply(null)['senders']);
    }

    public function test_a_placeholder_chat_id_can_never_match_anybody(): void
    {
        $sender = IntakeSender::create([
            'telegram_id' => 'pending:1', 'label' => 'قيد الانتظار', 'is_active' => true,
        ]);
        User::factory()->create(['id' => 1, 'role' => User::ROLE_SENDER, 'telegram_chat_id' => '1']);

        $report = $this->service()->report();

        $this->assertSame(0, count($report['senders']['matchable']));
        $this->service()->apply(null);
        $this->assertNull($sender->fresh()->user_id);
    }

    public function test_a_supervisor_assigned_to_a_different_classification_is_a_conflict(): void
    {
        $other = Classification::create(['name' => 'تصنيف ب']);
        $record = $this->supervisorRow($this->classification, '70004');
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '70004',
        ]);
        $this->grant($user, ['classification_id' => $other->id]);

        $report = $this->service()->report();

        $this->assertSame(
            IdentityBackfillService::CLASSIFICATION_MISMATCH,
            $report['supervisors']['conflicts'][0]['reason'],
        );
        $this->service()->apply(null);
        $this->assertNull($record->fresh()->user_id);
    }

    public function test_a_supervisor_with_no_assignment_at_all_is_a_conflict(): void
    {
        $record = $this->supervisorRow($this->classification, '70005');
        User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '70005',
        ]);

        $this->service()->apply(null);

        $this->assertNull($record->fresh()->user_id);
    }

    // ---- what it does do -------------------------------------------------------------

    public function test_a_sender_is_linked_on_an_exact_chat_id_match(): void
    {
        $sender = $this->senderRow('70006');
        $user = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '70006']);

        $report = $this->service()->report();
        $this->assertSame(1, count($report['senders']['matchable']));
        // Even a clean match is not a finished sender.
        $this->assertSame(
            IdentityBackfillService::ENTITY_UNASSIGNED,
            $report['senders']['matchable'][0]['still_needs'],
        );

        $applied = $this->service()->apply(null);

        $this->assertSame(1, $applied['senders']);
        $this->assertSame($user->id, (int) $sender->fresh()->user_id);
    }

    public function test_the_entity_is_never_guessed_from_the_classification(): void
    {
        $sender = $this->senderRow('70007');
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة الوحيدة'])->save();
        $user = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '70007']);

        $this->service()->apply(null);

        // Exactly one entity exists under the classification, and it is still
        // not assumed: nobody recorded that this is where this sender belongs.
        $this->assertNull($sender->fresh()->entity_id);
        $this->assertSame(0, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(
            IdentityBackfillService::ENTITY_UNASSIGNED,
            $this->service()->report()['senders']['incomplete'][0]['reason'],
        );
    }

    public function test_a_supervisor_whose_assignment_agrees_is_linked_and_keeps_its_id(): void
    {
        $record = $this->supervisorRow($this->classification, '70008');
        $originalId = $record->id;
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '70008',
        ]);
        $this->grant($user, ['classification_id' => $this->classification->id]);

        $applied = $this->service()->apply(null);

        $this->assertSame(1, $applied['supervisors']);
        $this->assertSame($originalId, $record->fresh()->id);
        $this->assertSame($user->id, (int) $record->fresh()->user_id);
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $this->senderRow('70009');
        User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '70009']);

        $this->assertSame(1, $this->service()->apply(null)['senders']);
        $this->assertSame(0, $this->service()->apply(null)['senders']);
    }

    // ---- the commands ------------------------------------------------------------------

    public function test_the_report_command_writes_nothing(): void
    {
        $this->senderRow('70010');
        User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '70010']);

        $this->artisan('intake:report-platform-identities')->assertExitCode(0);

        $this->assertNull(IntakeSender::firstOrFail()->user_id);
    }

    public function test_the_backfill_command_is_dry_unless_apply_is_given(): void
    {
        $this->senderRow('70011');
        User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '70011']);

        $this->artisan('intake:backfill-platform-identities')->assertExitCode(0);
        $this->assertNull(IntakeSender::firstOrFail()->user_id);

        $this->artisan('intake:backfill-platform-identities --apply')->assertExitCode(0);
        $this->assertNotNull(IntakeSender::firstOrFail()->user_id);
    }

    public function test_the_audit_entry_carries_counts_not_people(): void
    {
        $this->senderRow('70012', 'سامي');
        User::factory()->create([
            'name' => 'سامي', 'email' => 'sami@example.test',
            'role' => User::ROLE_SENDER, 'telegram_chat_id' => '70012',
        ]);

        $this->service()->apply(null);

        $metadata = (string) DB::table('audit_events')
            ->where('action', 'identity.backfill.applied')->value('metadata');

        $this->assertStringContainsString('senders_linked', $metadata);
        $this->assertStringNotContainsString('سامي', $metadata);
        $this->assertStringNotContainsString('sami@example.test', $metadata);
        $this->assertStringNotContainsString('70012', $metadata);
    }

    public function test_the_report_names_ids_and_reasons_only(): void
    {
        $this->senderRow('70013', 'سامي');
        User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '70013']);

        $encoded = (string) json_encode($this->service()->report(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('سامي', $encoded);
        $this->assertStringNotContainsString('70013', $encoded);
    }

    // ---- helpers -----------------------------------------------------------------------

    private function service(): IdentityBackfillService
    {
        return app(IdentityBackfillService::class);
    }

    private function senderRow(string $telegramId, string $label = 'مرسل'): IntakeSender
    {
        $sender = IntakeSender::create([
            'telegram_id' => $telegramId, 'label' => $label, 'is_active' => true,
        ]);
        $sender->forceFill(['classification_id' => $this->classification->id])->save();

        return $sender;
    }

    private function supervisorRow(Classification $classification, string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف',
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }
}
