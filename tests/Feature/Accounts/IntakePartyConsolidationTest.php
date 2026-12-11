<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\IntakePartyConsolidationService;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The intake-party → classification mapping.
 *
 * The rule that matters most is the one about refusing: this must never resolve
 * an ambiguous case by picking a side, because on production the wrong side
 * means senders filing under the wrong branch and inventory handed to the wrong
 * customer.
 */
final class IntakePartyConsolidationTest extends TestCase
{
    use RefreshDatabase;

    // ---- mapping rules ---------------------------------------------------

    public function test_rule_1_an_existing_classification_link_is_reused(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'اسم مختلف تماماً']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        $resolved = $this->service()->resolveMapping();

        // The explicit link wins over the name, which does not match.
        $this->assertSame($classification->id, $resolved['mapping'][$party->id]);
        $this->assertSame(0, $resolved['created']);
        $this->assertSame(1, $classification->fresh()->count());
    }

    public function test_rule_2_a_single_normalised_name_match_is_reused(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        // Same name with different whitespace — the normalised form matches.
        $party = IntakeParty::create(['name' => '  شركة   الشام ']);

        $resolved = $this->service()->resolveMapping();

        $this->assertSame($classification->id, $resolved['mapping'][$party->id]);
        $this->assertSame(0, $resolved['created']);
    }

    public function test_rule_3_a_party_with_no_match_gets_a_new_classification(): void
    {
        $creator = User::factory()->create();
        $party = IntakeParty::create(['name' => 'جهة جديدة']);
        $party->forceFill(['added_by_user_id' => $creator->id, 'is_active' => false])->save();

        $resolved = $this->service()->resolveMapping();

        $created = Classification::query()->findOrFail($resolved['mapping'][$party->id]);
        $this->assertSame(1, $resolved['created']);
        $this->assertSame('جهة جديدة', $created->name);
        // Identity carried across, not invented.
        $this->assertFalse((bool) $created->is_active);
        $this->assertSame($creator->id, $created->created_by_user_id);
    }

    public function test_rule_4_duplicate_normalised_party_names_are_refused(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);
        IntakeParty::create(['name' => 'شركة  الشام']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/normalise to the same name/');

        $this->service()->resolveMapping();
    }

    public function test_rule_5_two_parties_claiming_one_classification_are_refused(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        foreach (['أولى', 'ثانية'] as $name) {
            $party = IntakeParty::create(['name' => $name]);
            $party->forceFill(['classification_id' => $classification->id])->save();
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/is claimed by 2 parties/');

        $this->service()->resolveMapping();
    }

    public function test_a_dangling_classification_link_is_refused(): void
    {
        $party = IntakeParty::create(['name' => 'جهة']);

        // The foreign key makes this state impossible to create normally, which
        // is why the guard is defensive rather than routine — it exists for a
        // dump restored with FK checks off, which is how the documented
        // production restore loads a backup.
        //
        // SQLite ignores `PRAGMA foreign_keys = OFF` inside a transaction, and
        // RefreshDatabase wraps every test in one, so the state cannot be built
        // on the test driver. Exercised on MySQL only.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite cannot suspend foreign keys inside the test transaction.');
        }

        $this->withoutForeignKeyChecks(function () use ($party): void {
            DB::table('intake_parties')->where('id', $party->id)->update(['classification_id' => 9999]);
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/no longer exists/');

        $this->service()->resolveMapping();
    }

    public function test_nothing_is_written_when_the_mapping_is_refused(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);
        IntakeParty::create(['name' => 'شركة  الشام']);
        $before = Classification::query()->count();

        try {
            $this->service()->resolveMapping();
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($before, Classification::query()->count(), 'a refused mapping must not create classifications');
    }

    // ---- relationship migration ------------------------------------------

    public function test_every_relation_the_party_owned_is_repointed(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id, 'is_active' => true]);
        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700200', 'is_active' => true,
        ]);
        $submission = $this->submission($party->id);
        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $account->forceFill(['intake_party_id' => $party->id, 'device_type' => 'standard'])->save();

        $service = $this->service();
        $resolved = $service->resolveMapping();
        $service->applyMapping($resolved['mapping']);

        $classificationId = $resolved['mapping'][$party->id];
        $this->assertSame($classificationId, (int) $sender->fresh()->classification_id);
        $this->assertSame($classificationId, (int) $supervisor->fresh()->classification_id);
        $this->assertSame($classificationId, (int) $submission->fresh()->classification_id);
        $this->assertSame($classificationId, (int) $account->fresh()->classification_id);
        // The party keeps its link so a re-run resolves through rule 1.
        $this->assertSame($classificationId, (int) $party->fresh()->classification_id);
    }

    public function test_the_telegram_group_moves_to_the_classification(): void
    {
        $group = IntakeGroup::create([
            'name' => 'مجموعة', 'telegram_chat_id' => '-1001234', 'is_active' => true,
        ]);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['group_id' => $group->id])->save();

        $service = $this->service();
        $resolved = $service->resolveMapping();
        $service->applyMapping($resolved['mapping']);

        $classification = Classification::query()->findOrFail($resolved['mapping'][$party->id]);
        $this->assertSame($group->id, (int) $classification->intake_group_id);
    }

    public function test_it_is_idempotent(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id, 'is_active' => true]);

        $service = $this->service();
        $first = $service->resolveMapping();
        $service->applyMapping($first['mapping']);

        // Second run: same target, no new classification, no duplicated rows.
        $second = $this->service();
        $again = $second->resolveMapping();
        $second->applyMapping($again['mapping']);

        $this->assertSame($first['mapping'][$party->id], $again['mapping'][$party->id]);
        $this->assertSame(1, Classification::query()->count(), 're-running must not create a second classification');
        $this->assertSame(1, IntakeSender::query()->count(), 're-running must not duplicate senders');
        $this->assertSame(0, $again['created']);
    }

    public function test_a_hand_corrected_value_is_not_overwritten_by_a_rerun(): void
    {
        $other = Classification::create(['name' => 'تصنيف آخر']);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id, 'is_active' => true]);

        $service = $this->service();
        $resolved = $service->resolveMapping();
        $service->applyMapping($resolved['mapping']);

        // An administrator moves the sender afterwards.
        $sender->forceFill(['classification_id' => $other->id])->save();

        $rerun = $this->service();
        $rerun->applyMapping($rerun->resolveMapping()['mapping']);

        $this->assertSame($other->id, (int) $sender->fresh()->classification_id, 'a re-run must not undo a manual correction');
    }

    public function test_legacy_party_columns_survive_the_migration(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $submission = $this->submission($party->id);

        $service = $this->service();
        $service->applyMapping($service->resolveMapping()['mapping']);

        // The expand stage keeps the old column so un-switched readers work.
        $this->assertSame($party->id, (int) $submission->fresh()->party_id);
    }

    private function submission(int $partyId): IntakeSubmission
    {
        return IntakeSubmission::create([
            'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'أحمد', 'device_type' => 'mini',
            'sender_telegram_id' => '700100', 'party_id' => $partyId,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);
    }

    private function service(): IntakePartyConsolidationService
    {
        return new IntakePartyConsolidationService;
    }

    /** Runs a callback with foreign-key enforcement suspended, on either driver. */
    private function withoutForeignKeyChecks(callable $callback): void
    {
        $driver = DB::connection()->getDriverName();
        $driver === 'sqlite'
            ? DB::statement('PRAGMA foreign_keys = OFF')
            : DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $callback();
        } finally {
            $driver === 'sqlite'
                ? DB::statement('PRAGMA foreign_keys = ON')
                : DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
