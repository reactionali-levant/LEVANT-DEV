<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\MasterDataQueryService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may resolve a Distribution Place *by its code*, as opposed to who may
 * merely read one.
 *
 * These are two different questions, and answering only the second is what went
 * wrong the first time. Omitting `public_code` from the response hid the value
 * but left the lookup intact: a caller could submit a six-character code and get
 * back the single place that held it, complete with its name. The field was
 * hidden; the mapping was not. That is a code-resolution oracle, and hiding the
 * field is no defence against it.
 *
 * So the tests below never assert "the code is absent from the payload" on its
 * own. Each one compares a **known** code against an **unknown** one and
 * requires the two responses to be indistinguishable — same status, same items,
 * same total, same pagination. If the column had touched the SQL, the two would
 * differ, whatever the serializer chose to print.
 *
 * Every place here is named so that its name does *not* contain its own code,
 * which is what makes an empty result attributable to the query rather than to
 * a coincidental name match.
 */
final class DistributionPlacePublicCodeSearchAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/accounts/master-data/admin';

    /** A well-formed code that no place holds. The control in every comparison. */
    private const UNKNOWN_CODE = 'B29RHT';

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

        // Arabic names, so no name can accidentally contain a Latin code.
        $this->myPlace = $this->placeFor($this->myEntity, 'مدرسة الزهور');
        $this->theirPlace = $this->placeFor($this->theirEntity, 'مركز الفرات');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
        $this->theirPlace = $this->theirPlace->fresh();

        foreach ([$this->myPlace, $this->theirPlace] as $place) {
            $this->assertStringNotContainsString(
                (string) $place->public_code,
                (string) $place->name,
                'a fixture name contains its own code, which would make an empty result meaningless',
            );
        }
    }

    // -- sender: the oracle must not exist ------------------------------------

    public function test_a_sender_searching_its_own_places_code_gets_nothing(): void
    {
        // The sender can see this place in an unfiltered list. What it must not
        // be able to do is get *from the code* to the place.
        $this->loginAs(User::ROLE_SENDER);

        $response = $this->searchPlaces((string) $this->myPlace->public_code)->assertOk();

        $this->assertSame([], $response->json('items'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    public function test_a_sender_searching_a_foreign_places_code_gets_nothing(): void
    {
        $this->loginAs(User::ROLE_SENDER);

        $response = $this->searchPlaces((string) $this->theirPlace->public_code)->assertOk();

        $this->assertSame([], $response->json('items'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    public function test_for_a_sender_a_known_code_is_indistinguishable_from_an_unknown_one(): void
    {
        // The load-bearing assertion of this whole file. Three searches — a code
        // that exists and the sender can otherwise see, a code that exists in
        // another classification, and a code that exists nowhere — must produce
        // byte-identical responses. Nothing in status, rows, totals or paging
        // can tell them apart, so there is nothing to learn by trying.
        $this->loginAs(User::ROLE_SENDER);

        $own = $this->searchPlaces((string) $this->myPlace->public_code);
        $foreign = $this->searchPlaces((string) $this->theirPlace->public_code);
        $unknown = $this->searchPlaces(self::UNKNOWN_CODE);

        $this->assertSame($own->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($foreign->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($own->json('items'), $unknown->json('items'));
        $this->assertSame($foreign->json('items'), $unknown->json('items'));
        $this->assertSame($own->json('meta'), $unknown->json('meta'));
        $this->assertSame($foreign->json('meta'), $unknown->json('meta'));

        // And the whole body, not just the parts named above — so a field added
        // later cannot quietly become the channel.
        $this->assertSame($own->getContent(), $unknown->getContent());
        $this->assertSame($foreign->getContent(), $unknown->getContent());
    }

    public function test_no_code_appears_in_any_sender_search_response(): void
    {
        $this->loginAs(User::ROLE_SENDER);

        foreach ([
            (string) $this->myPlace->public_code,
            (string) $this->theirPlace->public_code,
            self::UNKNOWN_CODE,
            'الزهور',
            '',
        ] as $term) {
            $body = $this->searchPlaces($term)->assertOk()->getContent() ?: '';
            $this->assertStringNotContainsString((string) $this->myPlace->public_code, $body);
            $this->assertStringNotContainsString((string) $this->theirPlace->public_code, $body);
        }
    }

    public function test_a_senders_ordinary_name_search_is_unaffected(): void
    {
        // The correction withholds a lookup, not a feature. Name search must
        // work exactly as it did, or this would be a regression dressed up as a
        // fix.
        $this->loginAs(User::ROLE_SENDER);

        $byName = $this->searchPlaces('الزهور')->assertOk();
        $this->assertCount(1, $byName->json('items'));
        $this->assertSame($this->myPlace->id, $byName->json('items.0.id'));
        $this->assertSame('مدرسة الزهور', $byName->json('items.0.name'));

        $unfiltered = $this->get(self::BASE.'/distribution-places')->assertOk();
        $this->assertSame(2, $unfiltered->json('meta.total'), 'the sender still sees the list it always saw');
    }

    public function test_a_place_whose_name_is_a_code_still_matches_a_sender_by_name(): void
    {
        // The one case where a sender legitimately gets a hit for something
        // that looks like a code: the text is genuinely in the visible name.
        // That is a name match, and it must keep working.
        $named = $this->placeFor($this->myEntity, self::UNKNOWN_CODE);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->loginAs(User::ROLE_SENDER);

        $response = $this->searchPlaces(self::UNKNOWN_CODE)->assertOk();

        $this->assertSame([$named->id], array_column((array) $response->json('items'), 'id'));
        $this->assertStringNotContainsString(
            (string) $named->fresh()->public_code,
            $response->getContent() ?: '',
            'the code still must not be printed',
        );
    }

    public function test_a_sender_still_sees_no_code_key_on_list_detail_or_child_rows(): void
    {
        $this->loginAs(User::ROLE_SENDER);

        foreach ($this->get(self::BASE.'/distribution-places')->assertOk()->json('items') as $item) {
            $this->assertArrayNotHasKey('public_code', $item);
        }
        $this->assertArrayNotHasKey(
            'public_code',
            $this->get(self::BASE.'/distribution-places/'.$this->myPlace->id)->assertOk()->json('record'),
        );
        $this->assertArrayNotHasKey(
            'public_code',
            $this->get(self::BASE.'/entities/'.$this->myEntity->id)->assertOk()->json('children.0'),
        );
    }

    // -- classification supervisor --------------------------------------------

    public function test_a_supervisor_resolves_a_code_inside_its_own_classification(): void
    {
        $this->loginAsSupervisor();

        $response = $this->searchPlaces((string) $this->myPlace->public_code)->assertOk();

        $this->assertCount(1, $response->json('items'));
        $this->assertSame($this->myPlace->id, $response->json('items.0.id'));
        $this->assertSame($this->myPlace->public_code, $response->json('items.0.public_code'));
    }

    public function test_a_supervisor_searching_a_foreign_code_gets_the_unknown_code_answer(): void
    {
        // Authorised to search by code, still confined to its own branch. The
        // scope filter runs regardless of the lookup, so a correct foreign code
        // is worth exactly as much as an invented one.
        $this->loginAsSupervisor();

        $foreign = $this->searchPlaces((string) $this->theirPlace->public_code);
        $unknown = $this->searchPlaces(self::UNKNOWN_CODE);

        $this->assertSame($foreign->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($foreign->getContent(), $unknown->getContent());
        $this->assertSame([], $foreign->json('items'));
        $this->assertSame(0, $foreign->json('meta.total'));
    }

    public function test_no_foreign_name_or_code_reaches_a_supervisor_search(): void
    {
        $this->loginAsSupervisor();

        $body = $this->searchPlaces((string) $this->theirPlace->public_code)->assertOk()->getContent() ?: '';

        $this->assertStringNotContainsString('مركز الفرات', $body);
        $this->assertStringNotContainsString((string) $this->theirPlace->public_code, $body);
        $this->assertStringNotContainsString('شركة الفرات', $body);
    }

    public function test_a_supervisors_scope_comes_from_its_assignment_not_the_request(): void
    {
        $this->loginAsSupervisor();

        // Asking for the other classification explicitly changes nothing: the
        // bound id overwrites the query string.
        $response = $this->get(
            self::BASE.'/distribution-places?classification_id='.$this->theirs->id
            .'&search='.$this->theirPlace->public_code,
        )->assertOk();

        $this->assertSame([], $response->json('items'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    public function test_a_supervisors_ordinary_name_search_still_works(): void
    {
        $this->loginAsSupervisor();

        $response = $this->searchPlaces('الزهور')->assertOk();

        $this->assertCount(1, $response->json('items'));
        $this->assertSame($this->myPlace->id, $response->json('items.0.id'));
    }

    // -- admin and employee ---------------------------------------------------

    /**
     * @param  'admin'|'employee'  $role
     */
    #[DataProvider('globalCodeReaders')]
    public function test_a_global_code_reader_resolves_any_code(string $role): void
    {
        $this->loginAs($role);

        foreach ([$this->myPlace, $this->theirPlace] as $place) {
            $response = $this->searchPlaces((string) $place->public_code)->assertOk();

            $this->assertCount(1, $response->json('items'), "[{$role}] could not resolve a code");
            $this->assertSame($place->id, $response->json('items.0.id'));
            $this->assertSame($place->public_code, $response->json('items.0.public_code'));
        }
    }

    /** @return array<string,array{string}> */
    public static function globalCodeReaders(): array
    {
        return [
            // Admin holds master-data.distribution-places.manage.
            'admin' => [User::ROLE_ADMIN],
            // Employee holds starlink-accounts.view.all — it already sees every
            // account and already exports the code in the full account file.
            'employee' => [User::ROLE_EMPLOYEE],
        ];
    }

    #[DataProvider('globalCodeReaders')]
    public function test_a_global_code_reader_keeps_ordinary_name_search(string $role): void
    {
        $this->loginAs($role);

        $response = $this->searchPlaces('الزهور')->assertOk();

        $this->assertCount(1, $response->json('items'));
        $this->assertSame($this->myPlace->id, $response->json('items.0.id'));
    }

    #[DataProvider('globalCodeReaders')]
    public function test_a_partial_or_malformed_code_is_only_ever_a_name_search(string $role): void
    {
        $this->loginAs($role);
        $code = (string) $this->myPlace->public_code;

        foreach ([
            substr($code, 0, 4),          // partial
            substr($code, 0, 3).' '.substr($code, 3), // internal space
            strtolower($code).'x',        // wrong length
            str_replace(substr($code, 0, 1), '0', $code), // ambiguous character
        ] as $term) {
            $response = $this->searchPlaces($term)->assertOk();
            $this->assertSame([], $response->json('items'), "[{$term}] resolved as a code");
        }
    }

    public function test_case_and_padding_are_still_normalised_for_an_authorised_reader(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $code = (string) $this->myPlace->public_code;

        foreach ([strtolower($code), '  '.$code.' ', strtoupper($code)] as $term) {
            $response = $this->get(self::BASE.'/distribution-places?search='.urlencode($term))->assertOk();
            $this->assertSame($this->myPlace->id, $response->json('items.0.id'), "[{$term}] did not resolve");
        }
    }

    // -- denied callers -------------------------------------------------------

    public function test_billing_is_denied_before_any_search_runs(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->searchPlaces((string) $this->myPlace->public_code)->assertStatus(403);
        $this->searchPlaces(self::UNKNOWN_CODE)->assertStatus(403);
    }

    public function test_an_unauthenticated_caller_is_denied(): void
    {
        $this->searchPlaces((string) $this->myPlace->public_code)->assertStatus(401);
    }

    public function test_a_disabled_supervisor_can_no_longer_resolve_a_code_it_could_before(): void
    {
        $supervisor = $this->loginAsSupervisor();
        $this->searchPlaces((string) $this->myPlace->public_code)->assertOk();

        $supervisor->forceFill(['disabled_at' => now()])->save();

        $this->searchPlaces((string) $this->myPlace->public_code)->assertStatus(403);
    }

    // -- the boundary itself ---------------------------------------------------

    public function test_the_client_cannot_switch_code_search_on(): void
    {
        // Authorisation is a typed argument the controller supplies from the
        // actor. It is not a filter key, so none of these reach the query — and
        // `validate()` has already dropped every key it does not declare.
        $this->loginAs(User::ROLE_SENDER);
        $code = (string) $this->myPlace->public_code;

        foreach ([
            'search_public_code=true',
            'include_codes=true',
            'can_read_codes=true',
            'may_read_public_codes=1',
            'mayReadPublicCodes=1',
            'public_code='.$code,
            'role=admin',
            'capabilities[can_read_codes]=true',
        ] as $attempt) {
            $response = $this->get(self::BASE.'/distribution-places?search='.$code.'&'.$attempt);

            $this->assertSame(200, $response->getStatusCode(), "[{$attempt}] changed the status");
            $this->assertSame([], $response->json('items'), "[{$attempt}] enabled code search");
            $this->assertStringNotContainsString($code, $response->getContent() ?: '');
        }
    }

    public function test_a_post_body_cannot_switch_code_search_on_either(): void
    {
        $this->loginAs(User::ROLE_SENDER);
        $code = (string) $this->myPlace->public_code;

        // The list is a GET; Laravel still merges a JSON body into the input
        // bag, so the same keys are worth refusing from there too.
        $response = $this->json('GET', self::BASE.'/distribution-places', [
            'search' => $code,
            'may_read_public_codes' => true,
            'include_codes' => true,
        ]);

        $response->assertOk();
        $this->assertSame([], $response->json('items'));
        $this->assertStringNotContainsString($code, $response->getContent() ?: '');
    }

    public function test_the_query_service_fails_closed_by_default(): void
    {
        // Anything that calls paginate() without deciding gets the safe answer.
        $page = app(MasterDataQueryService::class)
            ->paginate('distribution-places', ['search' => (string) $this->myPlace->public_code]);

        $this->assertSame(0, $page->total(), 'code search is on by default');
    }

    /**
     * The defect was that reading a code and resolving one were decided
     * separately, so a role could be denied the first and keep the second.
     * Now one boolean governs both, and this asserts them together: a role that
     * cannot read a code must not resolve one, and a role that can read one
     * must be able to.
     */
    #[DataProvider('readAndSearchAgree')]
    public function test_the_same_boolean_governs_reading_and_searching(string $role, bool $expected): void
    {
        $this->loginAs($role);

        $items = (array) $this->searchPlaces((string) $this->myPlace->public_code)->assertOk()->json('items');

        $resolved = $items !== [];
        $readable = $resolved && array_key_exists('public_code', (array) $items[0]);

        $this->assertSame($expected, $resolved, "[{$role}] resolve-by-code");
        $this->assertSame($expected, $readable, "[{$role}] read-the-code");
    }

    /** @return array<string,array{string,bool}> */
    public static function readAndSearchAgree(): array
    {
        return [
            'admin may do both' => [User::ROLE_ADMIN, true],
            'employee may do both' => [User::ROLE_EMPLOYEE, true],
            'sender may do neither' => [User::ROLE_SENDER, false],
        ];
    }

    // -- helpers --------------------------------------------------------------

    private function searchPlaces(string $term): TestResponse
    {
        return $this->get(self::BASE.'/distribution-places?search='.urlencode($term));
    }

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
