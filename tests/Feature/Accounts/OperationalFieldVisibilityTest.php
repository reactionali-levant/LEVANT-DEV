<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\TelegramAccountLookup\Services\AccountCardFormatter;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Service status, package and activation date — visible to every authorised
 * viewer, on the web and in Telegram.
 *
 * ## What the owner asked for
 *
 * A sender or a supervisor could see WHICH devices were theirs and not whether
 * one was running, on what plan, or since when. Every one of those questions
 * went to somebody holding a wider account.
 *
 * So all three are now in the restricted projection as well as the full one.
 * They are VISIBILITY, not authority: the service-status transition and every
 * edit route keep their own permission checks, and this file asserts the
 * financial boundary did not move an inch while they were added.
 *
 * ## The package is read, never guessed
 *
 * `starlink_accounts.package` is written by the activation workflow on a
 * successful activation. It is not derived from `financial_status`, from
 * billing, from a payment or from the latest request — those describe what
 * somebody PAID, and a plan is not a payment. An account activated before the
 * workflow recorded one carries null, which the API renders as a dash rather
 * than guessing at.
 *
 * The lookup CARDS add one fallback (owner, 2026-10-14): a known `package`
 * first; only without one, the 65 / 130 plan value Provider Sync writes, read
 * strictly; then the dash — only the name, never the amount.
 */
