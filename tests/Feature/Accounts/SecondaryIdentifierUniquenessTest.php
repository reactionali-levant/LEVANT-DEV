<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * One KIT, one UT, one ACC — one account each, enforced by the database.
 *
 * The application refuses a contested identifier with a useful message
 * (`account_identifier_conflict`) and keeps doing so: these indexes are the
 * final boundary, not a replacement for that. What the check cannot do is stop
 * two writers claiming one identifier for two DIFFERENT accounts at the same
 * instant — they lock different rows, so both see it free. `serial_number`
 * closed that race with an index; this is the rest of it.
 *
 * ## The domain evidence these rest on
 *
 * `SmartImportPreviewService::accountEffect()` has always treated all four
 * identifiers identically: "If a secondary identifier in this row is already
 * held by a DIFFERENT account, the file is describing two accounts at once."
 * Nothing anywhere shares one, and no reader is written to expect a list. The
 * indexes make the estate say out loud what the importer already believed.
 */
final class SecondaryIdentifierUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    // ---- the indexes themselves ------------------------------------------------

    /** @return list<array{0:string,1:string}> */
    public static function identifiers(): array
    {
        return [
            'KIT' => ['kit_number', 'KIT30184686'],
            'UT' => ['ut_number', 'ut01000000-0000abcd'],
            'ACC' => ['acc_number', 'ACC-DF-14572713-29513-46'],
        ];
    }

    #[DataProvider('identifiers')]
    public function test_two_accounts_cannot_carry_the_same_identifier(string $column, string $value): void
    {
        $this->account('7001', [$column => $value]);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->account('7002', [$column => $value]);
    }

    #[DataProvider('identifiers')]
    public function test_accounts_without_an_identifier_do_not_collide(string $column, string $value): void
    {
        // NULLs stay distinct on every engine. This is why an emptied cell must
        // become NULL rather than '' — two empty strings WOULD collide, and
        // every account without a KIT would be a duplicate of every other.
        $this->account('7003', [$column => null]);
        $this->account('7004', [$column => null]);
        $this->account('7005', [$column => null]);

        $this->assertSame(3, StarlinkAccount::query()->count());
    }

    #[DataProvider('identifiers')]
    public function test_clearing_an_identifier_releases_it(string $column, string $value): void
    {
        // An index that never let a value be re-used would strand it on a
        // retired account forever. Clearing hands it back.
        $first = $this->account('7006', [$column => $value]);
        $second = $this->account('7007');

        $first->forceFill([$column => null])->saveQuietly();
        $second->forceFill([$column => $value])->saveQuietly();

        $this->assertSame($value, $second->fresh()->{$column});
        $this->assertNull($first->fresh()->{$column});
    }

    public function test_the_indexes_exist_on_all_three_columns(): void
    {
        // Names the guarantee rather than inferring it from a collision, so a
        // migration that quietly stopped running says so here.
        $indexes = collect(Schema::getIndexes('starlink_accounts'))
            ->filter(fn (array $i): bool => ($i['unique'] ?? false) === true)
            ->map(fn (array $i): array => $i['columns'] ?? [])
            ->all();

        foreach (AccountIdentifier::COLUMNS as $column) {
            $this->assertContains([$column], $indexes, "no unique index on {$column}");
        }

        // The one that came first, unchanged.
        $this->assertContains(['serial_number'], $indexes, 'the serial index was disturbed');
        $this->assertContains(['account_number'], $indexes, 'the account-number key was disturbed');
    }

    // ---- the canonical shape ---------------------------------------------------

    public function test_an_emptied_identifier_is_stored_as_null(): void
    {
        $this->assertNull(AccountIdentifier::normalize(''));
        $this->assertNull(AccountIdentifier::normalize('   '));
        // NBSP, LRM and a BOM — the invisible characters a spreadsheet adds.
        $this->assertNull(AccountIdentifier::normalize("\u{00A0}\u{200E}\u{FEFF}"));
    }

    public function test_surrounding_whitespace_is_trimmed_but_case_is_not_touched(): void
    {
        /*
         * Case is deliberately preserved. A UT identifier is written with a
         * lowercase `ut` prefix by the provider and by the ops-report
         * extension, so uppercasing it would rewrite the value an operator
         * compares by eye. MySQL's collation makes the INDEX case-insensitive
         * without the column having to lie about what was typed.
         */
        $this->assertSame('KIT30184686', AccountIdentifier::normalize("  KIT30184686\u{00A0}"));
        $this->assertSame('ut0100abcd', AccountIdentifier::normalize(' ut0100abcd '));
        $this->assertSame('ut0100abcd', AccountIdentifier::normalize('ut0100abcd'));
    }

    // ---- every writer stores that shape ----------------------------------------

    public function test_smart_import_stores_identifiers_canonically(): void
    {
        $account = $this->account('7010');

        $this->import("رقم الحساب,KIT,UT,ACC\n7010, KIT7010 , ut7010 ,\n");

        $account = $account->fresh();
        $this->assertSame('KIT7010', $account->kit_number, 'the import stored an untrimmed KIT');
        $this->assertSame('ut7010', $account->ut_number);
        $this->assertNull($account->acc_number, 'an emptied cell was stored as an empty string');
    }

    public function test_smart_import_cannot_give_one_identifier_to_two_accounts(): void
    {
        // The application refuses it with its own message; the row is blocked
        // and the holder keeps the value. The index is never reached, which is
        // the point — a useful error beats a constraint violation.
        $holder = $this->account('7011', ['kit_number' => 'KIT7011']);
        $this->account('7012');

        $this->import("رقم الحساب,KIT\n7012,KIT7011\n");

        $this->assertSame('KIT7011', $holder->fresh()->kit_number);
        $this->assertNull(
            StarlinkAccount::query()->where('account_number', '7012')->value('kit_number'),
            'the import moved a KIT off the account holding it',
        );
        $this->assertSame(1, StarlinkAccount::query()->where('kit_number', 'KIT7011')->count());
    }

    public function test_the_manual_writer_stores_identifiers_canonically(): void
    {
        // UnifiedAccountService is the account form's writer. It normalises the
        // same way, so a value typed with a trailing space is the same
        // identifier as one pasted without it.
        $account = $this->account('7013');
        $account->forceFill(
            AccountIdentifier::normalizeFields(['kit_number' => " KIT7013\u{00A0}", 'acc_number' => ''])
        )->saveQuietly();

        $this->assertSame('KIT7013', $account->fresh()->kit_number);
        $this->assertNull($account->fresh()->acc_number);
    }

    // ---- the migration's own guard ----------------------------------------------

    public function test_the_migration_refuses_pre_existing_duplicates_and_names_them(): void
    {
        /*
         * A dirty estate must stop the deploy at the census, loudly, and NOT be
         * resolved by picking a winner: which of two accounts really owns a
         * device is a question about two physical things, and the answer is not
         * in this table.
         */
        Schema::table('starlink_accounts', function ($table): void {
            $table->dropUnique('starlink_accounts_kit_number_unique');
        });

        $this->account('7020', ['kit_number' => 'KITDUP']);
        $this->account('7021', ['kit_number' => 'KITDUP']);

        try {
            $this->migration()->up();
            $this->fail('the migration accepted a duplicated KIT');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('kit_number', $e->getMessage());
            $this->assertStringContainsString('KITDUP', $e->getMessage(), 'the offender was not named');
        }

        // Both rows survive untouched. Nothing was chosen and nothing deleted.
        $this->assertSame(2, StarlinkAccount::query()->where('kit_number', 'KITDUP')->count());
    }

    public function test_the_migration_normalises_and_then_takes_the_index(): void
    {
        // The control: on a clean estate it trims, empties to NULL and adds the
        // index. Without this the refusal test could pass on a migration that
        // refuses everything.
        Schema::table('starlink_accounts', function ($table): void {
            $table->dropUnique('starlink_accounts_kit_number_unique');
            $table->dropUnique('starlink_accounts_ut_number_unique');
            $table->dropUnique('starlink_accounts_acc_number_unique');
        });

        $account = $this->account('7022');
        // Written past the normalising writers on purpose, the way historic
        // rows got there.
        StarlinkAccount::query()->whereKey($account->id)
            ->update(['kit_number' => "  KIT7022\u{00A0}", 'ut_number' => '']);

        $this->migration()->up();

        $account = $account->fresh();
        $this->assertSame('KIT7022', $account->kit_number, 'the migration did not trim');
        $this->assertNull($account->ut_number, 'the migration left an empty string in place');

        $indexes = collect(Schema::getIndexes('starlink_accounts'))
            ->filter(fn (array $i): bool => ($i['unique'] ?? false) === true)
            ->map(fn (array $i): array => $i['columns'] ?? [])->all();
        foreach (AccountIdentifier::COLUMNS as $column) {
            $this->assertContains([$column], $indexes, "the migration did not add the {$column} index");
        }
    }

    private function migration(): object
    {
        return require base_path(
            'app/Modules/Accounts/Database/migrations/'
            .'2026_08_24_000001_add_unique_secondary_identifiers_to_starlink_accounts.php'
        );
    }

    // ---- helpers ---------------------------------------------------------------

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            ...$attributes,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function import(string $body): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ident-');
        file_put_contents($path, $body);

        $batch = app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user,
                PlatformPermissionService::ACCOUNTS_IMPORT,
                new GrantExplicitPermissionCommand,
            );
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
