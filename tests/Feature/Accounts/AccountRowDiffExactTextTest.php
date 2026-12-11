<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A text column changes when its text changes.
 *
 * `AccountRowDiff::changes()` is the one answer to "does this row change the
 * account" for Smart Import and the Excel row sync, and it compared with PHP's
 * loose `!=`. Two numeric strings compare as NUMBERS under it, so
 * `'00012345' != '12345'` is false: a correction to رمز الأمين that only
 * changed its leading zeros previewed as unchanged, applied as skipped, and
 * the row sync answered `unchanged` — the Finance identifier stayed wrong with
 * every surface reporting success. The Ameen contract is that `00012345` is
 * not `12345`; the diff disagreed.
 *
 * The price is the one number among the writable columns and keeps comparing
 * as one: `65.00` restated as `65` is the same price, and a row that restates
 * it must not read as a change on every import.
 */
final class AccountRowDiffExactTextTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'المستودع'])->save();
    }

    public function test_text_that_differs_only_as_a_number_would_is_a_change(): void
    {
        $account = $this->account('901', [
            'ameen_code' => '00012345',
            'account_name' => '1000',
            'billing_account' => 'bg.10',
        ]);

        $this->assertSame(['ameen_code' => '00012345'], AccountRowDiff::changes(['ameen_code' => '12345'], $account));
        $this->assertSame(['ameen_code' => '00012345'], AccountRowDiff::changes(['ameen_code' => '0012345'], $account));
        $this->assertSame(['account_name' => '1000'], AccountRowDiff::changes(['account_name' => '1e3'], $account));
    }

    public function test_the_same_value_restated_is_still_no_change(): void
    {
        // The controls. The fix must not turn every restated row into an
        // update: the price as a number, a hierarchy id as an integer against
        // its stored form, and an empty cell against an empty column.
        $account = $this->account('902', [
            'ameen_code' => '00012345',
            'financial_value_amount' => '65.00',
            'notes' => null,
        ]);

        $this->assertSame([], AccountRowDiff::changes([
            'ameen_code' => '00012345',
            'financial_value_amount' => '65',
            'classification_id' => (int) $this->classification->id,
            'notes' => '',
        ], $account));
        $this->assertSame(['financial_value_amount' => '65.00'], AccountRowDiff::changes(['financial_value_amount' => '130'], $account));
    }

    public function test_smart_import_writes_a_leading_zero_correction(): void
    {
        $account = $this->account('903', ['ameen_code' => '00012345']);
        $actor = $this->importer();

        $batch = $this->preview($actor, "رقم الحساب,رمز الأمين\n903,12345\n");
        $this->assertSame(1, $batch->summary['update'], 'the correction previewed as unchanged');

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame(1, $result['accounts']['updated']);
        $this->assertSame('12345', $account->fresh()->ameen_code);
    }

    public function test_the_row_sync_writes_a_leading_zero_correction(): void
    {
        $account = $this->account('904', ['ameen_code' => '12345']);
        $this->withToken($this->importer()->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken);

        $this->postJson('/api/accounts/excel-sync/rows', ['rows' => [
            ['row' => 3, 'account_number' => '904', 'ameen_code' => '0012345'],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('0012345', $account->fresh()->ameen_code);
    }

    // ---- helpers ---------------------------------------------------------------

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            ...$attributes,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function preview(User $actor, string $csv): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'diff-');
        file_put_contents($path, $csv);

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /** An administrator who may import and holds the sensitive key, in this branch. */
    private function importer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
        ])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
