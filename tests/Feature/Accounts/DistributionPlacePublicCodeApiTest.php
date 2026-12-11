<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The public code as it appears over HTTP: who sees it, who cannot change it,
 * and what a foreign code does *not* unlock.
 *
 * The one sentence this file exists to prove: a public code identifies a
 * Distribution Place, and identification is not authorisation. Knowing a code
 * from another Classification gets a scoped actor exactly what knowing nothing
 * gets them.
 */
final class DistributionPlacePublicCodeApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/accounts/master-data/admin';

    private Classification $mine;

    private Classification $theirs;

    private Entity $myEntity;

    private Entity $theirEntity;

    private DistributionPlace $myPlace;

    private DistributionPlace $theirPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->theirs = Classification::create(['name' => 'شركة الفرات']);
        $this->myEntity = $this->entityFor($this->mine, 'المدير محمد');
        $this->theirEntity = $this->entityFor($this->theirs, 'مدير الفرات');
        $this->myPlace = $this->placeFor($this->myEntity, 'مدرسة الزهور');
        $this->theirPlace = $this->placeFor($this->theirEntity, 'مركز الفرات');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->myEntity = $this->myEntity->fresh();
        $this->myPlace = $this->myPlace->fresh();
        $this->theirPlace = $this->theirPlace->fresh();
    }

    // -- the contract ---------------------------------------------------------

    public function test_the_place_list_carries_the_public_code(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places')
            ->assertOk()
            ->assertJsonPath('items.0.public_code', $this->myPlace->public_code);
    }

    public function test_the_place_detail_carries_the_public_code(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places/'.$this->myPlace->id)
            ->assertOk()
            ->assertJsonPath('record.public_code', $this->myPlace->public_code);
    }

    public function test_an_entitys_child_place_rows_carry_the_public_code(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/entities/'.$this->myEntity->id)
            ->assertOk()
            ->assertJsonPath('children.0.id', $this->myPlace->id)
            ->assertJsonPath('children.0.public_code', $this->myPlace->public_code);
    }

    public function test_entities_carry_their_public_code_while_classifications_do_not(): void
    {
        // A key that is always null invites a component to render an empty slot
        // for something that will never have a value.
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/classifications/'.$this->mine->id)
            ->assertOk()->assertJsonMissingPath('record.public_code');
        $this->get(self::BASE.'/entities/'.$this->myEntity->id)
            ->assertOk()->assertJsonPath('record.public_code', $this->myEntity->public_code);
    }

    public function test_a_place_created_through_the_api_comes_back_with_its_code(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $response = $this->postJson(self::BASE.'/distribution-places', [
            'entity_id' => $this->myEntity->id,
            'name' => 'مدرسة النور',
        ])->assertCreated();

        $code = $response->json('record.public_code');
        $this->assertTrue(PublicCode::isValid($code), 'creation did not return a valid code');
        $this->assertSame($code, DistributionPlace::query()->where('name', 'مدرسة النور')->value('public_code'));
    }

    public function test_a_legacy_place_awaiting_backfill_reports_a_null_code(): void
    {
        $pending = $this->placeFor($this->myEntity, 'مكان قديم');
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places/'.$pending->id)
            ->assertOk()
            ->assertJsonPath('record.public_code', null);
    }

    // -- the client cannot choose or change it --------------------------------

    public function test_a_chosen_code_in_the_create_payload_is_ignored(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $response = $this->postJson(self::BASE.'/distribution-places', [
            'entity_id' => $this->myEntity->id,
            'name' => 'مدرسة النور',
            'public_code' => 'AAAAAA',
        ])->assertCreated();

        $this->assertNotSame('AAAAAA', $response->json('record.public_code'));
        $this->assertTrue(PublicCode::isValid($response->json('record.public_code')));
        $this->assertDatabaseMissing('distribution_places', ['public_code' => 'AAAAAA']);
    }

    public function test_a_code_in_the_update_payload_is_ignored(): void
    {
        $issued = (string) $this->myPlace->public_code;
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson(self::BASE.'/distribution-places/'.$this->myPlace->id, [
            'name' => 'مدرسة النور',
            'public_code' => 'AAAAAA',
        ])->assertOk()->assertJsonPath('record.public_code', $issued);

        $this->assertSame($issued, $this->myPlace->fresh()->public_code);
    }

    public function test_renaming_does_not_change_the_code(): void
    {
        $issued = (string) $this->myPlace->public_code;
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson(self::BASE.'/distribution-places/'.$this->myPlace->id, ['name' => 'اسم آخر'])
            ->assertOk()
            ->assertJsonPath('record.name', 'اسم آخر')
            ->assertJsonPath('record.public_code', $issued);
    }

    public function test_deactivating_and_reactivating_does_not_change_the_code(): void
    {
        $issued = (string) $this->myPlace->public_code;
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson(self::BASE.'/distribution-places/'.$this->myPlace->id.'/status', ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('record.is_active', false)
            ->assertJsonPath('record.public_code', $issued);

        $this->postJson(self::BASE.'/distribution-places/'.$this->myPlace->id.'/status', ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('record.is_active', true)
            ->assertJsonPath('record.public_code', $issued);
    }

    public function test_there_is_no_rotation_endpoint(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        foreach (['/public-code', '/public-code/rotate', '/rotate-public-code'] as $suffix) {
            $this->postJson(self::BASE.'/distribution-places/'.$this->myPlace->id.$suffix, [])
                ->assertNotFound();
        }
    }

    // -- search ---------------------------------------------------------------

    public function test_an_exact_code_search_finds_the_place(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places?search='.$this->myPlace->public_code)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $this->myPlace->id);
    }

    public function test_a_code_search_is_case_insensitive_and_ignores_surrounding_space(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places?search='.urlencode('  '.strtolower((string) $this->myPlace->public_code).' '))
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $this->myPlace->id);
    }

    public function test_a_partial_code_is_not_an_exact_match(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places?search='.substr((string) $this->myPlace->public_code, 0, 4))
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }

    public function test_ordinary_name_search_still_works(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places?search='.urlencode('الزهور'))
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'مدرسة الزهور');
    }

    public function test_a_place_named_like_a_code_still_matches_by_name(): void
    {
        // The code branch is OR'd with the name branch, never instead of it.
        $named = $this->placeFor($this->myEntity, 'B29RHT');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->loginAs(User::ROLE_ADMIN);

        $this->get(self::BASE.'/distribution-places?search=B29RHT')
            ->assertOk()
            ->assertJsonFragment(['id' => $named->id]);
    }

    // -- scope: knowing a foreign code changes nothing -------------------------

    public function test_a_supervisor_sees_its_own_place_code(): void
    {
        $this->loginAsSupervisor();

        $this->get(self::BASE.'/distribution-places')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.public_code', $this->myPlace->public_code);
    }

    public function test_a_supervisor_creating_a_place_gets_a_server_issued_code(): void
    {
        $this->loginAsSupervisor();

        $response = $this->postJson(self::BASE.'/distribution-places', [
            'entity_id' => $this->myEntity->id,
            'name' => 'مدرسة النور',
            'public_code' => 'AAAAAA',
        ])->assertCreated();

        $this->assertTrue(PublicCode::isValid($response->json('record.public_code')));
        $this->assertNotSame('AAAAAA', $response->json('record.public_code'));
    }

    public function test_a_supervisor_searching_a_foreign_code_finds_nothing(): void
    {
        $this->loginAsSupervisor();

        $this->get(self::BASE.'/distribution-places?search='.$this->theirPlace->public_code)
            ->assertOk()
            ->assertJsonCount(0, 'items')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_a_foreign_code_search_is_indistinguishable_from_a_nonsense_search(): void
    {
        // No existence leak: same status, same shape, same counts. A scoped
        // actor cannot tell a real foreign code from an invented one.
        $this->loginAsSupervisor();

        $real = $this->get(self::BASE.'/distribution-places?search='.$this->theirPlace->public_code)->assertOk();
        $invented = $this->get(self::BASE.'/distribution-places?search=B29RHT')->assertOk();

        $this->assertSame($real->json('items'), $invented->json('items'));
        $this->assertSame($real->json('meta.total'), $invented->json('meta.total'));
        $this->assertSame($real->getStatusCode(), $invented->getStatusCode());
    }

    public function test_a_supervisor_cannot_open_a_foreign_place_by_id(): void
    {
        $this->loginAsSupervisor();

        $this->get(self::BASE.'/distribution-places/'.$this->theirPlace->id)
            ->assertNotFound()
            ->assertJsonPath('code', 'target_not_found');
    }

    public function test_a_supervisor_cannot_change_a_foreign_place_it_knows_the_code_of(): void
    {
        // The strongest form of the rule: the actor holds the correct code and
        // still gets nothing. Resolution never happened; authorisation did.
        $foreignCode = (string) $this->theirPlace->public_code;
        $this->loginAsSupervisor();

        $this->patchJson(self::BASE.'/distribution-places/'.$this->theirPlace->id, ['name' => 'اختطاف'])
            ->assertStatus(403);

        $this->assertSame('مركز الفرات', $this->theirPlace->fresh()->name);
        $this->assertSame($foreignCode, $this->theirPlace->fresh()->public_code);
    }

    public function test_a_disabled_supervisor_sees_no_codes_at_all(): void
    {
        $supervisor = $this->loginAsSupervisor();
        $supervisor->forceFill(['disabled_at' => now()])->save();

        $this->get(self::BASE.'/distribution-places')->assertStatus(403);
    }

    // -- roles with no place-code surface -------------------------------------

    public function test_billing_cannot_reach_the_hierarchy_at_all(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->get(self::BASE.'/distribution-places')->assertStatus(403);
        $this->get(self::BASE.'/distribution-places/'.$this->myPlace->id)->assertStatus(403);
        $this->get(self::BASE.'/entities/'.$this->myEntity->id)->assertStatus(403);
    }

    public function test_a_sender_cannot_enumerate_place_codes(): void
    {
        // A sender already holds `starlink-accounts.view`, so it can read the
        // hierarchy list. That predates this phase and is not widened here —
        // but the code is withheld, key and all. Publishing it to every sender
        // would create precisely the global place-code API this phase is not
        // supposed to build.
        $this->loginAs(User::ROLE_SENDER);

        $list = $this->get(self::BASE.'/distribution-places')->assertOk();
        $this->assertNotSame([], $list->json('items'), 'the fixture should contain places');
        foreach ($list->json('items') as $item) {
            $this->assertArrayNotHasKey('public_code', $item);
        }
        $this->assertStringNotContainsString((string) $this->myPlace->public_code, $list->getContent() ?: '');

        $detail = $this->get(self::BASE.'/distribution-places/'.$this->myPlace->id)->assertOk();
        $this->assertArrayNotHasKey('public_code', $detail->json('record'));

        $child = $this->get(self::BASE.'/entities/'.$this->myEntity->id)->assertOk();
        $this->assertArrayNotHasKey('public_code', $child->json('children.0'));
    }

    public function test_a_sender_searching_an_exact_code_learns_nothing_it_did_not_already_see(): void
    {
        // The search itself is not denied — the list was already readable. What
        // matters is that no response tells the sender which place holds which
        // code, so nothing here is a code-to-place oracle.
        $this->loginAs(User::ROLE_SENDER);

        $response = $this->get(self::BASE.'/distribution-places?search='.$this->myPlace->public_code)->assertOk();

        $this->assertStringNotContainsString((string) $this->myPlace->public_code, $response->getContent() ?: '');
        foreach ($response->json('items') as $item) {
            $this->assertArrayNotHasKey('public_code', $item);
        }
    }

    public function test_an_employee_sees_codes_because_it_already_sees_every_account(): void
    {
        // Consistency with the full account export, which now carries the code
        // for the same reason: an employee already sees every row.
        $this->loginAs(User::ROLE_EMPLOYEE);

        $this->get(self::BASE.'/distribution-places')
            ->assertOk()
            ->assertJsonPath('items.0.public_code', $this->myPlace->public_code);
    }

    public function test_no_public_code_endpoint_answers_without_a_session(): void
    {
        // There is no unauthenticated resolution surface, by design. Phase 6
        // will resolve codes behind the same authorisation everything else has.
        $this->get(self::BASE.'/distribution-places?search='.$this->myPlace->public_code)
            ->assertStatus(401);
    }

    // -- no leakage into unrelated surfaces ------------------------------------

    public function test_the_billing_request_projection_carries_no_place_code(): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
        ])->save();

        $this->loginAs(User::ROLE_BILLING);
        $response = $this->get('/api/platform/requests');

        // Billing may or may not have a request in this fixture; either way its
        // payload must never contain a place code.
        if ($response->getStatusCode() === 200) {
            $this->assertStringNotContainsString(
                (string) $this->myPlace->public_code,
                $response->getContent() ?: '',
            );
        } else {
            $this->assertSame(403, $response->getStatusCode());
        }
    }

    public function test_the_hierarchy_option_pickers_do_not_expose_codes(): void
    {
        // The option endpoints feed account forms and are readable by anyone
        // who can view accounts. They stay a name picker.
        $this->loginAs(User::ROLE_ADMIN);

        $response = $this->get('/api/accounts/master-data/distribution-places/options?entity_id='.$this->myEntity->id)
            ->assertOk();

        $this->assertStringNotContainsString((string) $this->myPlace->public_code, $response->getContent() ?: '');
    }

    public function test_no_code_reaches_the_audit_trail(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $this->postJson(self::BASE.'/distribution-places', [
            'entity_id' => $this->myEntity->id, 'name' => 'مدرسة النور',
        ])->assertCreated();

        $created = (string) DistributionPlace::query()->where('name', 'مدرسة النور')->value('public_code');
        $trail = (string) DB::table('audit_events')->pluck('metadata')->implode(' ');

        $this->assertNotSame('', $created);
        $this->assertStringNotContainsString($created, $trail);
    }

    // -- helpers --------------------------------------------------------------

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function loginAsSupervisor(): User
    {
        $user = $this->loginAs(User::ROLE_CLASSIFICATION_SUPERVISOR);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));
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
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
