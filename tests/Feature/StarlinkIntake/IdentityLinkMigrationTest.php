<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The identity migration is additive, and "additive" has to be provable.
 *
 * Rolling it back must leave every compatibility record where it was, with the
 * primary key that historical approvals name. A migration that could not be
 * undone without losing attribution would not be safe to deploy ahead of the
 * code that uses it, and deploying it ahead is the entire plan.
 */
final class IdentityLinkMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'app/Modules/StarlinkIntake/Database/migrations/2026_07_31_000001_link_intake_identities_to_platform_users.php';

    public function test_the_new_columns_and_table_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('intake_senders', 'user_id'));
        $this->assertTrue(Schema::hasColumn('intake_senders', 'entity_id'));
        $this->assertTrue(Schema::hasColumn('intake_party_supervisors', 'user_id'));
        $this->assertTrue(Schema::hasTable('intake_identity_provisionings'));
    }

    public function test_existing_rows_stay_valid_with_the_new_columns_unset(): void
    {
        // Every row that predates this migration looks like this one.
        $sender = IntakeSender::create([
            'telegram_id' => '90001', 'label' => 'مرسل قديم', 'is_active' => true,
        ]);

        $this->assertNull($sender->fresh()->user_id);
        $this->assertNull($sender->fresh()->entity_id);
        $this->assertTrue((bool) $sender->fresh()->is_active);
    }

    public function test_two_records_cannot_share_one_platform_user(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER]);
        $first = IntakeSender::create(['telegram_id' => '90002', 'label' => 'أ', 'is_active' => true]);
        $first->forceFill(['user_id' => $user->id])->save();

        $second = IntakeSender::create(['telegram_id' => '90003', 'label' => 'ب', 'is_active' => true]);

        $this->expectException(QueryException::class);
        $second->forceFill(['user_id' => $user->id])->save();
    }

    public function test_two_supervisor_records_cannot_share_one_platform_user(): void
    {
        $classification = Classification::create(['name' => 'تصنيف أ']);
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);

        $first = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'أ', 'telegram_id' => '90004', 'is_active' => true,
        ]);
        $first->forceFill(['user_id' => $user->id])->save();

        $second = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'ب', 'telegram_id' => '90005', 'is_active' => true,
        ]);

        $this->expectException(QueryException::class);
        $second->forceFill(['user_id' => $user->id])->save();
    }

    public function test_many_records_may_be_unlinked_at_once(): void
    {
        // Unique-when-set. Halfway through a migration most rows are null, and
        // that has to be an ordinary state rather than a constraint violation.
        foreach (['90006', '90007', '90008'] as $chatId) {
            IntakeSender::create(['telegram_id' => $chatId, 'label' => 'م', 'is_active' => true]);
        }

        $this->assertSame(3, IntakeSender::whereNull('user_id')->count());
    }

    public function test_rollback_and_re_migrate_preserves_every_record_and_its_primary_key(): void
    {
        $classification = Classification::create(['name' => 'تصنيف أ']);
        $sender = IntakeSender::create(['telegram_id' => '90009', 'label' => 'مرسل', 'is_active' => true]);
        $supervisor = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف', 'telegram_id' => '90010', 'is_active' => true,
        ]);

        $before = [
            'sender_id' => $sender->id,
            'supervisor_id' => $supervisor->id,
            'sender_count' => IntakeSender::count(),
            'supervisor_count' => IntakePartySupervisor::count(),
        ];

        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--realpath' => false, '--force' => true]);

        $this->assertFalse(Schema::hasColumn('intake_senders', 'user_id'));
        $this->assertFalse(Schema::hasTable('intake_identity_provisionings'));
        // The rows themselves are untouched — this is the whole point.
        $this->assertSame($before['sender_count'], DB::table('intake_senders')->count());
        $this->assertSame($before['sender_id'], (int) DB::table('intake_senders')->value('id'));
        $this->assertSame($before['supervisor_id'], (int) DB::table('intake_party_supervisors')->value('id'));

        Artisan::call('migrate', ['--path' => self::MIGRATION, '--realpath' => false, '--force' => true]);

        $this->assertTrue(Schema::hasColumn('intake_senders', 'user_id'));
        $this->assertTrue(Schema::hasTable('intake_identity_provisionings'));
        $this->assertSame($before['sender_id'], IntakeSender::firstOrFail()->id);
        $this->assertSame($before['supervisor_id'], IntakePartySupervisor::firstOrFail()->id);
    }

    public function test_a_rollback_does_not_break_historical_approval_references(): void
    {
        $classification = Classification::create(['name' => 'تصنيف أ']);
        $supervisor = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف', 'telegram_id' => '90011', 'is_active' => true,
        ]);

        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--realpath' => false, '--force' => true]);
        Artisan::call('migrate', ['--path' => self::MIGRATION, '--realpath' => false, '--force' => true]);

        // Anything that recorded "approved by #N" still resolves to the same
        // person after a full down-and-up cycle.
        $this->assertSame($supervisor->id, IntakePartySupervisor::firstOrFail()->id);
        $this->assertSame('مشرف', IntakePartySupervisor::firstOrFail()->name);
    }
}
