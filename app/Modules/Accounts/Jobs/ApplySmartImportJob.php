<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportRowLimitExceeded;
use App\Platform\Audit\AuditLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies a confirmed import outside the request.
 *
 * ## Why this exists at all
 *
 * Five thousand rows is roughly twenty thousand writes. Measured, that is 40 s
 * and far outside any request budget — and the failure mode is the worst one
 * available: a request killed mid-apply leaves a batch holding a claim nobody
 * releases, with no record of how far it got. The apply service was already
 * built for this (short transactions, a chunk checkpoint, a per-row savepoint);
 * what it lacked was somewhere to run.
 *
 * ## What it does not do
 *
 * It re-decides nothing. Every guard — the actor, their scope, the mode, the
 * file's hash, the concurrency budget — is inside `apply()` and runs here, in
 * the worker, against the database as it is now. The controller's own check
 * before dispatch is a courtesy so an operator gets a refusal immediately
 * instead of finding it in a status poll; it is not the decision.
 *
 * ## One attempt
 *
 * A retry would race the claim of the run it is retrying, and the service has a
 * better answer already: a run that dies leaves `last_completed_chunk` behind,
 * and pressing apply again resumes from there once the processing claim ages
 * out. So a failure is recorded on the batch, where the operator can see it,
 * rather than replayed blind.
 */
final class ApplySmartImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /** Generous, because the work is bounded by the row limit rather than by this. */
    public int $timeout = 1800;

    public function __construct(
        private readonly int $actorId,
        private readonly string $reference,
    ) {}

    public function handle(SmartImportApplyService $applies, AuditLogger $audit): void
    {
        $actor = User::query()->find($this->actorId);
        if ($actor === null) {
            // The operator was deleted between confirming and this running. There
            // is nobody whose authority the write would be made under.
            $this->record('import_actor_missing');

            return;
        }

        try {
            $applies->apply($actor, $this->reference);
        } catch (Throwable $e) {
            /*
             * Recorded, not rethrown.
             *
             * With one attempt there is nothing for a rethrow to trigger, and
             * under a synchronous queue it would surface as a 500 on the very
             * request that was told the work had been accepted. The batch is
             * where an operator looks, so the batch is where the failure goes.
             *
             * The code, never the message: a parse failure quotes the data that
             * caused it, and that data is exactly what must not reach a column
             * an operator reads or an audit row.
             */
            $this->record(
                $e->getMessage(),
                $e instanceof SmartImportRowLimitExceeded ? $e->context() : null,
            );

            $audit->error('accounts', 'smart_import.failed', $actor, [
                'batch_reference' => $this->reference,
                'failure_code' => $e->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->record($e->getMessage());
    }

    /**
     * Leave the batch in a state the operator can act on.
     *
     * `last_completed_chunk` is deliberately untouched: the chunks it counts are
     * committed, and pressing apply again resumes after them rather than
     * rewriting them.
     *
     * `$context` carries the numbers a code alone cannot: "too many rows" is
     * not actionable without how many rows and what the limit is. It reached
     * the operator in the response while apply was synchronous, and moving the
     * work to a worker quietly dropped it — the failure code is all a status
     * poll can see, so the numbers have to be on the batch.
     *
     * @param  array<string,mixed>|null  $context  integers derived from the file
     *                                             and from config, never an
     *                                             imported value
     */
    private function record(string $code, ?array $context = null): void
    {
        DB::transaction(function () use ($code, $context): void {
            $batch = AccountImportBatch::query()
                ->where('reference', $this->reference)
                ->lockForUpdate()
                ->first();

            if ($batch === null || in_array($batch->status, ['completed', 'partial'], true)) {
                return;
            }

            $batch->forceFill([
                'status' => 'failed',
                'failure_code' => mb_substr($code, 0, 64),
                'processing_claim_id' => null,
            ] + ($context === null ? [] : ['result_summary' => ['failure' => $context]]))->save();
        });
    }
}
