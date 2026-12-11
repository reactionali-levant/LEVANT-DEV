<?php

declare(strict_types=1);

/**
 * One reactivation-payment action, for the follow-up concurrency test.
 *
 * argv: mode (consider-event|consider-sync|complete) argsJson resultFile startAt
 *   consider-event: {event}                                 the Extension's read-back path
 *   consider-sync:  {account, actor, correlation, operation} a live sync's path, inside its
 *                                                            own transaction holding the
 *                                                            account lock, as the sync does
 *   complete:       {token, chat}                           the supplier's «تم الدفع»
 *
 * Boots the app in its own process so two workers genuinely race on MySQL.
 * Telegram is the recording fake: a worker must never reach a real bot, and
 * must not decide the race on network timing instead of on the locks and the
 * unique index.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentFollowUpService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $service = app(ReactivationPaymentFollowUpService::class);
    $status = match ($mode) {
        'consider-event' => $service->considerRecordedReactivation(StarlinkOperationEvent::query()->findOrFail((int) $args['event'])) === null ? 'none' : 'created',
        'consider-sync' => DB::transaction(static function () use ($service, $args): string {
            $account = StarlinkAccount::query()->lockForUpdate()->findOrFail((int) $args['account']);
            $service->considerLiveSync($account, true, (string) $args['correlation'], User::query()->findOrFail((int) $args['actor']), (string) $args['operation'], []);

            return 'considered';
        }),
        'complete' => $service->complete((string) $args['token'], (string) $args['chat']),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
