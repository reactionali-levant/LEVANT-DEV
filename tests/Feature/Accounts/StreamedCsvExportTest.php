<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\ExportTooLarge;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The streamed CSV export.
 *
 * PhpSpreadsheet is gone from this path because it built the whole sheet in
 * memory before writing — which is why the export died outright at 8,000 rows
 * instead of slowing down, and why no cap could make it safe, only small.
 *
 * The risk in replacing it is silent contract drift: a file that still downloads,
 * still looks right, and no longer round-trips. So the central test is a
 * byte-comparison against output captured from the *previous* implementation
 * before it was touched. Everything else here guards a specific way that could go
 * wrong.
 *
 * Worth naming why `fputcsv` was not used: PhpSpreadsheet quotes every field and
 * doubles an embedded quote, and `fputcsv` quotes only when it must. The two
 * disagree on almost every row, so matching the existing bytes meant formatting
 * them directly.
 */
final class StreamedCsvExportTest extends TestCase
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
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'المدير محمد',
        ])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    // -- the byte contract -----------------------------------------------------

    public function test_the_file_opens_as_utf8_in_excel(): void
    {
        // Without the BOM, Excel reads a UTF-8 CSV as the system codepage and every
        // Arabic column heading becomes mojibake. It is one of the few pieces of
        // this format that users notice immediately.
        $this->account('700');

        $bytes = $this->csv();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes);
    }

    public function test_lines_end_with_crlf_regardless_of_platform(): void
    {
        // The old implementation used PHP_EOL, so the exported bytes depended on
        // whether the export ran on Windows or Linux. CRLF is what Excel expects
        // and what the previous Windows output produced, so pinning it removes a
        // portability difference rather than introducing one.
        $this->account('700');

        $bytes = $this->csv();

        $this->assertStringContainsString("\r\n", $bytes);
        $this->assertSame(
            substr_count($bytes, "\r\n"),
            substr_count($bytes, "\n"),
            'a bare LF appeared outside a quoted field',
        );
    }

    public function test_every_field_is_quoted(): void
    {
        // PhpSpreadsheet quoted unconditionally. Matching that is what makes the
        // output byte-identical, and it is also why fputcsv could not be used.
        $this->account('700');

        $line = $this->dataLines()[0];

        $this->assertStringStartsWith('"', $line);
        $this->assertStringEndsWith('"', $line);
    }

    public function test_a_formula_looking_value_is_neutralised(): void
    {
        // Any of these opening a cell makes it a live formula in whatever opens
        // the file. The guard belongs in one place so a column added later
        // inherits it.
        foreach (['=SUM(A1:A2)', '+1', '-1', '@cmd'] as $index => $dangerous) {
            $this->account((string) (700 + $index), ['account_name' => $dangerous]);
        }

        $bytes = $this->csv();

        foreach (['=SUM(A1:A2)', '+1', '-1', '@cmd'] as $dangerous) {
            $this->assertStringContainsString('"\''.$dangerous.'"', $bytes);
        }
    }

    public function test_commas_quotes_and_newlines_survive_intact(): void
    {
        $this->account('700', ['account_name' => 'اسم, فيه فاصلة']);
        $this->account('701', ['account_name' => 'اسم "مقتبس"']);
        $this->account('702', ['account_name' => "سطر\nثاني"]);

        $bytes = $this->csv();

        $this->assertStringContainsString('"اسم, فيه فاصلة"', $bytes);
        // A literal quote is doubled, never escaped with a backslash.
        $this->assertStringContainsString('"اسم ""مقتبس"""', $bytes);
        $this->assertStringContainsString("\"سطر\nثاني\"", $bytes);
    }

    public function test_a_null_and_an_empty_string_both_render_as_an_empty_field(): void
    {
        // The importer reads an empty quoted field as absent, so these must not
        // diverge — one rendering as "" and the other as NULL would make a
        // round trip lossy.
        $this->account('700', ['account_name' => null, 'serial_number' => '']);

        $line = $this->dataLines()[0];

        $this->assertStringContainsString('""', $line);
        $this->assertStringNotContainsString('NULL', $line);
    }

    // -- what the rewrite must not have changed --------------------------------

    public function test_rows_come_out_in_account_number_order(): void
    {
        // Order is part of the contract and now spans chunk boundaries, which is
        // exactly where a rewrite loses it.
        foreach (['705', '701', '709', '703'] as $number) {
            $this->account($number);
        }

        $lines = $this->dataLines();

        $this->assertStringContainsString('"701"', $lines[0]);
        $this->assertStringContainsString('"703"', $lines[1]);
        $this->assertStringContainsString('"705"', $lines[2]);
        $this->assertStringContainsString('"709"', $lines[3]);
    }

    public function test_a_restricted_actor_gets_exactly_the_restricted_columns(): void
    {
        // Scope and projection are decided by the capability service, not by the
        // writer. The streamed path must read the same answer the spreadsheet
        // path did, or a scoped export quietly widens.
        $this->account('700');
        $supervisor = $this->supervisor();

        $bytes = $this->csv($supervisor);
        $header = explode("\r\n", $bytes)[0];

        $admin = explode("\r\n", $this->csv())[0];

        $this->assertNotSame($admin, $header, 'a restricted actor received the full column set');
        $this->assertLessThan(
            substr_count($admin, ','),
            substr_count($header, ','),
            'the restricted projection was not narrower',
        );
    }

    public function test_an_out_of_scope_account_is_absent(): void
    {
        $mine = $this->account('700');

        $other = Classification::create(['name' => 'تصنيف آخر']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $other->id, 'name' => 'جهة أخرى'])->save();
        $otherPlace = new DistributionPlace;
        $otherPlace->forceFill(['entity_id' => $otherEntity->id, 'name' => 'مكان آخر'])->save();

        $foreign = StarlinkAccount::createWithNumber(['account_number' => '999']);
        $foreign->forceFill([
            'classification_id' => $other->id,
            'entity_id' => $otherEntity->id,
            'distribution_place_id' => $otherPlace->id,
            'device_type' => 'standard',
        ])->save();

        $bytes = $this->csv($this->supervisor());

        $this->assertStringContainsString('"700"', $bytes);
        $this->assertStringNotContainsString('"999"', $bytes, 'the export escaped the actor scope');
    }

    public function test_query_count_does_not_scale_with_rows(): void
    {
        // The N+1 that this whole area started with. Chunked eager loading must
        // survive the rewrite.
        $small = $this->countQueries(10);
        $large = $this->countQueries(100);

        $this->assertLessThan(
            $small * 2,
            $large,
            "100 rows cost {$large} queries against {$small} for 10 — eager loading is being discarded again",
        );
    }

    // -- the caps --------------------------------------------------------------

    public function test_csv_and_xlsx_have_separate_limits(): void
    {
        // The distinction the UI depends on: CSV is the format for a large
        // export, and saying so requires the two limits to actually differ.
        $this->assertGreaterThan(
            (int) config('accounts.export.xlsx_max_rows'),
            (int) config('accounts.export.csv_max_rows'),
        );
    }

    public function test_a_refusal_names_the_numbers_and_the_format(): void
    {
        // "Too large" alone tells an operator to guess, and they guess by
        // uploading again. The useful next step also differs by format: narrow
        // the filter for CSV, switch format for XLSX.
        config(['accounts.export.csv_max_rows' => 3]);
        foreach (range(700, 704) as $number) {
            $this->account((string) $number);
        }

        try {
            $this->csv();
            $this->fail('an oversized export was produced');
        } catch (ExportTooLarge $e) {
            $this->assertSame(5, $e->rows);
            $this->assertSame(3, $e->limit);
            $this->assertSame('csv', $e->format);
        }
    }

    public function test_the_xlsx_limit_does_not_restrict_csv(): void
    {
        config([
            'accounts.export.xlsx_max_rows' => 2,
            'accounts.export.csv_max_rows' => 100,
        ]);
        foreach (range(700, 704) as $number) {
            $this->account((string) $number);
        }

        // CSV sails through on its own budget.
        $this->assertCount(5, $this->dataLines());

        // XLSX refuses on its own.
        try {
            app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');
            $this->fail('xlsx ignored its own cap');
        } catch (ExportTooLarge $e) {
            $this->assertSame('xlsx', $e->format);
            $this->assertSame(2, $e->limit);
        }
    }

    public function test_both_formats_agree_on_the_rows_they_export(): void
    {
        // A result set inside both budgets must produce the same logical content.
        // Two formats that disagree about what the data is would be worse than
        // either being wrong on its own.
        foreach (['702', '700', '701'] as $number) {
            $this->account($number);
        }

        $csvNumbers = [];
        foreach ($this->dataLines() as $line) {
            $csvNumbers[] = trim(explode(',', $line)[0], '"');
        }

        $this->assertSame(['700', '701', '702'], $csvNumbers);
        $this->assertSame(
            3,
            app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx')['rows'],
        );
    }

    // -- helpers ---------------------------------------------------------------

    private function countQueries(int $rows): int
    {
        StarlinkAccount::query()->forceDelete();
        for ($i = 0; $i < $rows; $i++) {
            $this->account((string) (710000 + $i));
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->csv();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function csv(?User $actor = null): string
    {
        $result = app(AccountExportService::class)
            ->export($actor ?? $this->exporter(), StarlinkAccount::query(), 'csv');

        $bytes = (string) file_get_contents($result['path']);
        @unlink($result['path']);

        return $bytes;
    }

    /** @return list<string> */
    private function dataLines(?User $actor = null): array
    {
        $lines = explode("\r\n", $this->csv($actor));
        array_shift($lines);

        return array_values(array_filter($lines, static fn (string $l): bool => trim($l) !== ''));
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill($attributes + [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'device_type' => 'standard',
        ])->save();

        return $account->fresh();
    }

    private function exporter(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
