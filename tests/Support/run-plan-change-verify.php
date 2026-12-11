<?php

declare(strict_types=1);

/**
 * One way a «تغيير الباقة» execution is proved, for the plan-change Data Entry
 * concurrency test.
 *
 * argv: mode argsJson resultFile startAt
 *   report: {user, execution}            the claimant reports `verified`
 *   sync:   {user, account, correlation} a live sync's confirmation, inside its
 *                                        own transaction holding the account,
 *                                        as `ProviderSyncService::run()` makes it
 *   manual-complete: {user, submission}  the owning Operator finishes it
 *   manual-status:   {user, submission}  the web's authorized status writer
 *
 * Boots the app in its own process so the two proofs genuinely race on MySQL.
 * Telegram is the recording fake.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$telegram = new FakeIntakeTelegramClient;
$app->instance(IntakeTelegramClient::class, $telegram);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $service = app(PlanChangeExecutionService::class);
    $user = User::query()->findOrFail((int) $args['user']);
    $status = match ($mode) {
        'report' => $service->report($user, (string) $args['execution'], 'verified', 200, [])->state,
        'sync' => DB::transaction(function () use ($service, $user, $args): string {
            $account = StarlinkAccount::query()->whereKey((int) $args['account'])->lockForUpdate()->firstOrFail();
            $service->confirmFromLiveSync($account, $user, (string) $args['correlation'], 'unlimited',
                'cy-consumer-subscription-mini-mobile-regional-increased-0526', 'SL-271-1', 'SUB-271-1', true);

            return 'synced';
        }),
        'manual-complete' => app(RequestCompletionService::class)->complete(
            IntakeOperator::query()->with('user')->where('user_id', $user->id)->firstOrFail(),
            IntakeSubmission::query()->findOrFail((int) $args['submission']),
        )?->status ?? 'not_completed',
        'manual-status' => app(SubmissionStatusService::class)->change(
            $user,
            IntakeSubmission::query()->findOrFail((int) $args['submission']),
            IntakeSubmission::STATUS_DONE,
            null,
            false,
        )->status,
        default => throw new RuntimeException('invalid_mode'),
    };
    $notices = array_values(array_filter(
        $telegram->renderHistoryFor('-1009001'),
        static fn ($message): bool => $message->threadId === 77,
    ));
    $payload = [
        'ok' => true,
        'status' => $status,
        'data_entry_notices' => array_map(static fn ($message): array => [
            'chat_id' => $message->chatId,
            'topic_id' => $message->threadId,
            'text' => $message->text,
        ], $notices),
    ];
} catch (AuthorizationException) {
    $payload = ['ok' => true, 'status' => 'forbidden', 'data_entry_notices' => []];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
