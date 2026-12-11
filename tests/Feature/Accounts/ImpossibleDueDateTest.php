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
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\Excel\SyntheticWorkbook;
use Tests\TestCase;

/**
 * A payment due date that is not a calendar day refuses its row.
 *
 * The three readers of تاريح استحقاق الدفع — the Excel row sync, the CSV
 * reader and the workbook reader — each parsed it with `createFromFormat()`,
 * which does not fail on an impossible date: it rolls it over. `2026-02-31`
 * was stored as 3 March and `0000-00-00` as `-0001-11-30`, while the contract
 * says a non-date refuses the row (`invalid_payment_due_date`). Nothing
 * afterwards can tell a rolled-over date from a typed one.
 *
 * The four accepted spellings are unchanged, single digits included, and so
 * is 29 February in a leap year.
 */
final class ImpossibleDueDateTest extends TestCase
{
    use RefreshDatabase;

    /** Every impossible day, in each of the four accepted spellings. */
    private const IMPOSSIBLE = ['2026-02-31', '31/02/2026', '29-02-2025', '2026/13/01', '0000-00-00'];

    /** What is still accepted, and the day it is. */
    private const VALID = [
        '2024-02-29' => '2024-02-29',
        '29-02-2024' => '2024-02-29',
        '5/3/2026' => '2026-03-05',
        '2026/1/9' => '2026-01-09',
    ];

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

    public function test_the_row_sync_refuses_an_impossible_day_and_keeps_the_stored_one(): void
    {
        $account = $this->account('951');
        $this->asWorkbook();

        foreach (self::IMPOSSIBLE as $value) {
            $this->postJson('/api/accounts/excel-sync/rows', ['rows' => [
                ['row' => 3, 'account_number' => '951', 'payment_due_date' => $value],
            ]])->assertOk()
                ->assertJsonPath('results.0.status', 'failed')
                ->assertJsonPath('results.0.reason', 'invalid_payment_due_date');

            $this->assertSame('2026-01-15', $account->fresh()->payment_due_date?->format('Y-m-d'), "{$value} was stored");
        }
    }

    public function test_the_row_sync_still_reads_every_accepted_spelling(): void
    {
        $account = $this->account('952');
        $this->asWorkbook();

        foreach (self::VALID as $value => $day) {
            $status = $this->postJson('/api/accounts/excel-sync/rows', ['rows' => [
                ['row' => 3, 'account_number' => '952', 'payment_due_date' => $value],
            ]])->assertOk()->json('results.0.status');

            // Two spellings of 29 February 2024 follow each other: the second
            // is the same day, so `unchanged` is the right answer for it.
            $this->assertContains($status, ['synced', 'unchanged'], $value);

            $this->assertSame($day, $account->fresh()->payment_due_date?->format('Y-m-d'), $value);
        }
    }

    public function test_a_csv_refuses_an_impossible_day_and_reads_a_real_one(): void
    {
        $rows = [];
        $number = 960;
        foreach (self::IMPOSSIBLE as $value) {
            $rows[] = ($number++).','.$value;
        }
        $rows[] = '970,2024-02-29';

        $batch = $this->previewCsv("رقم الحساب,payment_due_date\n".implode("\n", $rows)."\n");

        $this->assertSame(count(self::IMPOSSIBLE), $batch->summary['blocked_by']['invalid_payment_due_date'] ?? 0);
        $this->assertSame(1, $batch->summary['create'], 'the leap day should still import');
    }

    public function test_a_workbook_refuses_an_impossible_day_typed_as_text(): void
    {
        // Every spelling, both ways, and applied. Counts alone could not tell
        // this reader apart from one that parsed `Y-m-d` with no overflow
        // check: it accepts one impossible day and refuses one real one, and
        // the totals come out the same.
        $rows = [];
        $number = 980;
        foreach (self::IMPOSSIBLE as $value) {
            $rows[] = ['account_number' => (string) $number++, 'payment_due_date' => $value];
        }
        $expected = [];
        $number = 990;
        foreach (self::VALID as $value => $day) {
            $expected[(string) $number] = $day;
            $rows[] = ['account_number' => (string) $number++, 'payment_due_date' => $value];
        }

        $books = new SyntheticWorkbook;
        try {
            $batch = app(SmartImportPreviewService::class)->create(
                $this->importer(),
                new UploadedFile($books->write($rows), 'accounts.xlsx', null, null, true),
                AccountImportBatch::MODE_UPSERT,
            )['batch'];
        } finally {
            $books->cleanUp();
        }

        $this->assertSame(count(self::IMPOSSIBLE), $batch->summary['blocked_by']['invalid_payment_due_date'] ?? 0);
        $this->assertSame(count(self::VALID), $batch->summary['create']);

        app(SmartImportApplyService::class)->apply($this->importer(), $batch->reference);

        $this->assertSame(0, StarlinkAccount::query()->whereBetween('account_number', ['980', '989'])->count(), 'an impossible day was imported');
        foreach ($expected as $accountNumber => $day) {
            $this->assertSame($day, StarlinkAccount::query()->where('account_number', $accountNumber)->first()?->payment_due_date?->format('Y-m-d'), "{$accountNumber} did not keep its day");
        }
    }

    // ---- helpers ---------------------------------------------------------------

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'payment_due_date' => '2026-01-15',
        ])->saveQuietly();

        return $account->fresh();
    }

    private function previewCsv(string $csv): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dates-');
        file_put_contents($path, $csv);

        return app(SmartImportPreviewService::class)->create(
            $this->importer(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private ?User $importer = null;

    private function importer(): User
    {
        if ($this->importer === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
            ])->save();
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
            );
            $this->importer = $user->fresh();
        }

        return $this->importer;
    }

    private function asWorkbook(): void
    {
        $token = $this->importer()->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay());
        $this->withToken($token->plainTextToken);
    }
}
