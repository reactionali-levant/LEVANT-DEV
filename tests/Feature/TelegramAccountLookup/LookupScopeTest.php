<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Telegram must see exactly the rows the web sees — never more.
 *
 * The parity test is the important one: it compares the id sets the bot and the
 * web list resolve for the same user. Any second scope implementation would show
 * up here as a difference, which is precisely how a lookup bot ends up leaking
 * another branch's accounts.
 */
final class LookupScopeTest extends LookupTestCase
{
    use RefreshDatabase;

    public function test_a_classification_grant_reaches_every_place_beneath_it(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $this->account('501', $this->nur);
        $this->account('502', $this->amal);
        $this->account('M600', $this->center);

        $ids = $this->search()->visibleIds($user);

        $this->assertSame(
            ['500', '501', '502'],
            StarlinkAccount::query()->whereKey($ids)->orderBy('account_number')->pluck('account_number')->all(),
        );
    }

    public function test_an_entity_grant_reaches_only_its_own_places(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['entity_id' => $this->ahmad->id]);
        $this->account('500', $this->zuhur);
        $this->account('502', $this->amal);

        $this->assertSame(
            ['502'],
            StarlinkAccount::query()->whereKey($this->search()->visibleIds($user))->pluck('account_number')->all(),
        );
    }

    public function test_a_place_grant_reaches_that_place_alone(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['distribution_place_id' => $this->nur->id]);
        $this->account('500', $this->zuhur);
        $this->account('501', $this->nur);

        $this->assertSame(
            ['501'],
            StarlinkAccount::query()->whereKey($this->search()->visibleIds($user))->pluck('account_number')->all(),
        );
    }

    public function test_view_all_reaches_everything_including_unassigned_rows(): void
    {
        $admin = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->account('500', $this->zuhur);
        $this->account('M600', $this->center);
        $this->account('900', null); // imported, no hierarchy yet

        $this->assertCount(3, $this->search()->visibleIds($admin));
    }

    public function test_a_user_with_no_grant_sees_nothing(): void
    {
        $user = $this->linkedUser('700100');
        $this->withdrawGlobalAccountVisibility($user);
        $this->account('500', $this->zuhur);

        $this->assertSame([], $this->search()->visibleIds($user));

        // And the bot says "not found", not "forbidden" — an employee with no
        // scope must not be able to tell that 500 exists.
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', '500'));
        $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText());
    }

    public function test_a_disabled_user_resolves_to_no_rows(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertSame([], $this->search()->visibleIds($user->fresh()));
    }

    /** @param callable(self,User):void $applyGrant */
    #[DataProvider('scopeShapes')]
    public function test_telegram_and_web_resolve_the_same_account_ids(string $label, callable $applyGrant): void
    {
        $user = $this->linkedUser('700100');
        $this->account('500', $this->zuhur);
        $this->account('501', $this->nur);
        $this->account('502', $this->amal);
        $this->account('M600', $this->center);
        $this->account('900', null);
        $applyGrant($this, $user);
        $user = $user->fresh();

        $viaTelegram = $this->search()->visibleIds($user);

        // The web list builds its query the same way: a plain account query with
        // AccountScopeResolver applied. Resolved independently here so the two
        // are genuinely compared rather than sharing one call.
        $viaWeb = app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertSame($viaWeb, $viaTelegram, "scope diverged for: {$label}");
    }

    /** @return array<string,array{0:string,1:callable}> */
    public static function scopeShapes(): array
    {
        return [
            'no grant' => ['no grant', function (self $test, User $user): void {}],
            'classification' => ['classification', function (self $test, User $user): void {
                $test->grant($user, ['classification_id' => $test->shams->id]);
            }],
            'entity' => ['entity', function (self $test, User $user): void {
                $test->grant($user, ['entity_id' => $test->ahmad->id]);
            }],
            'place' => ['place', function (self $test, User $user): void {
                $test->grant($user, ['distribution_place_id' => $test->nur->id]);
            }],
            'two grants union' => ['two grants union', function (self $test, User $user): void {
                $test->grant($user, ['distribution_place_id' => $test->nur->id]);
                $test->grant($user, ['entity_id' => $test->furatManager->id]);
            }],
            'view all' => ['view all', function (self $test, User $user): void {
                $id = DB::table('platform_permissions')
                    ->where('key', PlatformPermissionService::ACCOUNTS_VIEW_ALL)->value('id');
                // insertOrIgnore: the employee role already holds view-all
                // since the role foundation, and this case must still describe
                // "globally visible" rather than fail on a duplicate row.
                DB::table('platform_role_permissions')
                    ->insertOrIgnore(['role' => $user->role, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }],
        ];
    }

    public function test_an_account_under_a_deactivated_place_is_still_findable(): void
    {
        /*
         * The behaviour under test is unchanged: deactivating a distribution
         * place removes it from pickers and must not hide the accounts already
         * assigned to it.
         *
         * What changed is how it can be observed. The reply used to name the
         * place — "مدرسة النور (غير نشط)" — and the assertion read that back.
         * Hierarchy names no longer travel over Telegram for anybody, so the
         * evidence is now that the account is found at all: it is reachable,
         * which is the property that matters, and the place stays invisible,
         * which is the new rule.
         */
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('501', $this->nur);
        $this->nur->forceFill(['is_active' => false])->save();

        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', '501'));

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('501', $text);
        $this->assertStringNotContainsString('مدرسة النور', $text);
    }

    private function search(): AccountSearchService
    {
        return $this->app->make(AccountSearchService::class);
    }
}
