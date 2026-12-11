<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every writer of an account's plan records it in the plan history.
 *
 * The month export prices a closed month from `account_commercial_plan_periods`
 * (`AccountCommercialPlanHistory`). A writer that changes an account's plan
 * without recording it leaves history describing a plan the account is no
 * longer on — caught at export time as `plan_history_out_of_step`, but only
 * for the accounts it already broke. This catches the writer instead.
 *
 * It reads source, so it cannot see types: any file under `app/` or
 * `database/seeders/` that names one of the three plan fields as an array key
 * (either quote style) or assigns one as a property must either use the history
 * or be listed here with what it writes instead. A new account writer that
 * copies any of those patterns lands in neither and fails. A writer through a
 * raw `DB::table('starlink_accounts')->update([...])` names the key too.
 */
final class PlanHistoryWriterCensusTest extends TestCase
{
    /** Files that name the keys but never write them onto `starlink_accounts`. */
    private const NOT_ACCOUNT_WRITERS = [
        'app/Modules/Accounts/Models/ProviderBillingInvoiceBatchItem.php' => 'casts of the invoice item snapshot',
        'app/Modules/Accounts/Services/ProviderBilling/Invoicing/InvoiceGenerator.php' => 'writes the invoice item snapshot',
        'app/Modules/Accounts/Services/Plans/FixedPlanReadMapProvisioning.php' => 'writes reviewed read-map rows',
        'app/Modules/Accounts/Services/ProviderSync/ProviderUpgradeReview.php' => 'writes the human review evidence row',
        'app/Modules/StarlinkIntake/Http/Controllers/SenderWorkspaceController.php' => 'validates a request payload',
        'app/Modules/StarlinkIntake/Models/IntakePlanChangeExecution.php' => 'casts of the execution row',
        'app/Modules/StarlinkIntake/Services/ActivationRolloverService.php' => 'copies the frozen choice onto the next activation job',
        'app/Modules/StarlinkIntake/Services/ActivationApprovalService.php' => 'freezes the choice onto the activation job',
        'app/Modules/StarlinkIntake/Services/PlanChange/LegacyManualCommercialSelection.php' => 'returns fields ManualCommercialPlanApplication writes and records',
        'app/Modules/Accounts/Http/Requests/ChangeAccountCommercialPlanRequest.php' => 'validates the edit form\'s plan change',
        'app/Modules/Accounts/Http/Controllers/AccountCommercialPlanController.php' => 'answers with the plan AccountCommercialPlanChange wrote and recorded',
        // The list filter's rule moved here from StarlinkAccountController (2026-11-14).
        'app/Modules/Accounts/Services/AccountListFilters.php' => 'validates the list filter and names the field it reads',
        'app/Modules/Accounts/Database/Seeders/LegacyPlansCatalogSeeder.php' => 'seeds catalogue prices and maps',
        'app/Modules/Accounts/Services/Plans/ConfigurationQuoter.php' => 'writes a frozen quote row',
        'app/Modules/Accounts/Services/Plans/PlanConfigurationService.php' => 'writes block rules and configurations',
        'app/Modules/Accounts/Services/Plans/ConfigurationPriceService.php' => 'writes configuration prices',
        'app/Modules/Accounts/Services/Plans/PlanPricingService.php' => 'writes plan price versions',
        'app/Modules/Accounts/Services/Plans/PlanProviderMappingService.php' => 'writes product mappings',
        'app/Modules/Accounts/Services/Plans/ProviderFixedPlanComparison.php' => 'a read projection',
        'app/Modules/Accounts/Services/ProviderSync/ProviderConvergenceResult.php' => 'a field label map',
        'app/Modules/StarlinkIntake/Services/Commands/PlanChangeCommand.php' => 'builds a request payload',
        'app/Modules/StarlinkIntake/Services/Commands/NewActivationCommand.php' => 'builds a request payload',
        'app/Modules/StarlinkHelper/Services/Operations/OperationsAccountContext.php' => 'a read projection for the panel',
    ];

    /** An array key in either quote style, or a property assignment (not a comparison). */
    private const PATTERN = '/[\'"]commercial_(?:plan_id|plan_price_id|price_quote_id)[\'"]\s*=>|->commercial_(?:plan_id|plan_price_id|price_quote_id)\s*=(?!=)/';

    public function test_every_file_naming_a_plan_price_key_records_history_or_is_known_not_to_write_an_account(): void
    {
        $root = dirname(__DIR__, 3);
        $unrecorded = [];
        $seen = [];
        $files = new \AppendIterator;
        foreach (['/app', '/database/seeders'] as $dir) {
            $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$dir, RecursiveDirectoryIterator::SKIP_DOTS)));
        }
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php' || str_contains($file->getPathname(), '/migrations/')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match(self::PATTERN, $source) !== 1) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $seen[] = $relative;
            if (str_contains($source, 'AccountCommercialPlanHistory') || array_key_exists($relative, self::NOT_ACCOUNT_WRITERS)) {
                continue;
            }
            $unrecorded[] = $relative;
        }

        $this->assertSame([], $unrecorded, 'these files write a plan key without recording plan history');
        // The census must actually be reading the writers it claims to cover.
        $this->assertContains('app/Modules/Accounts/Services/ProviderSync/ProviderFixedPlanBinding.php', $seen);
        $this->assertContains('app/Modules/StarlinkIntake/Services/PlanChange/ManualCommercialPlanApplication.php', $seen);
        foreach (array_keys(self::NOT_ACCOUNT_WRITERS) as $listed) {
            $this->assertContains($listed, $seen, "{$listed} no longer names the keys; drop it from the list");
        }
    }
}
