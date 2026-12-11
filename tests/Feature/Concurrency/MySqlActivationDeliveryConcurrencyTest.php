<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeConversionApprovalDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two recovery workers reaching for the same owed Telegram message, on MySQL.
 *
 * The Supervisor's conversion card is claimed under its own row lock before
 * any send. The Operators' «الايميل مستخدم» notice is no longer sent at all
 * (2026-10-17) — an owed one is retired under the same kind of lock, and a
 * retired hold raises the hold's operational alert — so its race is now that
 * two workers retire it once and alert once. SQLite takes turns on one
 * connection and cannot show that the lock — not the order the test happened
 * to run things in — is what keeps one message from going out twice. These
 * run as separate OS processes released together.
 */
final class MySqlActivationDeliveryConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }
        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }
        $this->truncateEverything();
        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    /**
     * Was: two workers retrying one failed notice sent it once. Nothing sends
     * it now; two workers retiring one owed HOLD notice retire it once, and
     * the hold's operational alert is raised once — by the worker that
     * retired it under the lock — never twice.
     */
    public function test_two_workers_retiring_one_owed_hold_notice_alert_once(): void
    {
        $operator = $this->operator('881300');
        $recipient = IntakeBotAdmin::create([
            'telegram_id' => '881400', 'name' => 'Ops', 'is_active' => true, 'can_receive_operational_alerts' => true,
        ]);
        $account = StarlinkAccount::createWithNumber(['account_number' => '770']);
        $account->forceFill(['device_type' => DeviceType::Standard->value, 'service_status' => ServiceStatus::NotYetActivated->value])->saveQuietly();
        $submission = $this->submission('new_activation', IntakeSubmission::APPROVAL_APPROVED);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'classification_id' => $this->classification->id, 'classification_name_snapshot' => $this->classification->name,
            'device_type' => 'standard', 'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => '4PBA05918910', 'customer_name' => 'Race', 'entity' => 'فرع', 'distribution_place' => 'مكان',
            'status' => ActivationStatus::Pending,
        ]);
        $job->forceFill(['hold_code' => IntakeActivationJob::HOLD_EMAIL_USED_KNOWN_SERIAL, 'held_at' => now()])->save();
        $notice = new IntakeActivationOperatorNotice;
        $notice->forceFill([
            'activation_job_id' => $job->id, 'operator_id' => $operator->id,
            'kind' => IntakeActivationOperatorNotice::KIND_KNOWN_SERIAL_HOLD,
            'status' => ActivationDeliveryStatus::Failed->value, 'attempt_count' => 1,
            'last_attempt_at' => now()->subMinutes(10),
        ])->save();

        $statuses = $this->race('notice', $notice->id);

        $this->assertSame(['not_eligible', 'notice_retired'], $statuses);
        $notice->refresh();
        $this->assertSame(IntakeActivationOperatorNotice::STATUS_SUPERSEDED, $notice->status);
        $this->assertSame(1, $notice->attempt_count, 'retiring is not an attempt');
        $alerts = IntakeOperationalAlertDelivery::query()->get();
        $this->assertCount(1, $alerts, 'the hold was alerted twice');
        $this->assertSame([$recipient->id, 'known_serial_hold', 'sent'], [(int) $alerts[0]->bot_admin_id, $alerts[0]->alert_type, $alerts[0]->status]);
    }

    public function test_two_workers_retrying_one_conversion_card_send_it_once(): void
    {
        $converter = $this->operator('881300');
        $supervisor = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'المشرف',
            'telegram_id' => '881200', 'is_active' => true,
        ]);
        $submission = $this->submission('stopped_device_reactivation', IntakeSubmission::APPROVAL_PENDING, revision: 1);
        $conversion = new IntakeSubmissionConversion;
        $conversion->forceFill([
            'submission_id' => $submission->id, 'revision' => 1,
            'from_command' => 'fault', 'to_command' => 'stopped_device_reactivation',
            'from_payload' => ['problem' => 'لا يعمل'], 'previous_approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'new_approval_status' => IntakeSubmission::APPROVAL_PENDING, 'requires_approval' => true,
            'reason' => 'موقوف مؤقتاً', 'converted_by_user_id' => $converter->user_id,
            'converted_by_operator_id' => $converter->id, 'created_at' => now(),
        ])->save();
        $delivery = new IntakeConversionApprovalDelivery;
        $delivery->forceFill([
            'conversion_id' => $conversion->id, 'supervisor_id' => $supervisor->id, 'revision' => 1,
            'status' => ActivationDeliveryStatus::Failed->value, 'attempt_count' => 1,
            'last_attempt_at' => now()->subMinutes(10),
        ])->save();

        $statuses = $this->race('card', $delivery->id);

        $this->assertSame(['not_eligible', 'sent'], $statuses);
        $delivery->refresh();
        $this->assertSame(ActivationDeliveryStatus::Sent->value, $delivery->status);
        $this->assertSame(2, $delivery->attempt_count, 'both workers claimed it');
    }

    // ---- helpers -------------------------------------------------------------

    /** @return list<string> sorted statuses of the two workers */
    private function race(string $mode, int $id): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];
        foreach ([1, 2] as $ignored) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'delivery-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, base_path('tests/Support/run-activation-delivery.php'),
                $mode, (string) $id, $resultFile, (string) $startAt,
            ]));
            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                // The child loads `.env`, which names the developer's own
                // database. These override it so it writes where the test reads.
                ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database')] + getenv(),
            );
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes, $resultFile];
        }

        $statuses = [];
        foreach ($processes as [$process, $pipes, $resultFile]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $raw = (string) file_get_contents($resultFile);
            @unlink($resultFile);
            $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
            $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue((bool) ($result['ok'] ?? false), $raw);
            $statuses[] = (string) $result['status'];
        }
        sort($statuses);

        return $statuses;
    }

    private function operator(string $telegramId): IntakeOperator
    {
        $user = User::factory()->create(['name' => 'Op '.$telegramId, 'telegram_chat_id' => $telegramId]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId, 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);

        return $operator->fresh();
    }

    private function submission(string $command, string $approval, int $revision = 0): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => 'RACE'.random_int(1000, 9999), 'command' => $command,
            'identifier_type' => 'account_number', 'identifier_value' => '770',
            'sender_telegram_id' => '881100', 'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => $approval, 'priority' => 'normal', 'payload' => [],
            'classification_id' => $this->classification->id,
        ]);
        $submission->forceFill(['command_revision' => $revision])->save();

        return $submission->fresh();
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
