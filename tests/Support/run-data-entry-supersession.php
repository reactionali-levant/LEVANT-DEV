<?php

declare(strict_types=1);

/**
 * One side of the data-entry supersession race.
 *
 * argv: mode argsJson resultFile startAt
 *   sync:     {user, payload}  a live Provider Sync of the payload
 *   complete: {user, task}     «مكتمل» by hand on the web's service
 *
 * Its own process so the two genuinely race on MySQL. The sync's access is an
 * allow-all stand-in — who may sync is not what this race is about — and
 * Telegram is the recording fake.
 */

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncAccess;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Telegram\FakeIntakeTelegramClient;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $mode, $json, $resultFile, $startAt] = $argv;
$args = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

$app->singleton(IntakeTelegramClient::class, static fn (): IntakeTelegramClient => new FakeIntakeTelegramClient);
$app->instance(ProviderSyncAccess::class, new class implements ProviderSyncAccess
{
    public function mayOperate(User $actor): bool
    {
        return true;
    }

    public function mayOperateAccount(User $actor, StarlinkAccount $account): bool
    {
        return true;
    }

    public function mayIdentify(User $actor, int $accountId): bool
    {
        return true;
    }
});

$wait = ((float) $startAt) - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $user = User::query()->findOrFail((int) $args['user']);
    $status = match ($mode) {
        'sync' => 'sync:'.app(ProviderSyncService::class)->sync($user, ProviderSnapshot::fromValidated($args['payload']), ProviderSyncMode::LIVE)->task,
        'complete' => (static function () use ($user, $args): string {
            $result = app(ActivationDataEntryService::class)->complete($user, (int) $args['task']);

            return 'complete:'.($result['error'] ?? $result['status']);
        })(),
        default => throw new RuntimeException('invalid_mode'),
    };
    $payload = ['ok' => true, 'status' => $status];
} catch (Throwable $e) {
    $payload = ['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($resultFile, json_encode($payload, JSON_THROW_ON_ERROR));
