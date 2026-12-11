<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportArtifact;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Excel\SyntheticWorkbook;
use Tests\TestCase;

/**
 * Import authority is not sensitive-field authority.
 *
 * `financial_status`, the price, `billing_account` and `ameen_code` need
 * `starlink-accounts.sensitive-fields.view` to read OR write
 * (`StarlinkAccount::SENSITIVE_FIELDS`), and the account page enforces that on
 * every edit. Smart Import did not: the scope carried a notes capability and no
 * sensitive one, `AccountRowDiff::fieldsFor()` stripped notes and nothing else,
 * and the apply wrote every financial column the file named. An importer the
 * account page refuses a billing mailbox could rewrite five thousand of them by
 * uploading a workbook.
 *
 * The actor is the realistic one: an `employee`, who holds no sensitive-field
 * permission by role, given the explicit import key by name. Granting the
 * permission to the same person is the control — the same file then writes
 * every financial column, so the refusal is the permission and not a blanket
 * rule against importing money.
 */
final class SmartImportSensitiveFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** Values nobody could produce by accident, so their absence means something. */
    private const STORED = [
        'financial_status' => 'STORED-FS-7319',
        'billing_account' => 'bg.7.19',
        'ameen_code' => 'AMEEN-STORED-7319',
        'financial_value_amount' => '65.00',
    ];

    private const FILE = [
        'financial_status' => 'FILE-FS-4482',
        'billing_account' => 'bg.24.82',
        'ameen_code' => '0004482',
        'financial' => '130$',
    ];

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private SyntheticWorkbook $books;

    private ?User $importer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->books = new SyntheticWorkbook;

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
    }

    protected function tearDown(): void
    {
        $this->books->cleanUp();
        parent::tearDown();
    }

    public function test_the_importer_is_set_up_as_intended(): void
    {
        // Every assertion below depends on this person holding import
        // authority and NOT holding the sensitive key. If a role seed ever
        // hands `employee` the key, the refusals would pass for the wrong
        // reason and the grant test would prove nothing.
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($this->importer(), PlatformPermissionService::ACCOUNTS_IMPORT));
        $this->assertFalse($permissions->allows($this->importer(), PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW));
    }

    public function test_the_gated_columns_are_the_sensitive_fields_as_stored(): void
    {
        // Derived from SENSITIVE_FIELDS, never listed beside it. Each must be
        // a real column — a table key with no column behind it would gate
        // nothing — and each is financial by the model's own categories.
        $columns = StarlinkAccount::sensitiveColumns();

        $this->assertSame(
            ['financial_status', 'financial_value_amount', 'billing_account', 'ameen_code'],
            $columns,
        );
        $this->assertCount(count(StarlinkAccount::SENSITIVE_FIELDS), $columns);
        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn('starlink_accounts', $column), "{$column} is not a column");
            $this->assertContains($column, StarlinkAccount::CATEGORY_FINANCIAL);
            $this->assertContains($column, AccountRowDiff::IMPORTABLE, "{$column} would need no gate if a file could not carry it");
        }
    }

    public function test_an_update_writes_the_ordinary_columns_and_none_of_the_financial_ones(): void
    {
        $account = $this->storedAccount('000801');

        $batch = $this->preview([$this->fileRow('000801', ['account_name' => 'اسم جديد'])]);

        $this->assertSame(1, $batch->summary['update'], 'the row still changes the account name');
        $this->assertSame(
            1,
            $batch->summary['withheld'][SmartImportPreviewService::WITHHELD_SENSITIVE] ?? null,
            'the preview did not say the financial columns would be ignored',
        );

        $result = $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame('اسم جديد', $account->account_name, 'the permitted column should still apply');
        $this->assertStoredFinancialsUntouched($account);
        $this->assertSame(1, $result['accounts']['updated']);
        $this->assertSame(1, $result['withheld'][SmartImportPreviewService::WITHHELD_SENSITIVE] ?? null,
            'the result did not say the financial columns were withheld');
    }

    public function test_a_row_that_only_changes_financial_columns_is_not_promised_as_an_update(): void
    {
        // The preview must describe the apply. A row whose every change is a
        // column this person may not write changes nothing, so it is
        // `unchanged` — never an update the apply then quietly skips.
        $account = $this->storedAccount('000802');

        $batch = $this->preview([$this->fileRow('000802')]);

        $this->assertSame(0, $batch->summary['update']);
        $this->assertSame(1, $batch->summary['unchanged']);

        $result = $this->apply($batch);

        $this->assertStoredFinancialsUntouched($account->fresh());
        $this->assertSame(0, $result['accounts']['updated']);
        $this->assertSame(1, $result['accounts']['skipped']);
        $this->assertSame(1, $result['withheld'][SmartImportPreviewService::WITHHELD_SENSITIVE] ?? null,
            'the preview warned about this row and the result forgot it');
    }

    public function test_an_insert_creates_the_account_without_its_financial_columns(): void
    {
        $batch = $this->preview([$this->fileRow('000803', ['account_name' => 'حساب جديد'])]);

        $this->assertSame(1, $batch->summary['create']);
        $this->assertSame(1, $batch->summary['withheld'][SmartImportPreviewService::WITHHELD_SENSITIVE] ?? null);

        $result = $this->apply($batch);
        $this->assertSame(1, $result['withheld'][SmartImportPreviewService::WITHHELD_SENSITIVE] ?? null,
            'the result did not say the created row lost its financial columns');

        $account = StarlinkAccount::query()->where('account_number', '000803')->first();
        $this->assertNotNull($account, 'the row itself should still be created');
        $this->assertSame('حساب جديد', $account->account_name);
        $this->assertNull($account->financial_status, 'financial_status set on create without the permission');
        $this->assertNull($account->billing_account, 'billing_account set on create without the permission');
        $this->assertNull($account->ameen_code, 'ameen_code set on create without the permission');
        $this->assertNull($account->financial_value_amount, 'the price set on create without the permission');
    }

    public function test_an_emptied_price_cell_does_not_clear_the_price_without_the_permission(): void
    {
        // The price is CLEARED_BY_BLANK: a blank cell means "it costs nothing".
        // For somebody who may not see the price that is still a write to it,
        // and a workbook exported without the financial columns would
        // otherwise wipe every price it touched.
        $account = $this->storedAccount('000804');

        $batch = $this->preview([[
            'account_number' => '000804',
            'account_name' => 'اسم جديد',
            ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $this->assertSame('65.00', (string) $account->fresh()->financial_value_amount);
    }

    public function test_granting_the_permission_makes_the_same_file_write_every_financial_column(): void
    {
        $existing = $this->storedAccount('000805');
        $rows = [
            $this->fileRow('000805'),
            $this->fileRow('000806', ['account_name' => 'حساب جديد']),
        ];

        $this->apply($this->preview($rows));
        $this->assertStoredFinancialsUntouched($existing->fresh());

        $this->grantRole(User::ROLE_EMPLOYEE, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        // 000806 exists now — the refused run created it without its money —
        // so the same two rows are both updates, and a third proves an
        // authorised insert carries the money too.
        $batch = $this->preview([...$rows, $this->fileRow('000809', ['account_name' => 'حساب ثالث'])]);
        $this->assertSame([], $batch->summary['withheld'] ?? [], 'nothing is withheld from somebody who holds the key');
        $this->assertSame(2, $batch->summary['update']);
        $this->assertSame(1, $batch->summary['create']);

        $this->apply($batch);

        foreach (['000805', '000806', '000809'] as $number) {
            $account = StarlinkAccount::query()->where('account_number', $number)->firstOrFail();
            $this->assertSame(self::FILE['financial_status'], $account->financial_status, $number);
            $this->assertSame(self::FILE['billing_account'], $account->billing_account, $number);
            // Text, leading zeros and all — the Ameen rule survives the gate.
            $this->assertSame(self::FILE['ameen_code'], $account->ameen_code, $number);
            $this->assertSame('130.00', (string) $account->financial_value_amount, $number);
        }
    }

    public function test_no_denied_value_reaches_the_preview_the_result_the_journal_or_the_audit_trail(): void
    {
        $this->storedAccount('000807');

        $batch = $this->preview([
            $this->fileRow('000807', ['account_name' => 'اسم جديد']),
            $this->fileRow('000808', ['account_name' => 'حساب جديد']),
        ]);
        $result = $this->apply($batch);
        $batch = $batch->fresh();

        $surfaces = [
            'preview summary' => $batch->summary,
            'apply result' => $result,
            'stored result' => $batch->result_summary,
            'preview rows' => app(SmartImportArtifact::class)->page($batch->reference, 1, 100),
            'journal' => DB::table('account_import_journal')->where('batch_id', $batch->id)->get()->all(),
            'audit trail' => DB::table('audit_events')->pluck('metadata')->all(),
        ];

        $values = [
            ...array_values(self::STORED),
            ...array_values(self::FILE),
            '130',
        ];

        foreach ($surfaces as $surface => $content) {
            $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->assertIsString($json);
            foreach ($values as $value) {
                $this->assertStringNotContainsString(
                    $value,
                    $json,
                    "the {$surface} carries the sensitive value {$value}",
                );
            }
        }

        // The reason is named — that is what the operator needs — and only
        // the reason.
        $this->assertStringContainsString(
            SmartImportPreviewService::WITHHELD_SENSITIVE,
            (string) json_encode($batch->summary),
        );
    }

    // ---- helpers ---------------------------------------------------------------

    /** @return array<string,string> */
    private function hierarchy(): array
    {
        return [
            'source_classification' => 'شركة الشام',
            'source_entity' => 'المدير محمد',
            'source_distribution_place' => 'مدرسة الزهور',
        ];
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function fileRow(string $number, array $extra = []): array
    {
        return [
            'account_number' => $number,
            ...$this->hierarchy(),
            ...self::FILE,
            ...$extra,
        ];
    }

    private function storedAccount(string $number): StarlinkAccount
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'account_name' => 'اسم قديم',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
            ...self::STORED,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function assertStoredFinancialsUntouched(StarlinkAccount $account): void
    {
        $this->assertSame(self::STORED['financial_status'], $account->financial_status, 'financial_status written without the permission');
        $this->assertSame(self::STORED['billing_account'], $account->billing_account, 'billing_account written without the permission');
        $this->assertSame(self::STORED['ameen_code'], $account->ameen_code, 'ameen_code written without the permission');
        $this->assertSame(self::STORED['financial_value_amount'], (string) $account->financial_value_amount, 'the price written without the permission');
    }

    /** @param list<array<string,mixed>> $rows */
    private function preview(array $rows): AccountImportBatch
    {
        $path = $this->books->write($rows);

        return app(SmartImportPreviewService::class)->create(
            $this->importer(),
            new UploadedFile($path, 'accounts.xlsx', null, null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /** @return array<string,mixed> */
    private function apply(AccountImportBatch $batch): array
    {
        return app(SmartImportApplyService::class)->apply($this->importer(), $batch->reference);
    }

    private function grantRole(string $role, string $permission): void
    {
        DB::table('platform_role_permissions')->insertOrIgnore([
            'role' => $role,
            'permission_id' => DB::table('platform_permissions')->where('key', $permission)->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function importer(): User
    {
        if ($this->importer === null) {
            $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
            );
            $this->importer = $user->fresh();
        }

        return $this->importer;
    }
}
