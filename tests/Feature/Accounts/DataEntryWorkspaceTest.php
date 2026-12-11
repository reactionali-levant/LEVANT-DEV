<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The data-entry workspace, once it lists four kinds of work.
 *
 * It was built around one: an activation finishes and somebody enters the
 * provider's identifiers. Stops, temporary stops and reactivations now leave
 * the same kind of follow-up, and they are listed here rather than on three new
 * pages — an operator should not have to know which of four workspaces a piece
 * of work landed in.
 *
 * The operation travels on the payload as its own field. Stop and temporary
 * stop leave the account at the SAME service status, so a UI that inferred the
 * type from the account — or worse, from display text — could not tell them
 * apart at all.
 */
final class DataEntryWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/accounts/activation-data-entry';

    public function test_every_lifecycle_operation_is_listed_with_its_own_type(): void
    {
        $this->queueOne('device_stop', RequestLifecycleEffect::OPERATION_STOP, '109');
        $this->queueOne('device_temporary_stop', RequestLifecycleEffect::OPERATION_TEMPORARY_STOP, '283');
        $this->queueOne('stopped_device_reactivation', RequestLifecycleEffect::OPERATION_REACTIVATION, '1491');

        $this->loginFresh($this->dataEntryUser());
        $response = $this->getJson(self::URL)->assertOk();

        $operations = array_column($response->json('tasks'), 'operation');
        sort($operations);
        $expected = [
            RequestLifecycleEffect::OPERATION_STOP,
            RequestLifecycleEffect::OPERATION_REACTIVATION,
            RequestLifecycleEffect::OPERATION_TEMPORARY_STOP,
        ];
        sort($expected);
        $this->assertSame($expected, $this->sortedUnique($operations));
    }

    public function test_stop_and_temporary_stop_are_distinguishable_on_the_payload(): void
    {
        /*
         * The property the whole `operation` column exists for. Both rows carry
         * the same resulting service status, so nothing else on the payload
         * could tell an operator which request produced which.
         */
        $this->queueOne('device_stop', RequestLifecycleEffect::OPERATION_STOP, '109');
        $this->queueOne('device_temporary_stop', RequestLifecycleEffect::OPERATION_TEMPORARY_STOP, '283');

        $this->loginFresh($this->dataEntryUser());
        $tasks = $this->getJson(self::URL)->assertOk()->json('tasks');

        $byNumber = collect($tasks)->keyBy(fn (array $t) => $t['account']['number']);
        $this->assertSame(RequestLifecycleEffect::OPERATION_STOP, $byNumber['109']['operation']);
        $this->assertSame(RequestLifecycleEffect::OPERATION_TEMPORARY_STOP, $byNumber['283']['operation']);
        $this->assertSame($byNumber['109']['account']['service_status'], $byNumber['283']['account']['service_status']);
    }

    public function test_an_activation_task_is_still_listed_and_labelled(): void
    {
        // The existing queue keeps working, and rows written before the
        // operation column existed default to new_activation.
        $account = $this->account('700');
        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'activation_job_id' => null,
            'submission_id' => null,
            'starlink_account_id' => $account->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();

        $this->loginFresh($this->dataEntryUser());
        $tasks = $this->getJson(self::URL)->assertOk()->json('tasks');

        $this->assertSame(
            ActivationDataEntryTask::OPERATION_NEW_ACTIVATION,
            collect($tasks)->firstWhere('id', $task->id)['operation'],
        );
    }

    public function test_the_payload_carries_what_data_entry_has_to_reproduce(): void
    {
        $this->queueOne('device_stop', RequestLifecycleEffect::OPERATION_STOP, '109');

        $this->loginFresh($this->dataEntryUser());
        $task = $this->getJson(self::URL)->assertOk()->json('tasks.0');

        $this->assertSame('109', $task['account']['number']);
        $this->assertSame(ServiceStatus::Suspended->value, $task['account']['service_status']);
        $this->assertArrayHasKey('operation', $task);
        // The request it came from, so the operator can look it up.
        $this->assertNotSame('', (string) $task['reference']);
    }

    public function test_the_workspace_is_still_behind_its_explicit_permission(): void
    {
        // Unchanged by this workstream, and worth pinning while the page's
        // scope widens: more kinds of work on one page must not mean more
        // people seeing it.
        $this->queueOne('device_stop', RequestLifecycleEffect::OPERATION_STOP, '109');

        $this->loginFresh(User::factory()->create(['role' => User::ROLE_EMPLOYEE]));
        $this->getJson(self::URL)->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    // ---- helpers -----------------------------------------------------------

    /** @param list<string> $values @return list<string> */
    private function sortedUnique(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return $unique;
    }

    private function queueOne(string $command, string $operation, string $number): void
    {
        $account = $this->account($number);
        $account->forceFill(['service_status' => ServiceStatus::Suspended->value])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQWS'.random_int(1000, 9999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => $number,
            'sender_telegram_id' => '500',
            'status' => IntakeSubmission::STATUS_DONE,
        ]);

        app(ActivationDataEntryQueue::class)->enqueueForSubmission($submission->fresh(), $account, $operation);
    }

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => DeviceType::Standard->value])->saveQuietly();

        return $account->fresh();
    }

    /**
     * Somebody who may actually open this page.
     *
     * The permission is EXPLICIT_ONLY — no role confers it, not even admin —
     * so it is granted by name, and the session is 2FA-verified because the
     * route requires it.
     */
    private function dataEntryUser(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /** A session that passes auth + verified 2FA, as the route requires. */
    private function loginFresh(User $user): void
    {
        app('auth')->forgetGuards();
        $fresh = User::query()->findOrFail($user->getKey());

        $svc = app(TwoFactorService::class);
        if (! $svc->isEnrolled($fresh)) {
            $payload = $svc->beginSetup($fresh);
            $svc->confirmSetup($fresh, $this->totpCodeFor($payload['secret']));
            $fresh->refresh();
        }

        $this->actingAs($fresh);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
