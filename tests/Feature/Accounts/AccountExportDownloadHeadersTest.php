<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What the browser is told the export file is.
 *
 * A supervisor reported that a downloaded file behaves differently on a phone
 * than on a laptop. The bytes were audited first and are not the problem: the
 * XLSX is written by PhpSpreadsheet and the CSV carries its BOM and CRLF, both
 * pinned by their own tests, and the filenames carry the right extensions.
 *
 * The headers were where a difference could come from. `response()->download()`
 * derives Content-Type from the file CONTENTS, and the export is written to
 * `tempnam()` with no extension — so the declared type depended on the host's
 * magic database. On this environment the sniffer gets it right, which means
 * **these assertions did not reproduce the report**; the controller now
 * declares the type instead, so the answer no longer varies by host.
 *
 * They are therefore a contract test, not a regression: they hold the format,
 * the charset and the filename the browser is handed, and they fail if the
 * download stops declaring what it is sending.
 */
final class AccountExportDownloadHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();
        StarlinkAccount::createWithNumber(['account_number' => '400']);
    }

    public function test_the_xlsx_export_declares_the_spreadsheet_type_and_filename(): void
    {
        $this->actingAsExporter();

        $response = $this->export('xlsx');

        $response->assertOk();
        $this->assertStringStartsWith(self::XLSX, (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertMatchesRegularExpression(
            '/filename="?accounts-\d{8}-\d{6}\.xlsx"?/',
            (string) $response->headers->get('content-disposition'),
        );
    }

    public function test_the_csv_export_declares_csv_with_its_charset(): void
    {
        $this->actingAsExporter();

        $response = $this->export('csv');

        $response->assertOk();
        $type = (string) $response->headers->get('content-type');
        $this->assertStringStartsWith('text/csv', $type);
        // The file leads with a UTF-8 BOM; a header that says otherwise is how
        // Arabic headings become mojibake in Excel.
        $this->assertStringContainsString('charset=UTF-8', $type);
        $this->assertMatchesRegularExpression(
            '/filename="?accounts-\d{8}-\d{6}\.csv"?/',
            (string) $response->headers->get('content-disposition'),
        );
    }

    public function test_the_bytes_are_unchanged_by_the_header_fix(): void
    {
        // The control. Declaring a type must not touch what is inside the file:
        // a real XLSX is a zip container and starts with the local-file header.
        $this->actingAsExporter();

        $xlsx = $this->export('xlsx');
        $this->assertStringStartsWith("PK\x03\x04", $this->bodyOf($xlsx));

        $csv = $this->export('csv');
        $this->assertStringStartsWith("\xEF\xBB\xBF", $this->bodyOf($csv));
    }

    private function export(string $format): TestResponse
    {
        $this->withSession(['2fa_verified_at' => time()])->withHeaders(['Referer' => 'http://localhost/']);

        return $this->get('/api/accounts/starlink-accounts-export?format='.$format);
    }

    private function bodyOf(TestResponse $response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    }

    private function actingAsExporter(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACCOUNTS_EXPORT,
            new GrantExplicitPermissionCommand,
        );

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
