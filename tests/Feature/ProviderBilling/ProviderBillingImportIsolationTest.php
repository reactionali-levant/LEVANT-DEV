<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A workbook rewrites the estate. It must not reach the money.
 *
 * The bulk-loading path exists to overwrite thousands of account rows from one
 * file, and this ledger records what the company was actually charged. Those two
 * facts have to stay apart: an import that nulled or recreated financial history
 * would be silent, would look like a successful import, and would be discovered
 * a month later by an accountant.
 *
 * The protection is structural rather than a guard — a separate table the
 * importable whitelist cannot name — so these tests assert the structure holds.
 */
final class ProviderBillingImportIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_importable_column_names_the_ledger(): void
    {
        $columns = array_merge(
            AccountRowDiff::IMPORTABLE,
            AccountRowDiff::CLEARED_BY_BLANK,
            AccountRowDiff::READ_NOT_WRITTEN,
        );

        foreach ($columns as $column) {
            $this->assertStringNotContainsString('provider_billing', (string) $column);
            $this->assertStringNotContainsString('amount_usd', (string) $column);
        }
    }

    public function test_the_ledger_lives_on_its_own_table(): void
    {
        // A column on `starlink_accounts` would put supplier cost inside the
        // reach of every writer that touches an account row — which is the whole
        // reason this is a table.
        $accountColumns = Schema::getColumnListing('starlink_accounts');

        foreach (['amount_usd', 'last_paid_amount', 'billing_month_amount', 'provider_billing_month'] as $forbidden) {
            $this->assertNotContains($forbidden, $accountColumns);
        }
    }

    public function test_rewriting_the_account_leaves_the_ledger_untouched(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '700001', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-50000001-50000-51',
        ]);
        $account->forceFill(['billing_account' => 'bg.6'])->save();

        $entry = $this->entry($account->id, 'ACC-DF-50000001-50000-51');

        // Everything an import may legitimately write, at once.
        $account->forceFill([
            'acc_number' => 'ACC-DF-60000002-60000-61',
            'billing_account' => 'bg.9',
            'serial_number' => '4PBA00000001',
            'kit_number' => 'KIT000000001WWC',
            'notes' => 'استيراد جديد',
        ])->save();

        $entry->refresh();
        $this->assertSame('ACC-DF-50000001-50000-51', $entry->acc_snapshot);
        $this->assertSame('bg.6', $entry->billing_account);
        $this->assertSame('52.75', $entry->amount_usd);
        $this->assertSame($account->id, $entry->starlink_account_id);
    }

    /**
     * Deleting an account keeps the money and does not block the deletion.
     *
     * `nullOnDelete` rather than `restrictOnDelete`: a RESTRICT foreign key here
     * would make every account with a payment history undeletable, and
     * `cascadeOnDelete` would erase the record of money the company actually
     * spent. Neither is right; the snapshot is what survives.
     */
    public function test_deleting_the_account_keeps_the_entry_and_its_snapshot(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '700002', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-70000001-70000-71',
        ]);
        $entry = $this->entry($account->id, 'ACC-DF-70000001-70000-71');

        $account->delete();

        $entry->refresh();
        $this->assertNull($entry->starlink_account_id);
        $this->assertSame('ACC-DF-70000001-70000-71', $entry->acc_snapshot);
        $this->assertSame('52.75', $entry->amount_usd);
    }

    private function entry(int $accountId, string $acc): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => $accountId,
            'acc_snapshot' => $acc,
            'billing_account' => 'bg.6',
            'amount_usd' => '52.75',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
