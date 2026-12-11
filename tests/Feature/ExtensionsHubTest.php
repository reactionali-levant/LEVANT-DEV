<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExtensionsHubTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Packaged ZIPs live on real disk (storage/app/private/extensions/*.zip),
     * not the DB, so a prior `platform:build-extension-release` run — in dev or
     * an earlier test — leaks across runs and flips has_download assertions.
     * Clear them before each test so the suite is hermetic regardless of disk state.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->clearPackagedExtensionZips();
    }

    private function clearPackagedExtensionZips(): void
    {
        foreach (glob(storage_path('app/private/extensions/*.zip')) ?: [] as $zip) {
            @unlink($zip);
        }
    }

    public function test_unauth_cannot_list_extensions(): void
    {
        $this->getJson('/api/platform/extensions')->assertStatus(401);
    }

    public function test_authenticated_2fa_user_can_list_extensions(): void
    {
        $u = $this->verifiedUser();
        $r = $this->getJson('/api/platform/extensions')->assertOk();

        $items = collect($r->json('extensions'));
        $this->assertGreaterThan(0, $items->count());

        $starlink = $items->firstWhere('key', 'starlink-mail-helper');
        $this->assertNotNull($starlink, 'starlink-mail-helper extension must be registered');
        $this->assertSame('active', $starlink['status']);
        $this->assertSame('/pair', $starlink['pairing_url']);
        $this->assertSame('/tokens', $starlink['tokens_url']);
        $this->assertFalse($starlink['has_download'], 'No packaged ZIP shipped yet — UI must show install instructions');
        $this->assertNotEmpty($starlink['install_instructions']);
    }

    public function test_extension_response_does_not_leak_filesystem_paths(): void
    {
        $this->verifiedUser();
        $payload = $this->getJson('/api/platform/extensions')->json('extensions.0');

        // The API exposes a boolean, not a path. The actual file path lives
        // server-side in config and never reaches the client.
        $this->assertArrayNotHasKey('download', $payload);
        $this->assertArrayNotHasKey('file', $payload);
        $this->assertArrayHasKey('has_download', $payload);
    }

    public function test_download_returns_404_when_no_zip_configured(): void
    {
        // Make sure no ZIP from a previous run survives.
        @unlink(storage_path('app/private/extensions/starlink-mail-helper.zip'));

        $this->verifiedUser();
        $this->getJson('/api/platform/extensions/starlink-mail-helper/download')
            ->assertStatus(404)
            ->assertJsonPath('code', 'no_download');
    }

    public function test_download_streams_zip_after_build_command_has_run(): void
    {
        $zipPath = storage_path('app/private/extensions/starlink-mail-helper.zip');
        @unlink($zipPath);

        try {
            $this->verifiedUser();

            $this->artisan('platform:build-extension-release', ['--force' => true])
                ->assertSuccessful();

            // Listing now reports has_download=true.
            $list = $this->getJson('/api/platform/extensions')->json('extensions');
            $row  = collect($list)->firstWhere('key', 'starlink-mail-helper');
            $this->assertTrue($row['has_download']);

            // Download streams the ZIP.
            $r = $this->get('/api/platform/extensions/starlink-mail-helper/download');
            $r->assertOk();
            $this->assertStringContainsString('attachment',                $r->headers->get('Content-Disposition') ?? '');
            $this->assertStringContainsString('starlink-mail-helper.zip',  $r->headers->get('Content-Disposition') ?? '');

            // BinaryFileResponse is a streamed response — getContent()
            // returns false in tests. We can either capture via
            // streamedContent() or just read the file off disk that the
            // controller resolved (same content, simpler).
            $this->assertGreaterThan(1000, filesize($zipPath));

            $this->assertDatabaseHas('audit_events', [
                'module' => 'platform',
                'action' => 'extension.download',
                'result' => 'success',
            ]);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_download_returns_404_for_unknown_key(): void
    {
        $this->verifiedUser();
        $this->getJson('/api/platform/extensions/nope-does-not-exist/download')
            ->assertStatus(404)
            ->assertJsonPath('code', 'extension_not_found');
    }

    public function test_legacy_tools_starlink_url_returns_spa_shell(): void
    {
        $this->verifiedUser();

        $resp = $this->get('/tools/starlink');
        $resp->assertOk();
        $resp->assertSee('id="app"', false);   // single-page-app mount point
    }

    public function test_extensions_canonical_url_returns_spa_shell(): void
    {
        $this->verifiedUser();

        $this->get('/extensions')->assertOk()->assertSee('id="app"', false);
    }

    public function test_download_path_is_validated_against_allowlist(): void
    {
        // Plant a row whose download_path tries to escape the allow-list.
        // Even though the row exists, the registry refuses to serve any
        // file outside storage/app/private/extensions.
        \App\Platform\Extensions\BrowserExtension::create([
            'key'           => 'evil',
            'name'          => 'Evil',
            'status'        => 'active',
            'download_path' => '../../../etc/hosts',
            'sort_order'    => 99,
        ]);

        $this->verifiedUser();

        $list = $this->getJson('/api/platform/extensions')->json('extensions');
        $this->assertFalse(collect($list)->firstWhere('key', 'evil')['has_download']);

        $this->getJson('/api/platform/extensions/evil/download')
            ->assertStatus(404)
            ->assertJsonPath('code', 'no_download');
    }

    private function verifiedUser(): User
    {
        $u = User::factory()->create([
            'email'    => 'hub@example.test',
            'password' => 'CorrectHorse99',
        ]);
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($u);
        $svc->confirmSetup($u, $this->codeFor($payload['secret']));

        $this->actingAs($u->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        return $u;
    }

    private function codeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = ''; $buf = 0; $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $idx = strpos($alphabet, $b32[$i]);
            $buf = ($buf << 5) | $idx;
            $bits += 5;
            if ($bits >= 8) { $bits -= 8; $out .= chr(($buf >> $bits) & 0xFF); }
        }
        $counter = (int) floor(time() / 30);
        $bin = pack('N*', 0) . pack('N*', $counter);
        $h = hash_hmac('sha1', $bin, $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
