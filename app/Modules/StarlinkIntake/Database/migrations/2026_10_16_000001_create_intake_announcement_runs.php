<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An announcement is message content; each send is a run of its own
 * (2026-10-16).
 *
 * A delivery was unique per (announcement, recipient), so an announcement could
 * reach a person once, ever, and a second «إرسال» re-used the first attempt's
 * rows. Now an announcement keeps its text and a saved audience, and every send
 * — a test to oneself, a send, a re-send — is an `intake_announcement_runs` row
 * with the text it sent and the audience it resolved, and its own deliveries.
 * Uniqueness moves to (run, recipient).
 *
 * The sends already made are kept as runs: each announcement's deliveries
 * become a `test` run (the deliveries to an administrator) and a `send` run
 * (the Senders), counted from those deliveries. Nothing is deleted.
 *
 * ## Rollback
 *
 * `down()` restores the old shape only while no recipient was sent one
 * announcement twice. Once a re-send exists the old unique index cannot be
 * rebuilt without deleting history, so it refuses by name instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_announcement_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('announcement_id')->constrained('intake_announcements')->restrictOnDelete();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->text('text_snapshot');
            $table->json('audience_snapshot')->nullable();
            $table->string('status', 32)->index();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['announcement_id', 'id']);
        });

        Schema::table('intake_announcements', function (Blueprint $table): void {
            $table->json('audience')->nullable()->after('text');
        });

        Schema::table('intake_announcement_deliveries', function (Blueprint $table): void {
            $table->foreignId('run_id')->nullable()->after('announcement_id')
                ->constrained('intake_announcement_runs')->restrictOnDelete();
        });

        $this->backfillRuns();

        Schema::table('intake_announcement_deliveries', function (Blueprint $table): void {
            $table->dropUnique('intake_announcement_delivery_recipient_unique');
            $table->unique(['run_id', 'recipient_type', 'recipient_id'], 'intake_announcement_delivery_run_recipient_unique');
            $table->index(['run_id', 'status']);
        });
    }

    public function down(): void
    {
        $twice = DB::table('intake_announcement_deliveries')
            ->select('announcement_id', 'recipient_type', 'recipient_id')
            ->groupBy('announcement_id', 'recipient_type', 'recipient_id')
            ->havingRaw('count(*) > 1')
            ->exists();
        if ($twice) {
            throw new RuntimeException('intake_announcement_runs: a recipient was sent one announcement more than once; the old unique index cannot be restored without deleting delivery history.');
        }

        // The foreign key first: MySQL refuses to drop the last index a
        // constraint still uses (1553).
        Schema::table('intake_announcement_deliveries', function (Blueprint $table): void {
            $table->dropForeign(['run_id']);
        });
        Schema::table('intake_announcement_deliveries', function (Blueprint $table): void {
            $table->dropUnique('intake_announcement_delivery_run_recipient_unique');
            $table->dropIndex(['run_id', 'status']);
            $table->unique(['announcement_id', 'recipient_type', 'recipient_id'], 'intake_announcement_delivery_recipient_unique');
            $table->dropColumn('run_id');
        });

        Schema::table('intake_announcements', function (Blueprint $table): void {
            $table->dropColumn('audience');
        });

        Schema::dropIfExists('intake_announcement_runs');
    }

    /** One run per kind of delivery each announcement already made, counted from its rows. */
    private function backfillRuns(): void
    {
        $kinds = ['admin_user' => 'test', 'sender' => 'send'];

        DB::table('intake_announcements')->orderBy('id')->each(function (object $announcement) use ($kinds): void {
            foreach ($kinds as $recipientType => $kind) {
                $rows = DB::table('intake_announcement_deliveries')
                    ->where('announcement_id', $announcement->id)
                    ->where('recipient_type', $recipientType);
                if (! (clone $rows)->exists()) {
                    continue;
                }

                $counts = (clone $rows)->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
                $sent = (int) ($counts['sent'] ?? 0);
                $failed = (int) ($counts['failed'] ?? 0);
                $skipped = (int) ($counts['skipped'] ?? 0);
                $pending = (int) ($counts['pending'] ?? 0);
                $total = $sent + $failed + $skipped + $pending;

                $runId = DB::table('intake_announcement_runs')->insertGetId([
                    'announcement_id' => $announcement->id,
                    'started_by_user_id' => $kind === 'test' ? (clone $rows)->value('recipient_id') : $announcement->created_by_user_id,
                    'kind' => $kind,
                    'text_snapshot' => $announcement->text,
                    'audience_snapshot' => json_encode($kind === 'test' ? ['test' => true] : ['legacy' => 'all_active_senders']),
                    'status' => match (true) {
                        $pending > 0 => 'sending',
                        $total === 0 || ($sent === 0 && ($failed + $skipped) > 0) => 'failed',
                        $failed > 0 || $skipped > 0 => 'partial_failed',
                        default => 'sent',
                    },
                    'recipient_count' => $total,
                    'sent_count' => $sent,
                    'failed_count' => $failed,
                    'skipped_count' => $skipped,
                    'started_at' => (clone $rows)->min('attempted_at') ?? $announcement->created_at,
                    'finished_at' => $pending > 0 ? null : ((clone $rows)->max('attempted_at') ?? $announcement->sent_at),
                    'created_at' => $announcement->created_at,
                    'updated_at' => $announcement->updated_at,
                ]);

                (clone $rows)->update(['run_id' => $runId]);
            }
        });
    }
};