final class OperationalFieldVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);

        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'فرع الشمال',
        ])->save();

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->entity = $this->entity->fresh();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
            'package' => AccountPackage::UNLIMITED,
            'activated_at' => now()->subMonths(2),
            // The fields that must NOT follow them across the boundary.
            'financial_status' => 'FINSECRET',
            'financial_value_amount' => '65.00',
            'billing_account' => 'BILLSECRET',
            'ameen_code' => 'AMEENSECRET',
        ])->save();
        $this->account = $this->account->fresh();
    }

    // ---- the web API ----------------------------------------------------------

    /** @return array<string,array{0:string}> */
    public static function authorisedViewers(): array
    {
        return [
            'مشرف التصنيف' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'مرسل' => [User::ROLE_SENDER],
            'موظف' => [User::ROLE_EMPLOYEE],
            'مدير' => ['admin'],
        ];
    }

    #[DataProvider('authorisedViewers')]
    public function test_every_authorised_viewer_receives_the_three_fields(string $role): void
    {
        $row = $this->listAs($this->viewer($role))->assertOk()->json('items.0');

        foreach (['service_status', 'package', 'activated_at'] as $field) {
            $this->assertArrayHasKey($field, $row, "[{$role}] did not receive {$field}");
        }

        $this->assertSame('فعال', $row['service_status']);
        // The RAW stored value, not a label — a client filtering or exporting
        // needs a stable key.
        $this->assertSame('unlimited', $row['package']);
        $this->assertNotNull($row['activated_at']);
    }

    /** @return array<string,array{0:string}> */
    public static function scopedViewers(): array
    {
        return [
            'مشرف التصنيف' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'مرسل' => [User::ROLE_SENDER],
        ];
    }

    #[DataProvider('scopedViewers')]
    public function test_the_financial_boundary_did_not_move(string $role): void
    {
        /*
         * The control that makes the widening safe to read. Three operational
         * fields were added to this projection; a fourth arriving with them —
         * or the whole full resource being returned and trimmed — would satisfy
         * every assertion above and fail here.
         */
        $row = $this->listAs($this->viewer($role))->assertOk()->json('items.0');

        foreach ([
            'financial_status', 'financial_value_amount', 'financial_value',
            'billing_account', 'ameen_code',
            'allocation_status', 'allocation_order', 'availability_status',
            'inventory_service_status', 'reserved_at', 'row_color', 'origin',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $row, "[{$role}] received {$field}");
        }

        $encoded = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (['FINSECRET', 'BILLSECRET', 'AMEENSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $encoded);
        }
    }

    #[DataProvider('scopedViewers')]
    public function test_a_scoped_viewer_is_offered_the_three_columns(string $role): void
    {
        // A field present in the payload and absent from the column order is a
        // field nobody can see — the invariant `ColumnOrderMatchesPayloadTest`
        // exists for, checked here for the three that were added.
        $columns = app(AccountCapabilities::class)->columnOrder($this->viewer($role));

        foreach (['service_status', 'package', 'activated_at'] as $column) {
            $this->assertContains($column, $columns, "[{$role}] cannot render {$column}");
        }
    }

    public function test_the_full_table_offers_package_without_disturbing_parity(): void
    {
        /*
         * The Levant Link parity block reproduces a fixed historical column
         * order that an employee reads by position. `package` belongs with the
         * activation fields it describes, so it goes after `activated_at` —
         * and the block above it must be byte-identical.
         */
        $columns = app(AccountCapabilities::class)->columnOrder($this->viewer('admin'));

        $this->assertContains('package', $columns);

        $activated = array_search('activated_at', $columns, true);
        $package = array_search('package', $columns, true);

        $this->assertIsInt($activated);
        $this->assertSame($activated + 1, $package, 'package is not beside the activation date');
    }

    // ---- Telegram --------------------------------------------------------------

    /** @return array<string,array{0:bool}> */
    public static function bothCards(): array
    {
        return ['البطاقة المختصرة' => [true], 'البطاقة الكاملة' => [false]];
    }

    #[DataProvider('bothCards')]
    public function test_both_lookup_cards_show_the_three_fields(bool $restricted): void
    {
        $card = app(AccountCardFormatter::class)->card($this->account, true, $restricted);

        foreach (['حالة الخدمة', 'الباقة', 'تاريخ التفعيل'] as $label) {
            $this->assertStringContainsString($label, $card, "the card has no {$label}");
        }

        /*
         * The recorded `unlimited` is a known package, so it is what the card
         * says — the synced 65 beside it is only the fallback for an account
         * with no known package (owner, 2026-10-14). The amount is never what
         * the card prints.
         */
        $this->assertStringContainsString('*الباقة*: غير محدود', $card);
        $this->assertDoesNotMatchRegularExpression('/(?<![0-9])65(?![0-9])/', $card);
        /*
         * The card is MarkdownV2, so a date renders as `2026\-07\-19`. Matched
         * in its escaped form rather than loosened to the year — the escaping
         * is part of what the bot actually sends, and a card that stopped
         * escaping would be a rendering bug worth failing on.
         */
        $escaped = str_replace('-', '\-', $this->account->activated_at->format('Y-m-d'));
        $this->assertStringContainsString($escaped, $card);
    }

    public function test_the_restricted_card_still_carries_nothing_financial(): void
    {
        // The card widened by two fields and by nothing else.
        $card = app(AccountCardFormatter::class)->card($this->account, true, true);

        foreach (['FINSECRET', 'BILLSECRET', 'AMEENSECRET', 'البيانات المالية'] as $secret) {
            $this->assertStringNotContainsString($secret, $card);
        }
    }

    // ---- the package label ------------------------------------------------------

    /** @return array<string,array{0:string|null,1:string}> */
    public static function packageLabels(): array
    {
        return [
            '100gb' => ['100gb', '100 GB'],
            'unlimited' => ['unlimited', 'غير محدود'],
            'null' => [null, '—'],
            'empty' => ['', '—'],
            'an unrecognised value' => ['roam-premium', '—'],
            'mixed case' => ['UNLIMITED', 'غير محدود'],
            'padded' => ['  100gb  ', '100 GB'],
        ];
    }

    #[DataProvider('packageLabels')]
    public function test_the_package_label(?string $stored, string $expected): void
    {
        $this->assertSame($expected, AccountPackage::label($stored));
    }

    public function test_an_unrecognised_value_is_never_echoed_back(): void
    {
        /*
         * A stray value from an import must not reach a customer card looking
         * like a plan we sell. It renders as unknown rather than as itself.
         */
        // No synced plan value either, so nothing names a plan: with one, the
        // card would fall back to it (DetailedLookupCardTest).
        $this->account->forceFill(['package' => 'ROAMSECRET', 'financial_value_amount' => null])->save();

        $card = app(AccountCardFormatter::class)->card($this->account->fresh(), true, true);

        $this->assertStringNotContainsString('ROAMSECRET', $card);
        // The row renders the label in bold, so the dash is asserted in the
        // shape the bot actually sends.
        $this->assertStringContainsString('*الباقة*: —', $card);
    }

    public function test_the_read_vocabulary_matches_what_the_workflow_writes(): void
    {
        /*
         * `ActivationPackage` is the WRITE side — the activation workflow picks
         * a package and stores its value. `AccountPackage` is the READ side and
         * lives in `Accounts` because the column does, so the lookup bot never
         * has to learn that the intake module exists.
         *
         * Two vocabularies for one column is exactly the thing that drifts, so
         * this pins them. A third package added to the workflow fails here
         * rather than rendering as a dash in production.
         */
        $written = array_map(fn (ActivationPackage $p): string => $p->value, ActivationPackage::cases());
        $read = array_keys(AccountPackage::all());

        sort($written);
        sort($read);

        $this->assertSame($written, $read, 'the workflow writes a package the account surfaces cannot name');
    }

    public function test_the_react_table_spells_the_labels_the_same_way(): void
    {
        /*
         * The one duplication that cannot be removed without shipping Arabic
         * from PHP into a React table. Pinned by reading the shipped source, so
         * a change to either spelling fails rather than leaving the page and
         * the bot disagreeing about what a plan is called.
         */
        $source = (string) file_get_contents(base_path('resources/js/components/accountColumns.tsx'));

        foreach (AccountPackage::all() as $stored => $label) {
            $this->assertStringContainsString("'{$stored}'", $source, "the table does not know `{$stored}`");
            $this->assertStringContainsString("'{$label}'", $source, "the table spells `{$stored}` differently");
        }
    }

    // ---- helpers ---------------------------------------------------------------

    private function viewer(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'@example.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill([
            'role' => $role === 'admin' ? User::ROLE_ADMIN : $role,
            'is_admin' => $role === 'admin',
        ])->save();

        /*
         * A scoped role reaches rows through a grant; admin and employee reach
         * them by permission and need none.
         *
         * The grant LEVEL differs by role and that is the platform's rule, not
         * a detail: a supervisor holds exactly one `classification_id` and a
         * sender holds `entity_id` grants. Giving a supervisor an entity grant
         * resolves to no scope at all.
         */
        if ($role === User::ROLE_CLASSIFICATION_SUPERVISOR) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id,
                'classification_id' => $this->classification->id,
                'granted_at' => now(),
            ])->save();
            app(AccountScopeResolver::class)->forget($user);
        } elseif ($role === User::ROLE_SENDER) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id,
                'entity_id' => $this->entity->id,
                'granted_at' => now(),
            ])->save();
            app(AccountScopeResolver::class)->forget($user);
        }

        return $user->fresh();
    }

    /**
     * The account list is a cookie-session SPA route behind fresh 2FA, not a
     * bearer surface — enrolled and verified the way every other test of this
     * page does it.
     */
    private function listAs(User $user): TestResponse
    {
        $svc = app(TwoFactorService::class);
        if (! $user->hasTwoFactorEnrolled()) {
            $payload = $svc->beginSetup($user);
            $svc->confirmSetup($user, $this->totpFor($payload['secret']));
        }

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time()])->withHeaders(['Referer' => 'http://localhost/']);

        return $this->getJson('/api/accounts/starlink-accounts');
    }

    /** `TotpService::codeFor()` — the same generator the challenge verifies. */
    private function totpFor(string $secret): string
    {
        return app(TotpService::class)->codeFor($secret);
    }
}
