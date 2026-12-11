<?php

declare(strict_types=1);

/**
 * One supplier-task action, for the supplier task concurrency test.
 *
 * argv: mode argsJson resultFile startAt
 *   create:  {user, account, type}  an Operator asks (the service, as both surfaces call it)
 *   resolve: {token, chat}          a supplier's «✅»
 *   note:    {chat, text}           a supplier's «❌» reason, typed into their open prompt
 *   confirm: {chat, data}           the Operator's «✅ إرسال إلى المورد» (`os:y:…`) on the bot
 *   withdraw: {user, task}          an Operator's «سحب الطلب» (the task's public id)
 *
 * Boots the app in its own process so two workers genuinely race on MySQL.
 * Telegram is the recording fake.
 */

use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\SupplierTaskRefused;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskCopy;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$telegram = new FakeIntakeTelegramClient;
$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => $telegram);

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $service = app(SupplierTaskService::class);
    $status = match ($mode) {
        'create' => (static function () use ($service, $args): string {
            try {
                $service->create(User::query()->findOrFail((int) $args['user']), (int) $args['account'], (string) $args['type'], null, SupplierTaskService::CHANNEL_WEB);

                return 'created';
            } catch (SupplierTaskRefused $refused) {
                return $refused->codeName;
            }
        })(),
        'resolve' => $service->resolve((string) $args['token'], (string) $args['chat']),
        'note' => $service->receiveNote((string) $args['chat'], (string) $args['text']) === app(SupplierTaskCopy::class)->noteSaved() ? 'noted' : 'note_refused',
        'confirm' => (static function () use ($args, $telegram): string {
            $operator = IntakeOperator::query()->with('user')->where('telegram_id', (string) $args['chat'])->firstOrFail();
            app(SupplierTaskOperatorFlow::class)->handleCallback($operator, (string) $args['chat'], 'cb'.getmypid(), (string) $args['data'], 555);
            $ack = (string) ($telegram->lastCallbackAcknowledgement()['text'] ?? '');

            return match (true) {
                $ack === '📨' => 'sent',
                $ack === app(SupplierTaskCopy::class)->flowStale() => 'stale',
                default => 'other:'.$ack,
            };
        })(),
        'withdraw' => (static function () use ($service, $args): string {
            try {
                $service->withdraw(User::query()->findOrFail((int) $args['user']), (string) $args['task'], SupplierTaskService::CHANNEL_WEB);

                return 'withdrawn';
            } catch (SupplierTaskRefused $refused) {
                return $refused->codeName;
            }
        })(),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
