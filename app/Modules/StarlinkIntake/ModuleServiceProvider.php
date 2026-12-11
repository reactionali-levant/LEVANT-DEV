<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake;

use App\Modules\StarlinkIntake\Console\Commands\BackfillPlatformIdentitiesCommand;
use App\Modules\StarlinkIntake\Console\Commands\BackfillRequestAttributionCommand;
use App\Modules\StarlinkIntake\Console\Commands\CheckActivationIntegrityCommand;
use App\Modules\StarlinkIntake\Console\Commands\CheckActivationRolloutCommand;
use App\Modules\StarlinkIntake\Console\Commands\DiagnoseAccountRequestCommand;
use App\Modules\StarlinkIntake\Console\Commands\DiagnoseActivationWorkflowCommand;
use App\Modules\StarlinkIntake\Console\Commands\DiagnosePlanChangeCommand;
use App\Modules\StarlinkIntake\Console\Commands\HermesOperatorCommand;
use App\Modules\StarlinkIntake\Console\Commands\ImportBotSendersCommand;
use App\Modules\StarlinkIntake\Console\Commands\ListPendingPlanChangeExecutionsCommand;
use App\Modules\StarlinkIntake\Console\Commands\PruneIntakeConversationsCommand;
use App\Modules\StarlinkIntake\Console\Commands\RecoverActivationsCommand;
use App\Modules\StarlinkIntake\Console\Commands\RecoverConversionApprovalsCommand;
use App\Modules\StarlinkIntake\Console\Commands\RecoverReactivationPaymentsCommand;
use App\Modules\StarlinkIntake\Console\Commands\RecoverSupplierHandoffsCommand;
use App\Modules\StarlinkIntake\Console\Commands\RecoverSupplierTasksCommand;
use App\Modules\StarlinkIntake\Console\Commands\RepairSupervisorRecordsCommand;
use App\Modules\StarlinkIntake\Console\Commands\ReportPlatformIdentitiesCommand;
use App\Modules\StarlinkIntake\Console\Commands\ReportRelayDestinationsCommand;
use App\Modules\StarlinkIntake\Console\Commands\ReportRequestAttributionCommand;
use App\Modules\StarlinkIntake\Console\Commands\ReviewSuspensionStopsCommand;
use App\Modules\StarlinkIntake\Console\Commands\SendStopDueRemindersCommand;
use App\Modules\StarlinkIntake\Console\Commands\SetIntakeCommandsCommand;
use App\Modules\StarlinkIntake\Console\Commands\VerifyEntityBoundReadinessCommand;
use App\Modules\StarlinkIntake\Console\Commands\VerifyIntakeIdentitiesCommand;
use App\Modules\StarlinkIntake\Console\Commands\VerifyPlatformIdentitiesCommand;
use App\Modules\StarlinkIntake\Console\Commands\VerifySupervisorAttributionCommand;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Module-local service provider. Owns the starlink_intake.* config and the
 * module's DI bindings / console commands. Routes and migrations are loaded
 * by the Platform's ModuleRegistry via the Manifest.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/starlink_intake.php', 'starlink_intake');

        // IntakeValidator takes a plain config array, so it is not
        // auto-resolvable — bind it explicitly. Everything that depends on it
        // (NewActivationCommand, the bot service) resolves through the container.
        $this->app->singleton(IntakeValidator::class, fn ($app) => new IntakeValidator(
            (array) $app['config']->get('starlink_intake.validation', []),
        ));

        // Thread-aware Telegram client for this bot's own token.
        $this->app->singleton(IntakeTelegramClient::class, fn ($app) => new IntakeTelegramClient(
            $app->make(HttpFactory::class),
            (array) $app['config']->get('starlink_intake', []),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                BackfillPlatformIdentitiesCommand::class,
                BackfillRequestAttributionCommand::class,
                CheckActivationIntegrityCommand::class,
                CheckActivationRolloutCommand::class,
                DiagnoseAccountRequestCommand::class,
                ImportBotSendersCommand::class,
                DiagnoseActivationWorkflowCommand::class,
                DiagnosePlanChangeCommand::class,
                ListPendingPlanChangeExecutionsCommand::class,
                PruneIntakeConversationsCommand::class,
                RecoverActivationsCommand::class,
                RecoverConversionApprovalsCommand::class,
                RecoverReactivationPaymentsCommand::class,
                RecoverSupplierHandoffsCommand::class,
                RecoverSupplierTasksCommand::class,
                RepairSupervisorRecordsCommand::class,
                ReportPlatformIdentitiesCommand::class,
                ReportRelayDestinationsCommand::class,
                ReportRequestAttributionCommand::class,
                ReviewSuspensionStopsCommand::class,
                SendStopDueRemindersCommand::class,
                SetIntakeCommandsCommand::class,
                VerifyEntityBoundReadinessCommand::class,
                VerifyIntakeIdentitiesCommand::class,
                HermesOperatorCommand::class,
                VerifyPlatformIdentitiesCommand::class,
                VerifySupervisorAttributionCommand::class,
            ]);

            $this->app->booted(function (): void {
                /** @var Schedule $schedule */
                $schedule = $this->app->make(Schedule::class);
                $schedule->command('intake:prune-conversations')->hourly();
                $recovery = $schedule->command('intake:activation-recover --limit=100')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(10);
                // Conversion approval cards retry on their own schedule: the
                // activation recovery is a no-op while that workflow is off.
                $conversionCards = $schedule->command('intake:conversion-approvals-recover --limit=100')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(10);
                // Supplier handoff messages, on their own schedule for the same
                // reason: a handoff does not depend on the activation flag.
                $handoffs = $schedule->command('intake:supplier-handoffs-recover --limit=100')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(10);
                // Supplier task messages: no flag either.
                $supplierTasks = $schedule->command('intake:supplier-tasks-recover --limit=100')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(10);
                // Reactivation payment messages: a follow-up depends on no flag either.
                $reactivationPayments = $schedule->command('intake:reactivation-payments-recover --limit=100')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(10);
                // Near-due stop warnings: hourly, the six hours kept per reminder.
                SendStopDueRemindersCommand::schedule($schedule);
                if (in_array((string) config('cache.default'), ['redis', 'memcached', 'database', 'dynamodb'], true)) {
                    $recovery->onOneServer();
                    $conversionCards->onOneServer();
                    $handoffs->onOneServer();
                    $supplierTasks->onOneServer();
                    $reactivationPayments->onOneServer();
                }
            });
        }
    }
}
