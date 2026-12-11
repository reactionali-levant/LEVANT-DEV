<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The owner's detailed lookup card, end to end through the bot, for every
 * kind of reader.
 *
 * Each case carries both halves: the fields that must be there for this
 * reader, and the ones that must not — the hierarchy (held back pending an
 * owner decision), the money, and anything from an account outside scope. A
 * card that only ever proves presence cannot tell "shows the right fields"
 * from "shows everything".
 */
final class DetailedLookupCardTest extends LookupTestCase
{
    use RefreshDatabase;

    private StarlinkAccount $mine;

    private StarlinkAccount $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = $this->account('M700', $this->zuhur, [
            'account_name' => 'حساب التجربة',
            'serial_number' => '4PBA00000001',
            'kit_number' => 'KIT00000001',
            'ut_number' => 'ut0001-abcd',
            'acc_number' => 'ACC-DF-1',
            'payment_due_date' => '2026-10-05',
            'payment_date' => '2026-09-05',
            'ownership_type' => 'ملك الشركة',
            'notes' => 'ملاحظة الحساب المسموحة',
            'package' => 'unlimited',
            'activated_at' => '2026-01-02 10:00:00',
            'financial_status' => 'مسدد-سري',
            'billing_account' => 'BILL-SECRET-700',
        ]);
        $this->foreign = $this->account('M900', $this->center, [
            'account_name' => 'حساب أجنبي',
            'notes' => 'ملاحظة أجنبية لا تُرسل',
        ]);
    }

    public function test_linked_plan_name_overrides_legacy_package_without_financial_details(): void
    {
        $plan = new CommercialPlan;
        $plan->forceFill(['key' => 'linked-global', 'name_ar' => 'Global Priority - 500GB', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $this->mine->forceFill(['commercial_plan_id' => $plan->id])->save();
        $this->sender('700100');
        $card = $this->ask('700100', 'M700');
        $this->assertStringContainsString('Global Priority', $card);
        $this->assertStringNotContainsString('غير محدود', $card);
        $this->assertNoHierarchyAndNoMoney($card);
    }

    // ---- sender and classification supervisor ------------------------------------

    public function test_a_sender_receives_every_field_the_owner_listed(): void
    {
        $this->sender('700100');

        $card = $this->ask('700100', 'M700');

        $this->assertCardHasOwnerFields($card, notes: true);
        $this->assertNoHierarchyAndNoMoney($card);
    }

    public function test_a_classification_supervisor_receives_the_same_card(): void
    {
        $this->supervisor('700200');
        $this->mine->forceFill(['package' => '100gb'])->save();

        $card = $this->ask('700200', 'M700');

        $this->assertCardHasOwnerFields($card, notes: true, package: '100 GB');
        $this->assertNoHierarchyAndNoMoney($card);
    }

    public function test_outside_scope_answers_exactly_like_a_number_that_does_not_exist(): void
    {
        $this->sender('700100');

        $outside = $this->ask('700100', 'M900');
        $missing = $this->ask('700100', 'M999999');

        $this->assertSame($missing, $outside);
        $this->assertStringNotContainsString('أجنبي', $outside);
        $this->assertStringNotContainsString('ملاحظة أجنبية', $outside);
        $this->assertStringNotContainsString('مركز الفرات', $outside);
    }

    // ---- internal staff ----------------------------------------------------------

    public function test_an_employee_gets_the_full_card_without_notes_until_the_permission_is_given(): void
    {
        $employee = $this->linkedUser('700300');

        $card = $this->ask('700300', 'M700');
        $this->assertStringContainsString('نوع الجهاز', $card);
        $this->assertStringContainsString('2026\\-10\\-05', $card, 'the due date is on every authorised card');
        $this->assertStringContainsString('2026\\-09\\-05', $card);
        $this->assertStringNotContainsString('ملاحظة الحساب', $card, 'an employee holds no notes permission by role');
        $this->assertNoHierarchyAndNoMoney($card);

        // The owner turns it on for this one person from the roles page.
        $this->personRow($employee, P::TELEGRAM_LOOKUP_NOTES_VIEW, 'allow');

        $this->assertStringContainsString('ملاحظة الحساب المسموحة', $this->ask('700300', 'M700'));
    }

    public function test_an_administrator_keeps_the_money_and_still_no_hierarchy(): void
    {
        $this->linkedUser('700400', 'admin@example.test', User::ROLE_ADMIN);

        $card = $this->ask('700400', 'M700');

        $this->assertStringContainsString('BILL-SECRET-700', $card);
        $this->assertStringContainsString('البيانات المالية', $card);
        $this->assertStringNotContainsString('شركة الشام', $card);
        $this->assertStringNotContainsString('مدرسة الزهور', $card);
    }

    // ---- custom roles and per-person overrides ---------------------------------------

    public function test_a_custom_role_restricted_to_one_account_sees_that_card_and_nothing_else(): void
    {
        $role = new PlatformRole;
        $role->forceFill(['key' => 'field_team', 'name' => 'فريق ميداني', 'is_system' => false, 'is_active' => true, 'lock_version' => 1])->save();
        foreach ([P::ACCOUNTS_VIEW, P::TELEGRAM_LOOKUP_USE, P::TELEGRAM_LOOKUP_NOTES_VIEW] as $key) {
            DB::table('platform_role_permissions')->insert([
                'role' => 'field_team',
                'permission_id' => DB::table('platform_permissions')->where('key', $key)->value('id'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $member = $this->linkedUser('700500', 'field@example.test', 'field_team');
        $member->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $member->id, 'starlink_account_id' => $this->mine->id, 'granted_at' => now()])->save();

        $card = $this->ask('700500', 'M700');
        $this->assertStringContainsString('ملاحظة الحساب المسموحة', $card);
        $this->assertStringContainsString('غير محدود', $card);

        $this->assertSame($this->ask('700500', 'M999999'), $this->ask('700500', 'M900'));
    }

    public function test_a_denied_notes_permission_removes_notes_and_a_denied_lookup_removes_the_bot(): void
    {
        $sender = $this->sender('700100');
        $this->personRow($sender, P::TELEGRAM_LOOKUP_NOTES_VIEW, 'deny');

        $card = $this->ask('700100', 'M700');
        $this->assertStringNotContainsString('ملاحظة الحساب', $card);
        $this->assertStringContainsString('غير محدود', $card, 'control: the rest of the card still arrived');

        $this->personRow($sender, P::TELEGRAM_LOOKUP_USE, 'deny');
        $reply = $this->ask('700100', 'M700');
        $this->assertStringContainsString('غير مصرح', $reply);
        $this->assertStringNotContainsString('M700', $reply);
    }

    // ---- package is the package ------------------------------------------------------

    public function test_the_package_comes_from_its_own_column_and_nothing_financial_stands_in(): void
    {
        $this->sender('700100');
        $this->mine->forceFill(['package' => null, 'financial_status' => 'Unlimited 130'])->save();

        $card = $this->ask('700100', 'M700');

        $this->assertMatchesRegularExpression('/الباقة\\*: —/u', $card, 'an unknown package was guessed');
        $this->assertStringNotContainsString('Unlimited', $card);
        $this->assertStringNotContainsString('130', $card);
    }

    /**
     * The owner's examples for this card (2026-10-14), every one through the
     * bot, for a restricted reader and a full one.
     *
     * Most of the estate predates the workflow that writes `package`, so the
     * card read «الباقة: —» for nearly every account while Provider Sync had
     * written the plan into LEVANT's plan value. A known `package` is shown
     * first; only without one does the synced value name the plan, strictly
     * through `ProviderPlanValue::packageFor()`; else the dash.
     *
     * The PR first used `StoredPlan`'s order (the synced value first), which
     * shows «غير محدود» for `100gb` + 130. That order is plan change's ruling,
     * not this card's — see the StoredPlan control below.
     *
     * @return array<string,array{0:string|null,1:string|null,2:string}>
     */
    public static function packageCases(): array
    {
        return [
            'known 100gb wins over a synced 130' => ['100gb', '130.00', '100 GB'],
            'known unlimited wins over a synced 65' => ['unlimited', '65.00', 'غير محدود'],
            'no package, synced 65' => [null, '65.00', '100 GB'],
            'no package, synced 130' => [null, '130.00', 'غير محدود'],
            'no package, an amount that is no plan' => [null, '95.00', '—'],
            'an invalid package falls back to 65' => ['roam-premium', '65.00', '100 GB'],
            'an invalid package falls back to 130' => ['roam-premium', '130.00', 'غير محدود'],
            'an invalid package and no plan amount' => ['roam-premium', '95.00', '—'],
            'a known package and no amount' => ['unlimited', null, 'غير محدود'],
            'nothing at all' => [null, null, '—'],
        ];
    }

    #[DataProvider('packageCases')]
    public function test_the_card_names_the_plan_by_the_owners_order(?string $package, ?string $amount, string $expected): void
    {
        $this->sender('700100');
        $this->linkedUser('700400', 'admin@example.test', User::ROLE_ADMIN);
        $this->mine->forceFill(['package' => $package, 'financial_value_amount' => $amount])->save();

        foreach (['restricted' => '700100', 'full' => '700400'] as $card => $chat) {
            $text = $this->ask($chat, 'M700');

            $this->assertMatchesRegularExpression('/الباقة\\*: '.preg_quote($expected, '/').'\n/u', $text, "{$card} card");
            // How the plan is known, never what the card says — on either card,
            // and the stray package is not echoed back either.
            if ($amount !== null) {
                $digits = (string) (int) $amount;
                $this->assertDoesNotMatchRegularExpression('/(?<![0-9])'.$digits.'(?![0-9])/u', $text, "{$card} card printed {$digits}");
            }
            $this->assertStringNotContainsString('roam-premium', $text);
            // The retired allocation lines stay gone whatever the plan.
            foreach (['الإتاحة', 'حالة المخزون'] as $retired) {
                $this->assertStringNotContainsString($retired, $text, "{$card} card");
            }
        }

        // The restricted reader got the label and still no money.
        $this->assertNoHierarchyAndNoMoney($this->ask('700100', 'M700'));
    }

    /**
     * The control: this card's order did not change `StoredPlan`'s.
     *
     * Plan change and the Extension's panel read the synced value first (owner,
     * 2026-10-03) — a plan change writes nothing to `package`, so there the
     * column is the stale half. The same disagreement the card resolves to
     * «100 GB» resolves to unlimited there.
     */
    public function test_the_global_stored_plan_order_is_unchanged(): void
    {
        $this->mine->forceFill(['package' => '100gb', 'financial_value_amount' => '130.00'])->save();

        $this->assertSame('unlimited', StoredPlan::of($this->mine->fresh())->package);
    }

    // ---- helpers -----------------------------------------------------------------

    private function assertCardHasOwnerFields(string $card, bool $notes, string $package = 'غير محدود'): void
    {
        foreach ([
            'رقم الحساب', 'النوع', 'اسم الحساب', 'السيريال', 'KIT', 'UT', 'ACC',
            'تاريخ الاستحقاق', 'تاريخ الدفع', 'نوع الملكية', 'حالة الخدمة', 'الباقة', 'تاريخ التفعيل',
        ] as $label) {
            $this->assertStringContainsString($label, $card, "the [{$label}] row is missing");
        }
        foreach ([
            // Identifiers are code spans, which MarkdownV2 does not escape;
            // plain-text values (dates) arrive with `-` escaped.
            'M700', 'ميني', 'حساب التجربة', '4PBA00000001', 'KIT00000001', 'ut0001-abcd', 'ACC-DF-1',
            '2026\\-10\\-05', '2026\\-09\\-05', 'ملك الشركة', 'فعال', $package, '2026\\-01\\-02',
        ] as $value) {
            $this->assertStringContainsString($value, $card, "[{$value}] is missing from the card");
        }
        if ($notes) {
            $this->assertStringContainsString('ملاحظة الحساب المسموحة', $card);
        }
    }

    private function assertNoHierarchyAndNoMoney(string $card): void
    {
        // Hierarchy widening is pending an owner decision: nothing from it,
        // and the Entity only when its Classification opted in (it has not).
        foreach (['شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'التصنيف', 'الجهة الفرعية'] as $leak) {
            $this->assertStringNotContainsString($leak, $card, "[{$leak}] reached a lookup card");
        }
        foreach (['BILL', 'سري', 'حساب الفوترة', 'الحالة المالية'] as $money) {
            $this->assertStringNotContainsString($money, $card, "[{$money}] reached a reader without the sensitive permission");
        }
    }

    private function sender(string $chatId): User
    {
        $user = $this->linkedUser($chatId, 'sender'.$chatId.'@example.test', User::ROLE_SENDER);
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'entity_id' => $this->muhammad->id, 'granted_at' => now()])->save();

        return $user;
    }

    private function supervisor(string $chatId): User
    {
        $user = $this->linkedUser($chatId, 'sup'.$chatId.'@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR);
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'classification_id' => $this->shams->id, 'granted_at' => now()])->save();

        return $user;
    }

    private function personRow(User $user, string $permission, string $effect): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => DB::table('platform_permissions')->where('key', $permission)->value('id')],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function ask(string $chatId, string $text): string
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update($chatId, $text));

        return $this->telegram->lastText();
    }
}
