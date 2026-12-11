<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * The gate in front of every operations route.
 *
 * The unified extension can do things the code helper never could — it
 * allocates a billing mailbox and it sends a report through our Telegram
 * credential — so "the extension is paired" stops being sufficient
 * authorization. Two gates, and both have to hold:
 *
 *  1. the bearer token carries `module.starlink.operations`, which the code
 *     ability is never allowed to stand in for;
 *  2. the person that token acts as holds `starlink-operations.use` AND
 *     resolves the target account through `AccountScopeResolver`.
 *
 * The second gate is the one worth being careful about. A token ability says
 * what a *device* may attempt; it says nothing about which accounts its owner
 * may touch, and "has an operations token" must never come to mean "may
 * operate every Starlink account".
 */
final class OperationsBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // See the note in OpsReportRelayTest: the limiter key is the user id,
        // and ids restart while the cache does not.
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
    }

    private const CAPABILITIES = '/api/starlink/operations/capabilities';

    private const RESERVE = '/api/starlink/billing-account/reservations';

    private static int $sequence = 0;

    // ---- ability gate --------------------------------------------------------

    public function test_no_bearer_token_is_refused(): void
    {
        $this->postJson(self::RESERVE, ['account_number' => '1036', 'billing_day' => 2])
            ->assertStatus(401)
            ->assertJsonPath('code', 'token_missing');
    }

    public function test_an_expired_token_is_refused(): void
    {
        $user = $this->operator();
        $token = $user->createToken('t', ['module.starlink.operations'], now()->subDay());

        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(401)
            ->assertJsonPath('code', 'token_expired');
    }

    public function test_a_revoked_token_is_refused(): void
    {
        $user = $this->operator();
        $token = $user->createToken('t', ['module.starlink.operations'], now()->addDay());
        PersonalAccessToken::query()->whereKey($token->accessToken->getKey())->delete();

        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(401)
            ->assertJsonPath('code', 'token_missing');
    }

    public function test_a_legacy_code_only_token_cannot_reserve_billing(): void
    {
        /*
         * The whole point of a second ability. Every extension in the field
         * today holds a code-only token, and the operations routes must not
         * treat it as an operations token just because it is a valid one.
         */
        $user = $this->operator();
        $this->account('1036', $user);
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(403)
            ->assertJsonPath('code', 'token_legacy');
    }

    public function test_a_legacy_code_only_token_cannot_send_an_ops_report(): void
    {
        $user = $this->operator();
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/report', ['message' => 'تقرير'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'token_legacy');
    }

    public function test_the_code_endpoint_still_works_for_a_legacy_token(): void
    {
        // The upgrade must not break what people already rely on: a code-only
        // token keeps fetching codes exactly as before.
        $user = $this->operator();
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $response = $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/latest-code', ['account' => 'nobody']);

        $this->assertNotSame(403, $response->status(), 'a legacy token lost code access');
        $this->assertNotSame(401, $response->status());
    }

    // ---- user gate -----------------------------------------------------------

    public function test_an_operations_token_still_needs_the_user_permission(): void
    {
        /*
         * A supervisor can hold a paired device. They file requests; they do
         * not operate Starlink. Even holding a token that carries the ability
         * — which pairing would not have given them, but which a hand-issued
         * token could — the person gate refuses.
         */
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->account('1036', $user);
        $token = $user->createToken('t', ['module.starlink.operations'], now()->addDay());

        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_provider_product_capture_uses_the_operations_gate_and_stores_no_price(): void
    {
        $user = $this->operator();
        $token = $user->createToken('catalog-read', ['module.starlink.operations'], now()->addDay());

        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', [
                'products' => [[
                    'product_id' => 'gr-consumer-subscription-roam-100-0526',
                    'name' => 'Roam 100 GB',
                    'description' => 'Roam 100 GB plan',
                    'currency' => 'EUR',
                ], [
                    'product_id' => 'gr-new-plan-0527',
                    'name' => 'New plan',
                    'description' => 'An unconfirmed new provider product',
                ]],
            ])
            ->assertOk()->assertJsonPath('captured', 2);

        $this->assertDatabaseHas('provider_products', [
            'product_id' => 'gr-consumer-subscription-roam-100-0526',
            'region_code' => 'GR',
            'product_type' => 'subscription_plan',
            'currency' => 'EUR',
            'display_name' => 'Roam 100 GB',
            'reference_price_minor' => null,
            'reference_price_tax_excl_minor' => null,
        ]);
        $this->assertDatabaseHas('provider_products', [
            'product_id' => 'gr-new-plan-0527',
            'region_code' => 'GR',
            'product_type' => 'unknown',
            'reference_price_minor' => null,
        ]);

        // A later read updates only provider facts. It cannot erase the
        // administrator's reviewed classification or silently promote another SKU.
        $reviewed = ProviderProduct::query()->where('product_id', 'gr-new-plan-0527')->firstOrFail();
        $reviewed->forceFill([
            'product_type' => 'subscription_plan', 'data_allowance_gb' => 200,
            'classified_by_user_id' => $user->id, 'classified_at' => now(),
        ])->save();
        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', [
                'products' => [[
                    'product_id' => 'gr-new-plan-0527', 'name' => 'New plan renamed',
                    'description' => 'Read-only provider description',
                ], [
                    'product_id' => 'gr-new-plan-0528', 'name' => 'Another new plan',
                ]],
            ])->assertOk();
        $this->assertDatabaseHas('provider_products', [
            'product_id' => 'gr-new-plan-0527', 'product_type' => 'subscription_plan',
            'data_allowance_gb' => 200, 'classified_by_user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('provider_products', [
            'product_id' => 'gr-new-plan-0528', 'product_type' => 'unknown',
            'classified_by_user_id' => null,
        ]);

        $this->assertDatabaseHas('audit_events', [
            'module' => 'accounts', 'action' => 'provider.products.catalog_captured', 'result' => 'success',
        ]);
    }

    /**
     * The ids M2049's read showed are typed on capture — base, recurring block,
     * top-up — and a block's size and role from the read are kept only as
     * evidence: an id the server does not recognise stays unknown whatever
     * role the page gave it.
     */
    public function test_priority_products_are_recognised_at_capture_and_block_facts_are_only_evidence(): void
    {
        $token = $this->operator()->createToken('catalog-read', ['module.starlink.operations'], now()->addDay());

        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', ['products' => [
                ['product_id' => 'cy-consumer-local-priority-terminal-access-fee', 'name' => 'Local Priority', 'currency' => 'EUR', 'data_role' => 'base'],
                ['product_id' => 'cy-consumer-local-priority-500gb-data-block', 'data_amount_bytes' => 500_000_000_000, 'data_role' => 'recurring_block'],
                ['product_id' => 'cy-consumer-local-priority-50gb-data-topup', 'data_amount_bytes' => 50_000_000_000, 'data_role' => 'top_up'],
                ['product_id' => 'cy-unseen-priority-1tb-data-block', 'data_amount_bytes' => 1_000_000_000_000, 'data_role' => 'recurring_block'],
            ]])
            ->assertOk()->assertJsonPath('captured', 4);

        $type = fn (string $id): string => ProviderProduct::query()->where('product_id', $id)->value('product_type');
        $this->assertSame(ProviderProduct::TYPE_DATA_BLOCK_BASE, $type('cy-consumer-local-priority-terminal-access-fee'));
        $this->assertSame(ProviderProduct::TYPE_DATA_BLOCK, $type('cy-consumer-local-priority-500gb-data-block'));
        $this->assertSame(ProviderProduct::TYPE_DATA_TOP_UP, $type('cy-consumer-local-priority-50gb-data-topup'));
        $unseen = ProviderProduct::query()->where('product_id', 'cy-unseen-priority-1tb-data-block')->firstOrFail();
        $this->assertSame(ProviderProduct::TYPE_UNKNOWN, $unseen->product_type, 'a page\'s role never types a product');
        $this->assertEquals(['data_amount_bytes' => 1_000_000_000_000, 'data_role' => 'recurring_block'], $unseen->metadata);
        $this->assertSame(1000, $unseen->blockSizeGb(), 'the read size is evidence for whoever classifies it');
        $this->assertNull(ProviderProduct::query()->where('product_id', 'cy-consumer-local-priority-terminal-access-fee')->value('reference_price_minor'));

        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', ['products' => [
                ['product_id' => 'cy-consumer-local-priority-500gb-data-block', 'data_role' => 'subscription'],
            ]])
            ->assertStatus(422);
    }

    /**
     * A recognised id holds the type a real read showed — over an earlier
     * capture's `unknown`, and over a classification a person made before the
     * server knew the id (no one may classify it any more, so this is the one
     * repair). Audited with what it was. An id the server does not recognise
     * keeps a person's classification.
     */
    public function test_a_recognised_capture_sets_the_recognised_type_and_audits_what_it_was(): void
    {
        $user = $this->operator();
        $token = $user->createToken('catalog-read', ['module.starlink.operations'], now()->addDay());
        ProviderProduct::create(['product_id' => 'cy-consumer-global-priority-terminal-access-fee', 'region_code' => 'CY', 'product_type' => 'unknown']);
        $reviewed = ProviderProduct::create(['product_id' => 'cy-consumer-global-priority-50gb-data-block', 'region_code' => 'CY', 'product_type' => 'unknown']);
        $reviewed->forceFill(['product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'data_allowance_gb' => 50, 'classified_by_user_id' => $user->id, 'classified_at' => now()])->save();
        $other = ProviderProduct::create(['product_id' => 'cy-unseen-plan', 'region_code' => 'CY', 'product_type' => 'unknown']);
        $other->forceFill(['product_type' => ProviderProduct::TYPE_ACCESS_FEE, 'classified_by_user_id' => $user->id, 'classified_at' => now()])->save();

        $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', ['products' => [
                ['product_id' => 'cy-consumer-global-priority-terminal-access-fee'],
                ['product_id' => 'cy-consumer-global-priority-50gb-data-block'],
                ['product_id' => 'cy-unseen-plan'],
            ]])->assertOk();

        $this->assertSame(ProviderProduct::TYPE_DATA_BLOCK_BASE, ProviderProduct::query()->where('product_id', 'cy-consumer-global-priority-terminal-access-fee')->value('product_type'));
        $this->assertSame(ProviderProduct::TYPE_DATA_BLOCK, $reviewed->fresh()->product_type, 'a Priority block stayed approved as a fixed plan');
        $this->assertFalse($reviewed->fresh()->isSubscriptionPlan());
        $this->assertSame(ProviderProduct::TYPE_ACCESS_FEE, $other->fresh()->product_type, 'a person\'s classification of an unrecognised id is kept');
        $audit = AuditEvent::query()->where('action', 'provider.products.catalog_captured')->latest('id')->firstOrFail();
        $this->assertContains(
            ['product_id' => 'cy-consumer-global-priority-50gb-data-block', 'region_code' => 'CY', 'from' => 'subscription_plan', 'to' => 'data_block'],
            $audit->metadata['recognized_type_set'],
        );
    }

    /**
     * A block's read size feeds the block rule's size check, so a later read
     * saying another size is kept as a conflict in the audit, never written
     * over the first.
     */
    public function test_a_conflicting_block_size_is_audited_and_never_overwrites_the_first(): void
    {
        $token = $this->operator()->createToken('catalog-read', ['module.starlink.operations'], now()->addDay());
        $capture = fn (int $bytes) => $this->withToken($token->plainTextToken)
            ->postJson('/api/starlink/operations/provider-products/catalog-capture', ['products' => [
                ['product_id' => 'cy-unseen-priority-1tb-data-block', 'data_amount_bytes' => $bytes, 'data_role' => 'recurring_block'],
            ]])->assertOk();

        $capture(1_000_000_000_000);
        $capture(1);

        $product = ProviderProduct::query()->where('product_id', 'cy-unseen-priority-1tb-data-block')->firstOrFail();
        $this->assertSame(1000, $product->blockSizeGb());
        $audit = AuditEvent::query()->where('action', 'provider.products.catalog_captured')->latest('id')->firstOrFail();
        $this->assertSame([['product_id' => 'cy-unseen-priority-1tb-data-block', 'key' => 'data_amount_bytes', 'kept' => 1_000_000_000_000, 'read' => 1]], $audit->metadata['evidence_conflicts']);
    }

    /**
     * The Extension rule: an operator reaches every account.
     *
     * This asserted the opposite — that an account outside the operator's
     * website scope answered `account_not_matched`, like one that did not
     * exist. The owner ruled (2026-09-26) that `starlink-operations.use` means
     * every Starlink account through the Extension, independent of the website
     * scope, and `OperationsAuthorizer` now says so. What survives: an account
     * that does not exist is still `account_not_matched`, and the permission
     * is still the whole gate — see the next test.
     */
    public function test_an_account_outside_the_website_scope_is_operated_through_the_extension(): void
    {
        $mine = $this->scopedOperator();
        $foreign = $this->account('4242', $this->operator());

        $token = $mine->createToken('t', ['module.starlink.operations'], now()->addDay());

        $this->reserveWith($token->plainTextToken, '4242', 2)
            ->assertStatus(201)
            ->assertJsonPath('outcome', 'reserved');
        $this->reserveWith($token->plainTextToken, '999999', 2)
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');

        // The website scope is untouched: the same person still cannot see it.
        $this->assertFalse(
            app(AccountScopeResolver::class)->apply(StarlinkAccount::query()->whereKey($foreign->id), $mine)->exists(),
            'operating an account widened the website scope',
        );
    }

    public function test_a_generic_scope_never_rescues_a_missing_operations_permission(): void
    {
        // The account is inside this person's website scope; the Extension
        // permission is withheld by name. No operation.
        $user = $this->operator();
        $this->account('1036', $user);
        $this->denyOperations($user);
        $token = $user->createToken('t', ['module.starlink.operations'], now()->addDay());

        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_a_disabled_user_is_refused(): void
    {
        $user = $this->operator();
        $this->account('1036', $user);
        $token = $user->createToken('t', ['module.starlink.operations'], now()->addDay());
        $user->forceFill(['disabled_at' => now()])->saveQuietly();

        // Refused at the token gate since RequireTokenAbility checks the
        // owner (401 account_disabled); the service's own disabled check stays
        // behind it as defence in depth.
        $this->reserveWith($token->plainTextToken, '1036', 2)
            ->assertStatus(401)->assertJsonPath('code', 'account_disabled');
    }

    // ---- capabilities --------------------------------------------------------

    public function test_capabilities_tells_a_legacy_token_that_it_must_reconnect(): void
    {
        /*
         * The UX this exists for. Without it the operations menu would have to
         * discover a legacy token by attempting a write and failing, which is
         * the worst moment to find out.
         */
        $user = $this->operator();
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $this->withToken($token->plainTextToken)->getJson(self::CAPABILITIES)
            ->assertOk()
            ->assertJson([
                'code_request' => true,
                'operations' => false,
                'operations_eligible' => true,
                'reconnect_required' => true,
            ]);
    }

    public function test_capabilities_reports_a_current_token_as_ready(): void
    {
        $user = $this->operator();
        $token = $user->createToken('t', [
            PairingService::TOKEN_ABILITY,
            'module.starlink.operations',
        ], now()->addDay());

        $this->withToken($token->plainTextToken)->getJson(self::CAPABILITIES)
            ->assertOk()
            ->assertJson([
                'operations' => true,
                'operations_eligible' => true,
                'reconnect_required' => false,
            ])
            ->assertJsonPath('capacity', 75);
    }

    public function test_capabilities_never_returns_a_token_value(): void
    {
        $user = $this->operator();
        $plain = $user->createToken('t', [PairingService::TOKEN_ABILITY], now()->addDay())->plainTextToken;

        $body = (string) $this->withToken($plain)->getJson(self::CAPABILITIES)->getContent();

        $this->assertStringNotContainsString($plain, $body);
        $this->assertStringNotContainsString(explode('|', $plain)[1] ?? 'x', $body);
    }

    public function test_an_ineligible_user_is_told_they_are_not_eligible(): void
    {
        // Not "reconnect required" — reconnecting would change nothing, and
        // telling them to try would be a loop.
        $user = $this->user(User::ROLE_SENDER);
        $token = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $this->withToken($token->plainTextToken)->getJson(self::CAPABILITIES)
            ->assertOk()
            ->assertJson([
                'operations' => false,
                'operations_eligible' => false,
                'reconnect_required' => false,
            ]);
    }

    // ---- pairing -------------------------------------------------------------

    public function test_pairing_gives_an_eligible_user_both_abilities(): void
    {
        $user = $this->operator();
        $code = app(PairingService::class)->start($user)['code'];

        $token = app(PairingService::class)->exchange($code, 'Chrome', '127.0.0.1');

        $this->assertNotNull($token);
        $this->assertSame(
            [PairingService::TOKEN_ABILITY, PairingService::OPERATIONS_ABILITY],
            $token->accessToken->abilities,
        );
    }

    public function test_pairing_gives_an_ineligible_user_the_code_ability_only(): void
    {
        /*
         * A sender pairs and gets exactly the token they get today. Eligibility
         * is decided at mint time from the person's own permissions, so an
         * ability nobody may use is never issued in the first place.
         */
        $user = $this->user(User::ROLE_SENDER);
        $code = app(PairingService::class)->start($user)['code'];

        $token = app(PairingService::class)->exchange($code, 'Chrome', '127.0.0.1');

        $this->assertNotNull($token);
        $this->assertSame([PairingService::TOKEN_ABILITY], $token->accessToken->abilities);
    }

    public function test_re_pairing_after_the_upgrade_produces_an_operations_token(): void
    {
        // The documented migration path: the old token stays valid for codes,
        // and a fresh pairing is what grants operations. Nothing upgrades a
        // token in place.
        $user = $this->operator();
        $legacy = $user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay());

        $code = app(PairingService::class)->start($user)['code'];
        $fresh = app(PairingService::class)->exchange($code, 'Chrome', '127.0.0.1');

        $this->assertNotNull($fresh);
        $this->assertContains(PairingService::OPERATIONS_ABILITY, $fresh->accessToken->abilities);
        $this->assertNotNull(
            PersonalAccessToken::query()->whereKey($legacy->accessToken->getKey())->first(),
            'the upgrade deleted an existing token',
        );
    }

    // ---- helpers -------------------------------------------------------------

    private function reserveWith(string $token, string $number, int $day): TestResponse
    {
        return $this->withToken($token)
            ->postJson(self::RESERVE, [
                'dish_serial_number' => $this->serialFor($number),
                'billing_day' => $day,
            ]);
    }

    private function denyOperations(User $user): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            [
                'user_id' => $user->id,
                'permission_id' => DB::table('platform_permissions')->where('key', PlatformPermissionService::STARLINK_OPERATIONS_USE)->value('id'),
            ],
            ['effect' => PlatformPermissionService::EFFECT_DENY, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->saveQuietly();

        return $user->fresh();
    }

    /** An internal operator: role `employee`, global account visibility. */
    private function operator(): User
    {
        return $this->user(User::ROLE_EMPLOYEE);
    }

    /** An operator whose scope is one branch, so a foreign account is out of reach. */
    private function scopedOperator(): User
    {
        $user = $this->user(User::ROLE_EMPLOYEE);

        // Take away the blanket view and give one grant, which is what a
        // narrowed employee looks like.
        app(PlatformPermissionService::class);
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', User::ROLE_EMPLOYEE)
            ->where('p.key', PlatformPermissionService::ACCOUNTS_VIEW_ALL)
            ->delete();

        $classification = Classification::create(['name' => 'شركة '.(++self::$sequence)]);
        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'granted_at' => now(),
            'granted_by_user_id' => $user->id,
        ])->save();

        return $user->fresh();
    }

    private function account(string $number, ?User $owner = null): StarlinkAccount
    {
        $classification = Classification::create(['name' => 'تصنيف '.(++self::$sequence)]);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع '.self::$sequence])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مركز '.self::$sequence])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        // Identity is the DEVICE now, so every fixture account carries one.
        $account->forceFill(['serial_number' => self::serial($account->id)])->saveQuietly();
        $account->forceFill([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    /**
     * A device serial for a fixture account, derived from its id so it is
     * unique without a counter.
     *
     * Identity moved from the provider's ACC to the physical device: an ACC
     * changes when a device is transferred, the dish does not. These suites
     * still speak in operational account numbers because that is what they are
     * about; `serialFor()` is the translation to what the API now takes.
     */
    private static function serial(int|string $id): string
    {
        return '4PBA'.str_pad((string) $id, 8, '0', STR_PAD_LEFT);
    }

    /** The serial of the account with this operational number. */
    private function serialFor(string $number): string
    {
        $account = StarlinkAccount::query()->where('account_number', $number)->first();

        // A number no fixture created resolves to nothing, which is what a test
        // asking about an unknown account wants.
        return $account?->serial_number ?? '4PBA99999999';
    }
}
