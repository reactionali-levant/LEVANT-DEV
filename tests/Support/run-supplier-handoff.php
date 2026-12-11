<?php

declare(strict_types=1);

/**
 * One supplier-handoff action, for the handoff concurrency test.
 *
 * argv: mode argsJson resultFile startAt
 *   create:   {user, operator, submission}
 *   resolve:  {token, chat}
 *   note:     {chat, text}  a supplier's «❌» note, typed into their open prompt
 *   withdraw: {user, operator, submission, handoff}
 *   withdraw_then_complete: {user, operator, submission, handoff}
 *             the Operator ends the handoff and finishes the request `not_done`
 *   convert:  {operator, submission}  an Operator's «تحويل الطلب» to a fault
 *   retry:    {delivery}   the recovery's retry of one delivery row
 *
 * Boots the app in its own process so two workers genuinely race on MySQL.
 * Telegram is the recording fake: a worker must never reach a real bot, and
 * must not decide the race on network timing instead of on the row locks.
 */

use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\SupplierHandoffRefused;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffCopy;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffDeliveryService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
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
    $service = app(SupplierHandoffService::class);
    $refusable = static function (callable $work, string $done): string {
        try {
            $work();

            return $done;
        } catch (SupplierHandoffRefused $refused) {
            return $refused->codeName.':'.$refused->reason;
        }
    };
    $user = static fn (): User => User::query()->findOrFail((int) $args['user']);
    $operator = static fn (): IntakeOperator => IntakeOperator::query()->findOrFail((int) $args['operator']);
    $status = match ($mode) {
        'create' => $refusable(fn () => $service->create($user(), $operator(), (int) $args['submission'], 'payment_due', null, 0), 'created'),
        'withdraw' => $refusable(fn () => $service->withdraw($user(), $operator(), (int) $args['submission'], (int) $args['handoff'], 0), 'withdrawn'),
        'resolve' => $service->resolve((string) $args['token'], (string) $args['chat']),
        'note' => $service->receiveNote((string) $args['chat'], (string) $args['text']) === app(SupplierHandoffCopy::class)->noteSaved() ? 'noted' : 'note_refused',
        'withdraw_then_complete' => $refusable(function () use ($service, $user, $operator, $args): void {
            $service->withdraw($user(), $operator(), (int) $args['submission'], (int) $args['handoff'], 0);
            $completed = app(RequestCompletionService::class)->complete($operator(), IntakeSubmission::query()->findOrFail((int) $args['submission']), 'not_done');
            if ($completed === null) {
                throw new SupplierHandoffRefused('state_conflict', 'not_completed');
            }
        }, 'withdrawn_and_completed'),
        'convert' => app(RequestConversionService::class)->convert($operator(), (int) $args['submission'], 0, 'fault', 'العميل يبلغ عن عطل')->refusal ?? 'converted',
        'retry' => app(SupplierHandoffDeliveryService::class)->retry((int) $args['delivery']),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
