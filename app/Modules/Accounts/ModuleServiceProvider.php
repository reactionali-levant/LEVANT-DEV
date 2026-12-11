<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Modules\Accounts\Console\CleanupAccountImportsCommand;
use App\Modules\Accounts\Console\CleanupSmartImportStorageCommand;
use App\Modules\Accounts\Console\Commands\AssignProviderBillingCapturerCommand;
use App\Modules\Accounts\Console\Commands\AuditIntakePartyMergeCommand;
use App\Modules\Accounts\Console\Commands\BackfillBillingAccountsCommand;
use App\Modules\Accounts\Console\Commands\BackfillDistributionPlacePublicCodesCommand;
use App\Modules\Accounts\Console\Commands\BackfillEntityPublicCodesCommand;
use App\Modules\Accounts\Console\Commands\BackfillLegacyCommercialPlansCommand;
use App\Modules\Accounts\Console\Commands\BillingCapacityCommand;
use App\Modules\Accounts\Console\Commands\CleanResetCommand;
use App\Modules\Accounts\Console\Commands\FixedPlanBindingHoldsCommand;
use App\Modules\Accounts\Console\Commands\FixedPlanBindingReportCommand;
use App\Modules\Accounts\Console\Commands\IdentifierCensusCommand;
use App\Modules\Accounts\Console\Commands\InventoryDriftCommand;
use App\Modules\Accounts\Console\Commands\InventoryExportCommand;
use App\Modules\Accounts\Console\Commands\IssueExcelSyncTokenCommand;
use App\Modules\Accounts\Console\Commands\MarkProviderServiceSchedulesDueCommand;
use App\Modules\Accounts\Console\Commands\ProviderPlanMismatchesCommand;
use App\Modules\Accounts\Console\Commands\ProvisionFixedPlanReadMapsCommand;
use App\Modules\Accounts\Console\Commands\PurgeOperationalDataCommand;
use App\Modules\Accounts\Console\Commands\RefreshCurrentDueDatesCommand;
use App\Modules\Accounts\Console\Commands\ReportDistributionPlacePublicCodesCommand;
use App\Modules\Accounts\Console\Commands\VerifyActivationInventoryCommand;
use App\Modules\Accounts\Console\Commands\VerifyDistributionPlacePublicCodesCommand;
use App\Modules\Accounts\Console\Commands\VerifyEntityPublicCodesCommand;
use App\Modules\Accounts\Console\Commands\VerifyIntakeConsolidationCommand;
use App\Modules\Accounts\Console\ExportProviderBillingRepairManifestCommand;
use App\Modules\Accounts\Console\RepairProviderBillingHistoryCommand;
use App\Modules\Accounts\Console\RepairSeptember2026ProviderBillingCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/accounts.php', 'accounts');
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([
            AssignProviderBillingCapturerCommand::class,
            MarkProviderServiceSchedulesDueCommand::class,

            /*
             * The one-off historical attribution repair.
             *
             * Two commands and a file between them, because LEVANT never
             * authenticates to Starlink and the browser never posts a provider
             * cookie to LEVANT. Neither adds an HTTP endpoint: one that could
             * rewrite committed financial attribution would be permanent attack
             * surface for a job that runs once.
             */
            ExportProviderBillingRepairManifestCommand::class,
            RepairProviderBillingHistoryCommand::class,
            RepairSeptember2026ProviderBillingCommand::class,
            CleanupAccountImportsCommand::class,
            PurgeOperationalDataCommand::class,
            CleanupSmartImportStorageCommand::class,
            AuditIntakePartyMergeCommand::class,
            VerifyActivationInventoryCommand::class,
            VerifyIntakeConsolidationCommand::class,
            ReportDistributionPlacePublicCodesCommand::class,
            BackfillDistributionPlacePublicCodesCommand::class,
            // The Entity counterparts. The migration that added
            // `entities.public_code` shipped without them, which left the
            // backfill runnable only from a REPL.
            BackfillEntityPublicCodesCommand::class,
            BackfillLegacyCommercialPlansCommand::class,
            ProvisionFixedPlanReadMapsCommand::class,
            FixedPlanBindingReportCommand::class,
            FixedPlanBindingHoldsCommand::class,
            VerifyEntityPublicCodesCommand::class,
            VerifyDistributionPlacePublicCodesCommand::class,

            // The workbook integration: the credential it holds, and the
            // read-only census that must be run against production before the
            // secondary-identifier unique indexes are applied.
            IssueExcelSyncTokenCommand::class,
            CleanResetCommand::class,
            IdentifierCensusCommand::class,

            // The read-only gate on billing allocation: it has to be run
            // against production, and its output compared with the extension's
            // hand-maintained deny-list, before the allocator is wired to
            // anything.
            BillingCapacityCommand::class,

            // The reconciliation that has to run — dry-run first, then
            // --apply — before those capacity numbers describe reality.
            BackfillBillingAccountsCommand::class,

            // Daily calendar maintenance: every billing day projected into
            // the current month (scheduled below).
            RefreshCurrentDueDatesCommand::class,

            // Read-only: accounts whose Starlink plan or Priority blocks
            // differ from LEVANT, for the owner's manual reconciliation.
            ProviderPlanMismatchesCommand::class,

            // Read-only: the inventory snapshot taken at a batch's start and
            // end, and which scanned accounts changed after their scan.
            InventoryExportCommand::class,
            InventoryDriftCommand::class,
        ]);
        $this->app->booted(function (): void {
            $schedule = $this->app->make(Schedule::class);
            // `accounts:cleanup-inventory-imports` was here until the inventory
            // importer was retired. Its command class went and this line stayed,
            // so the schedule named something that no longer exists — and it
            // would have failed hourly the moment the scheduler was installed.
            //
            // Nothing caught it because the scheduler is not installed on the
            // server: one gap hiding another. ScheduledCommandsExistTest is the
            // guard now.
            $schedule->command('accounts:cleanup-imports')->hourly()->withoutOverlapping();
            // payment_due_date follows the calendar month even for accounts
            // nobody opens; daily, so a missed night repairs itself.
            RefreshCurrentDueDatesCommand::schedule($schedule);
            MarkProviderServiceSchedulesDueCommand::schedule($schedule);
        });
    }
}
