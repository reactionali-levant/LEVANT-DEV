<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Announcements sent before runs existed keep their history as runs, and the
 * same recipient can then be sent an announcement again.
 *
 * Run from the shape before the migration — `down()` first, then the rows a
 * production database holds, then `up()` — so the upgrade is tested on real
 * old data and not only on a fresh schema.
 */
final class AnnouncementRunsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_16_000001_create_intake_announcement_runs.php');
    }

    public function test_sent_announcements_become_runs_and_a_recipient_can_be_sent_again(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasTable('intake_announcement_runs'));

        $admin = User::factory()->create();
        $sent = $this->announcement($admin, 'partial_failed');
        $this->delivery($sent, 'admin_user', $admin->id, '900', 'sent');
        $this->delivery($sent, 'sender', 1, '501', 'sent');
        $this->delivery($sent, 'sender', 2, '502', 'failed');
        $draft = $this->announcement($admin, 'draft');

        $migration->up();

        $runs = DB::table('intake_announcement_runs')->where('announcement_id', $sent)->orderBy('id')->get();
        $this->assertSame(['test', 'send'], $runs->pluck('kind')->all());
        $this->assertSame(['sent', 'partial_failed'], $runs->pluck('status')->all());
        $this->assertSame([1, 2], $runs->pluck('recipient_count')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([1, 1], $runs->pluck('sent_count')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([0, 1], $runs->pluck('failed_count')->map(fn ($n) => (int) $n)->all());
        $this->assertSame((int) $admin->id, (int) $runs[0]->started_by_user_id);
        $this->assertSame('نص '.$sent, $runs[1]->text_snapshot);

        // Every old delivery belongs to its run; nothing was deleted.
        $this->assertSame(0, DB::table('intake_announcement_deliveries')->whereNull('run_id')->count());
        $this->assertSame(3, DB::table('intake_announcement_deliveries')->count());
        $this->assertSame(0, DB::table('intake_announcement_runs')->where('announcement_id', $draft)->count());

        // A second send to the same recipient is a new run, not a collision.
        $again = DB::table('intake_announcement_runs')->insertGetId([
            'announcement_id' => $sent, 'kind' => 'send', 'text_snapshot' => 'مرة ثانية', 'status' => 'sending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->delivery($sent, 'sender', 1, '501', 'pending', $again);
        $this->assertSame(2, DB::table('intake_announcement_deliveries')->where('recipient_type', 'sender')->where('recipient_id', 1)->count());

        // Within one run, a recipient is still one delivery.
        $this->expectException(QueryException::class);
        $this->delivery($sent, 'sender', 1, '501', 'pending', $again);
    }

    /** Once a recipient was sent one announcement twice, the old shape cannot come back without deleting history. */
    public function test_rollback_refuses_after_a_resend(): void
    {
        $admin = User::factory()->create();
        $announcement = $this->announcement($admin, 'sent');
        foreach ([1, 2] as $attempt) {
            $run = DB::table('intake_announcement_runs')->insertGetId([
                'announcement_id' => $announcement, 'kind' => 'send', 'text_snapshot' => 'x', 'status' => 'sent',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->delivery($announcement, 'sender', 1, '501', 'sent', $run);
        }

        try {
            $this->migration()->down();
            $this->fail('the rollback dropped a re-send');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('more than once', $refused->getMessage());
        }
        $this->assertTrue(Schema::hasTable('intake_announcement_runs'));
        $this->assertSame(2, DB::table('intake_announcement_deliveries')->count());
    }

    private function announcement(User $admin, string $status): int
    {
        $id = DB::table('intake_announcements')->insertGetId([
            'created_by_user_id' => $admin->id, 'text' => 'نص', 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('intake_announcements')->where('id', $id)->update(['text' => 'نص '.$id]);

        return $id;
    }

    private function delivery(int $announcement, string $type, int $recipient, string $chat, string $status, ?int $run = null): void
    {
        DB::table('intake_announcement_deliveries')->insert(array_filter([
            'announcement_id' => $announcement, 'run_id' => $run, 'recipient_type' => $type, 'recipient_id' => $recipient,
            'telegram_id' => $chat, 'status' => $status, 'attempted_at' => $status === 'pending' ? null : now(),
            'created_at' => now(), 'updated_at' => now(),
        ], fn ($value) => $value !== null));
    }
}
