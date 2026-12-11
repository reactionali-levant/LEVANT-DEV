<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Where a retired /admin/intake/parties/{id} link lands.
 *
 * The page is gone, but its URLs are in bookmarks and in months of Telegram
 * messages. Sending every one of them to the list would pass a "no duplicate
 * page" check while losing the record the visitor asked for, so the mapping is
 * resolved server-side and only an unmappable id falls back.
 */
final class LegacyIntakePartyRedirectTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/accounts/master-data/admin/intake-parties';

    public function test_a_mapped_party_resolves_to_its_classification(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        $this->getJson(self::URL."/{$party->id}/classification")
            ->assertOk()
            ->assertJsonPath('classification_id', $classification->id);
    }

    public function test_an_unmapped_party_resolves_to_null_so_the_client_falls_back_to_the_list(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $party = IntakeParty::create(['name' => 'جهة غير مرتبطة']);

        $this->getJson(self::URL."/{$party->id}/classification")
            ->assertOk()
            ->assertJsonPath('classification_id', null);
    }

    public function test_an_unknown_party_is_not_found(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->getJson(self::URL.'/9999/classification')
            ->assertStatus(404)
            ->assertJsonPath('code', 'target_not_found');
    }

    public function test_resolving_requires_an_authenticated_account_viewer(): void
    {
        $this->getJson(self::URL.'/1/classification')->assertStatus(401);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $o = ord($h[strlen($h) - 1]) & 0x0F;
        $v = ((ord($h[$o]) & 0x7F) << 24) | ((ord($h[$o + 1]) & 0xFF) << 16)
            | ((ord($h[$o + 2]) & 0xFF) << 8) | (ord($h[$o + 3]) & 0xFF);

        return str_pad((string) ($v % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
