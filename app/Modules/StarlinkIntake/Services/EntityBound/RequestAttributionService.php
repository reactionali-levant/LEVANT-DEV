<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Naming the platform user behind a historical request.
 *
 * Every request filed before Phase 6 records a chat, not a person. `طلباتي`
 * needs the person, so the two have to be joined — and the join has to be one
 * an operator would defend afterwards.
 *
 * ## The only accepted evidence
 *
 * `intake_submissions.sender_telegram_id` → `intake_senders.telegram_id`
 * (exact, and that column is unique) → `intake_senders.user_id`.
 *
 * That is a chat id matching a chat id. Nothing here looks at
 * `sender_label`, `sender_username`, `holder_name`, `customer_party` or the
 * request contents. A label is chosen by its owner; a customer name belongs to
 * a third party; neither is evidence of who filed anything. A row that cannot
 * be resolved this way stays null and is reported — an unattributed request is
 * a smaller problem than a misattributed one, because only one of them is
 * visible.
 *
 * Nothing about a request's state is touched: not its status, its owner, its
 * approval, its timestamps or its contents.
 */
final readonly class RequestAttributionService
{
    public const UNRESOLVED_NO_SENDER_ROW = 'no_matching_sender_record';

    public const UNRESOLVED_SENDER_UNLINKED = 'sender_record_not_linked_to_user';

    public const UNRESOLVED_USER_MISSING = 'linked_user_missing';

    public function __construct(private AuditLogger $audit) {}

    /**
     * What the estate looks like, in counts and ids.
     *
     * @return array{
     *   total:int, attributed:int, resolvable:int,
     *   unresolved:list<array{submission_id:int,reason:string}>,
     *   migration_pending:bool
     * }
     */
    public function report(): array
    {
        if (! Schema::hasColumn('intake_submissions', 'created_by_user_id')) {
            return [
                'total' => IntakeSubmission::query()->count(),
                'attributed' => 0,
                'resolvable' => 0,
                'unresolved' => [],
                'migration_pending' => true,
            ];
        }

        $total = IntakeSubmission::query()->count();
        $attributed = IntakeSubmission::query()->whereNotNull('created_by_user_id')->count();

        $resolvable = 0;
        $unresolved = [];

        foreach ($this->candidates() as $row) {
            $reason = $this->reasonFor((string) $row->sender_telegram_id);
            if ($reason === null) {
                $resolvable++;

                continue;
            }
            $unresolved[] = ['submission_id' => (int) $row->id, 'reason' => $reason];
        }

        return [
            'total' => $total,
            'attributed' => $attributed,
            'resolvable' => $resolvable,
            'unresolved' => $unresolved,
            'migration_pending' => false,
        ];
    }

    /**
     * Fills in what can be filled in.
     *
     * Dry-run unless `$apply`. Idempotent: only rows whose attribution is null
     * are considered, so a second run changes nothing and an existing
     * attribution is never overwritten.
     *
     * @return array{applied:bool,candidates:int,attributed:int,unresolved:int,migration_pending:bool}
     */
    public function backfill(bool $apply, ?User $actor = null): array
    {
        $report = $this->report();
        if ($report['migration_pending']) {
            return [
                'applied' => false, 'candidates' => 0, 'attributed' => 0,
                'unresolved' => 0, 'migration_pending' => true,
            ];
        }

        $candidates = $report['resolvable'] + count($report['unresolved']);

        if (! $apply) {
            return [
                'applied' => false,
                'candidates' => $candidates,
                'attributed' => 0,
                'unresolved' => count($report['unresolved']),
                'migration_pending' => false,
            ];
        }

        $attributed = 0;
        foreach ($this->candidates() as $row) {
            $userId = $this->resolveUserId((string) $row->sender_telegram_id);
            if ($userId === null) {
                continue;
            }

            // Guarded by `whereNull` so a concurrent run, or a request filed
            // while this one is walking the list, is never overwritten.
            $attributed += DB::table('intake_submissions')
                ->where('id', $row->id)
                ->whereNull('created_by_user_id')
                ->update(['created_by_user_id' => $userId]);
        }

        if ($attributed > 0) {
            // One row for the run. Counts only — a submission id list here
            // would be thousands of integers describing a mechanical fill.
            $this->audit->success('starlink-intake', 'intake.request_attribution.backfilled', $actor, [
                'attributed' => $attributed,
                'unresolved' => count($report['unresolved']),
            ]);
        }

        $after = $this->report();

        return [
            'applied' => true,
            'candidates' => $candidates,
            'attributed' => $attributed,
            'unresolved' => count($after['unresolved']),
            'migration_pending' => false,
        ];
    }

    /** Submissions with no attribution yet. @return \Illuminate\Support\Collection<int,object> */
    private function candidates(): Collection
    {
        return DB::table('intake_submissions')
            ->whereNull('created_by_user_id')
            ->orderBy('id')
            ->get(['id', 'sender_telegram_id']);
    }

    /** Why this chat id cannot be attributed, or null when it can. */
    private function reasonFor(string $chatId): ?string
    {
        if ($chatId === '') {
            return self::UNRESOLVED_NO_SENDER_ROW;
        }

        $sender = DB::table('intake_senders')->where('telegram_id', $chatId)->first(['user_id']);
        if ($sender === null) {
            return self::UNRESOLVED_NO_SENDER_ROW;
        }
        if ($sender->user_id === null) {
            return self::UNRESOLVED_SENDER_UNLINKED;
        }
        if (! DB::table('users')->where('id', $sender->user_id)->exists()) {
            return self::UNRESOLVED_USER_MISSING;
        }

        return null;
    }

    private function resolveUserId(string $chatId): ?int
    {
        return $this->reasonFor($chatId) === null
            ? (int) DB::table('intake_senders')->where('telegram_id', $chatId)->value('user_id')
            : null;
    }
}
