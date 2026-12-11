<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Extensions\BrowserExtension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminExtensionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_list_extensions_admin_endpoint(): void
    {
        $this->loginVerified($this->employee());

        $this->getJson('/api/platform/admin/extensions')
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');
    }

    public function test_employee_cannot_create_or_update_or_delete(): void
    {
        $this->loginVerified($this->employee());

        $this->postJson('/api/platform/admin/extensions', $this->payload(['key' => 'pirate']))
            ->assertStatus(403)
            ->assertJsonPath('code', 'not_admin');

        $row = BrowserExtension::create($this->payload(['key' => 'preexisting']));
        $this->putJson('/api/platform/admin/extensions/' . $row->id, $this->payload(['key' => 'preexisting']))
            ->assertStatus(403);

        $this->deleteJson('/api/platform/admin/extensions/' . $row->id)
            ->assertStatus(403);
    }

    public function test_admin_can_create_extension_and_audit_logged(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $r = $this->postJson('/api/platform/admin/extensions', $this->payload([
            'key'  => 'fancy-tool',
            'name' => 'أداة جديدة',
        ]))->assertCreated();

        $this->assertSame('fancy-tool', $r->json('extension.key'));
        $this->assertDatabaseHas('browser_extensions', ['key' => 'fancy-tool']);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'module'        => 'platform',
            'action'        => 'extension.created',
            'result'        => 'success',
        ]);
    }

    public function test_admin_can_update_extension(): void
    {
        $admin = $this->admin();
        $row = BrowserExtension::create($this->payload(['key' => 'edit-me', 'name' => 'قديم']));
        $this->loginVerified($admin);

        $r = $this->putJson('/api/platform/admin/extensions/' . $row->id, $this->payload([
            'key'  => 'edit-me',
            'name' => 'جديد',
        ]))->assertOk();

        $this->assertSame('جديد', $r->json('extension.name'));
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'extension.updated',
        ]);
    }

    public function test_admin_status_change_emits_enabled_or_disabled_audit(): void
    {
        $admin = $this->admin();
        $row = BrowserExtension::create($this->payload(['key' => 'toggled', 'status' => 'active']));
        $this->loginVerified($admin);

        $this->putJson('/api/platform/admin/extensions/' . $row->id, $this->payload([
            'key'    => 'toggled',
            'status' => 'disabled',
        ]))->assertOk();
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'extension.disabled',
        ]);

        $this->putJson('/api/platform/admin/extensions/' . $row->id, $this->payload([
            'key'    => 'toggled',
            'status' => 'active',
        ]))->assertOk();
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'extension.enabled',
        ]);
    }

    public function test_admin_can_delete_extension(): void
    {
        $admin = $this->admin();
        $row = BrowserExtension::create($this->payload(['key' => 'goner']));
        $this->loginVerified($admin);

        $this->deleteJson('/api/platform/admin/extensions/' . $row->id)
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('browser_extensions', ['id' => $row->id]);
        $this->assertDatabaseHas('audit_events', [
            'actor_user_id' => $admin->id,
            'action'        => 'extension.deleted',
        ]);
    }

    public function test_invalid_key_is_rejected(): void
    {
        $this->loginVerified($this->admin());

        foreach (['HasUpper', 'has spaces', 'has_underscore', '-leading-dash', 'trailing-dash-', 'a..b'] as $bad) {
            $this->postJson('/api/platform/admin/extensions', $this->payload(['key' => $bad]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('key');
        }
    }

    public function test_external_pairing_or_tokens_url_is_rejected(): void
    {
        $this->loginVerified($this->admin());

        foreach (['http://evil.example/pair', 'https://evil.example/pair', '//evil.example'] as $bad) {
            $this->postJson('/api/platform/admin/extensions', $this->payload([
                'key'         => 'urltest',
                'pairing_url' => $bad,
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('pairing_url');
        }

        foreach (['http://evil.example/tokens'] as $bad) {
            $this->postJson('/api/platform/admin/extensions', $this->payload([
                'key'        => 'urltest2',
                'tokens_url' => $bad,
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('tokens_url');
        }
    }

    public function test_unsafe_download_path_is_rejected(): void
    {
        $this->loginVerified($this->admin());

        foreach ([
            '/etc/hosts',
            '../../../etc/hosts',
            'extensions/../../etc/hosts.zip',
            'extensions/foo.exe',
            '/abs/extensions/foo.zip',
            'something/foo.zip',         // not under extensions/
        ] as $bad) {
            $this->postJson('/api/platform/admin/extensions', $this->payload([
                'key'           => 'pathtest',
                'download_path' => $bad,
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('download_path');
        }
    }

    public function test_writes_require_fresh_2fa(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->withSession(['2fa_verified_at' => time() - 60 * 60]);   // stale

        $this->postJson('/api/platform/admin/extensions', $this->payload(['key' => 'denied']))
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_disabled_extension_is_hidden_from_user_hub_but_visible_in_admin(): void
    {
        BrowserExtension::create($this->payload([
            'key'    => 'shadowed',
            'name'   => 'Shadowed',
            'status' => 'disabled',
        ]));
        BrowserExtension::create($this->payload([
            'key'    => 'visible',
            'name'   => 'Visible',
            'status' => 'active',
        ]));

        // Employee hits the public hub: only active and coming_soon.
        $this->loginVerified($this->employee('emp@example.test'));
        $hub = collect($this->getJson('/api/platform/extensions')->json('extensions'));
        $this->assertContains('visible', $hub->pluck('key')->all());
        $this->assertNotContains('shadowed', $hub->pluck('key')->all());

        // Admin endpoint shows everything regardless of status.
        $this->postJson('/api/platform/logout');

        $this->loginVerified($this->admin('admin2@example.test'));
        $admin = collect($this->getJson('/api/platform/admin/extensions')->json('extensions'));
        $this->assertContains('shadowed', $admin->pluck('key')->all());
        $this->assertContains('visible',  $admin->pluck('key')->all());
    }

    public function test_admin_can_save_help_links_and_they_round_trip_to_hub(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->postJson('/api/platform/admin/extensions', $this->payload([
            'key'  => 'with-links',
            'name' => 'مع روابط',
            'help_links' => [
                ['title' => 'كيف أُثبّت', 'url' => 'https://youtu.be/example'],
                ['title' => 'كيف أحدّث', 'url' => 'https://docs.example.test/update'],
                // empty row — the controller filters this out so the
                // admin form can ship a fresh blank row without saving it
                ['title' => '', 'url' => ''],
            ],
        ]))->assertCreated();

        $row = BrowserExtension::where('key', 'with-links')->firstOrFail();
        $this->assertCount(2, $row->help_links);
        $this->assertSame('كيف أُثبّت', $row->help_links[0]['title']);

        // Hub endpoint surfaces the same links to employees.
        $this->postJson('/api/platform/logout');
        $this->loginVerified($this->employee('e@example.test'));
        $hub = collect($this->getJson('/api/platform/extensions')->json('extensions'));
        $card = $hub->firstWhere('key', 'with-links');
        $this->assertIsArray($card);
        $this->assertCount(2, $card['help_links']);
        $this->assertSame('https://youtu.be/example', $card['help_links'][0]['url']);
    }

    public function test_help_link_with_non_http_url_is_rejected(): void
    {
        $admin = $this->admin();
        $this->loginVerified($admin);

        $this->postJson('/api/platform/admin/extensions', $this->payload([
            'key'  => 'bad-link',
            'name' => 'سيء',
            'help_links' => [
                ['title' => 'evil', 'url' => 'javascript:alert(1)'],
            ],
        ]))->assertStatus(422)
          ->assertJsonValidationErrors(['help_links.0.url']);

        $this->assertDatabaseMissing('browser_extensions', ['key' => 'bad-link']);
    }

    public function test_help_links_drop_malformed_entries_at_render(): void
    {
        // Defence-in-depth: the registry's normalizer drops any entry
        // that doesn't satisfy the {title:string, url:http(s)} shape,
        // so even legacy or hand-edited rows can't crash the Hub.
        $row = BrowserExtension::create($this->payload([
            'key'  => 'mixed',
            'name' => 'مختلطة',
        ]));
        $row->forceFill(['help_links' => [
            ['title' => 'good',  'url' => 'https://example.test/a'],
            ['title' => '',      'url' => 'https://example.test/b'],   // empty title
            ['title' => 'bad',   'url' => 'javascript:alert(1)'],      // bad scheme
            ['title' => 'noUrl', 'url' => ''],                          // empty url
            'not-an-object',                                            // not an object
        ]])->save();

        $this->loginVerified($this->admin());
        $hub  = collect($this->getJson('/api/platform/extensions')->json('extensions'));
        $card = $hub->firstWhere('key', 'mixed');

        $this->assertCount(1, $card['help_links']);
        $this->assertSame('good', $card['help_links'][0]['title']);
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return array_merge([
            'key'                  => 'sample-key',
            'name'                 => 'Sample',
            'description'          => null,
            'status'               => 'active',
            'install_instructions' => null,
            'help_links'           => [],
            'pairing_url'          => '/pair',
            'tokens_url'           => '/tokens',
            'download_path'        => null,
            'sort_order'           => 0,
        ], $over);
    }

    private function admin(string $email = 'admin@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_ADMIN, 'is_admin' => true,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function employee(string $email = 'emp@example.test'): User
    {
        $u = User::factory()->create([
            'email' => $email, 'role' => User::ROLE_EMPLOYEE, 'is_admin' => false,
            'password' => 'CorrectHorse99',
        ]);
        $this->enrol($u);
        return $u->fresh();
    }

    private function enrol(User $user): void
    {
        /** @var TwoFactorService $svc */
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->codeFor($payload['secret']));
    }

    private function loginVerified(User $user): void
    {
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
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
