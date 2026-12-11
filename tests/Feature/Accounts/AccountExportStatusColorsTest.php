<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountExportService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Tests\TestCase;

/**
 * The XLSX export carries the owner's status colours on exactly two cells per
 * row — the account number and the service status — with the RGB values kept
 * verbatim and the opaque alpha added only at the PhpSpreadsheet boundary.
 * CSV stays unstyled by construction (it has no styling channel), and
 * `row_color` plays no part in any of this.
 */
final class AccountExportStatusColorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_two_cells_are_filled_per_the_owners_table(): void
    {
        $this->accountWithStatus('101', 'فعال');
        $this->accountWithStatus('102', 'غير مفعل بعد');
        $this->accountWithStatus('103', 'جاهز للتفعيل');

        $result = app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();

        // Header row 1; rows ordered by account_number. Column A is the
        // account number and the status column is found by its header, so a
        // reordered export cannot silently shift the assertion.
        $statusColumn = null;
        foreach (range(1, 30) as $index) {
            if ($sheet->getCell([$index, 1])->getValueString() === 'حالة الخدمة') {
                $statusColumn = $index;
                break;
            }
        }
        $this->assertNotNull($statusColumn, 'the status column vanished from the export');

        $fill = fn (int $col, int $row): array => [
            $sheet->getStyle([$col, $row])->getFill()->getFillType(),
            $sheet->getStyle([$col, $row])->getFill()->getStartColor()->getARGB(),
        ];

        // فعال: gold number cell, green status cell.
        $this->assertSame([Fill::FILL_SOLID, 'FFBF8F00'], $fill(1, 2));
        $this->assertSame([Fill::FILL_SOLID, 'FF00B050'], $fill($statusColumn, 2));

        // غير مفعل بعد: only the number cell is specified; the status cell
        // must stay unfilled rather than gain an invented colour.
        $this->assertSame([Fill::FILL_SOLID, 'FF92D050'], $fill(1, 3));
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle([$statusColumn, 3])->getFill()->getFillType());

        // جاهز للتفعيل: no fill anywhere.
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle([1, 4])->getFill()->getFillType());
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle([$statusColumn, 4])->getFill()->getFillType());
    }

    public function test_a_supervisors_file_colours_its_own_status_column(): void
    {
        // The restricted file gained «حالة الخدمة» to match the supervisor's
        // table, so the same two cells are coloured there — found by header,
        // like the test above.
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->accountWithStatus('101', 'إيقاف مؤقت', $classification->id);
        $supervisor = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();

        $result = app(AccountExportService::class)->export($supervisor->fresh(), StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();
        @unlink($result['path']);
        $statusColumn = array_search('حالة الخدمة', $sheet->toArray()[0], true);

        $this->assertIsInt($statusColumn, 'the supervisor\'s file has no status column');
        $this->assertSame('FFED7D31', $sheet->getStyle([1, 2])->getFill()->getStartColor()->getARGB());
        $this->assertSame('FFED7D31', $sheet->getStyle([$statusColumn + 1, 2])->getFill()->getStartColor()->getARGB());
    }

    private function accountWithStatus(string $number, string $status, ?int $classificationId = null): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard', 'service_status' => $status, 'classification_id' => $classificationId,
        ])->saveQuietly();
    }

    private function exporter(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACCOUNTS_EXPORT,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
