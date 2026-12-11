<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\TelegramAccountLookup\Services\AccountCardFormatter;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Modules\TelegramAccountLookup\Services\LookupIdentityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who the Account Lookup bot answers, and with what.
 *
 * The property the whole phase rests on: **what the bot shows equals what the
 * web shows**, for the same person, from the same resolver. A second scope
 * implementation for the bot is exactly how a bot ends up returning another
 * entity's accounts, so the parity tests below compare visible id sets directly
 * rather than trusting that both call the same thing.
 *
 * The second property: for a restricted role, a known-but-excluded account and
 * an account that does not exist are the same event. Anything else is an
 * enumeration oracle.
 */
final class ScopedLookupMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $theirs;

    private Entity $myEntity;

    private Entity $siblingEntity;

    private StarlinkAccount $mineInMyEntity;

    private StarlinkAccount $mineInSiblingEntity;

    private StarlinkAccount $foreign;

    private StarlinkAccount $availableInventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->theirs = Classification::create(['name' => 'شركة الفرات']);

        $this->myEntity = $this->entityFor($this->mine, 'المدير محمد');
        $this->siblingEntity = $this->entityFor($this->mine, 'مدير ثانٍ');
        $theirEntity = $this->entityFor($this->theirs, 'مدير الفرات');

        $this->mineInMyEntity = $this->account('700', $this->myEntity, 'SN-700');
        $this->mineInSiblingEntity = $this->account('710', $this->siblingEntity, 'SN-710');
        $this->foreign = $this->account('900', $theirEntity, 'SN-900');
        $this->availableInventory = $this->account('720', $this->myEntity, 'SN-720', AllocationStatus::Available);
    }

    // -- the role matrix -------------------------------------------------------

    public function test_an_admin_reaches_every_account(): void
    {
        $this->assertVisible($this->admin(), ['700', '710', '900', '720']);
    }

    public function test_an_employee_with_zero_scope_grants_reaches_every_account(): void
    {
        // The defect this closes: before role-derived scopes, an employee with
        // no manually issued grant row resolved to an empty scope and the bot
        // answered "no results" for everything. Its visibility comes from
        // `starlink-accounts.view.all` now, and no grant is required.
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->assertSame(0, UserScopeGrant::query()->where('user_id', $employee->id)->count());
        $this->assertVisible($employee, ['700', '710', '900', '720']);
    }

    public function test_a_supervisor_reaches_its_own_classification_without_the_available_pool(): void
    {
        // Both entities of its classification, and not the activation-ready row.
        $this->assertVisible($this->supervisor(), ['700', '710']);
    }

    public function test_a_sender_reaches_its_own_entity_without_the_available_pool(): void
    {
        $this->assertVisible($this->sender(), ['700']);
    }

    #[DataProvider('deniedActors')]
    public function test_a_denied_actor_is_refused_before_any_search(string $label, string $reason): void
    {
        $chatId = '90'.crc32($label) % 1000;
        $user = match ($label) {
            'billing' => User::factory()->create(['role' => User::ROLE_BILLING, 'telegram_chat_id' => $chatId]),
            'disabled' => User::factory()->create([
                'role' => User::ROLE_ADMIN, 'is_admin' => true,
                'telegram_chat_id' => $chatId, 'disabled_at' => now(),
            ]),
            default => null,
        };

        $resolved = app(LookupIdentityResolver::class)->resolve($label === 'unknown' ? '404404' : (string) $chatId);

        $this->assertNull($resolved['user'], "[{$label}] was allowed in");
        $this->assertSame($reason, $resolved['reason']);
        $this->assertTrue($user === null || $user->exists);
    }

    /** @return array<string,array{string,string}> */
    public static function deniedActors(): array
    {
        return [
            // Billing holds neither the bot permission nor account view, so it
            // never reaches a search at all.
            'billing' => ['billing', LookupIdentityResolver::DENY_NO_LOOKUP_PERMISSION],
            'disabled user' => ['disabled', LookupIdentityResolver::DENY_DISABLED],
            'unknown chat' => ['unknown', LookupIdentityResolver::DENY_UNKNOWN_CHAT],
        ];
    }

    public function test_a_supervisor_with_no_assignment_is_refused_with_a_named_reason(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '700900',
        ]);

        $resolved = app(LookupIdentityResolver::class)->resolve('700900');

        $this->assertNull($resolved['user']);
        $this->assertSame(LookupIdentityResolver::DENY_ASSIGNMENT_UNUSABLE, $resolved['reason']);
        $this->assertTrue($user->exists);
    }

    public function test_a_duplicate_assignment_is_refused(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '700901',
        ]);
        /*
         * A *second Classification*, not the same one twice.
         *
         * This used to write the identical grant twice, which the database now
         * refuses outright — `user_scope_grant_key_unique` on
         * `(user_id, scope_key)` replaced a four-column index that could never
         * fire, because every row leaves two of those columns NULL and SQL
         * treats NULLs as distinct.
         *
         * The state the test is about is still reachable and still has to fail
         * closed: a supervisor whose grants name two different branches has a
         * contradictory assignment, and taking the first would hand them
         * authority nobody gave them, chosen by insertion order.
         */
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->theirs->id, 'granted_at' => now(),
        ])->save();

        $this->assertSame(
            LookupIdentityResolver::DENY_ASSIGNMENT_UNUSABLE,
            app(LookupIdentityResolver::class)->resolve('700901')['reason'],
        );
    }

    public function test_an_assignment_at_the_wrong_level_is_refused(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER, 'telegram_chat_id' => '700902',
        ]);
        // A sender granted a whole classification instead of one entity.
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        $this->assertSame(
            LookupIdentityResolver::DENY_ASSIGNMENT_UNUSABLE,
            app(LookupIdentityResolver::class)->resolve('700902')['reason'],
        );
    }

    public function test_an_admin_and_an_employee_need_no_assignment_at_all(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $index => $role) {
            $chat = '7009'.(10 + $index);
            User::factory()->create([
                'role' => $role, 'is_admin' => $role === User::ROLE_ADMIN, 'telegram_chat_id' => $chat,
            ]);

            $resolved = app(LookupIdentityResolver::class)->resolve($chat);
            $this->assertNotNull($resolved['user'], "[{$role}] was refused");
            $this->assertNull($resolved['reason']);
        }
    }

    // -- scope parity ----------------------------------------------------------

    #[DataProvider('everyRole')]
    public function test_the_bot_sees_exactly_what_the_web_sees(string $role): void
    {
        // The load-bearing test of the phase. Both sides ask the same resolver,
        // and this proves it rather than assuming it: a second implementation
        // anywhere would show up as a difference here.
        $user = $this->userFor($role);

        // The web side: the scope resolver applied to the account query, which
        // is what the accounts list and the export both use.
        $web = $this->visibleIds($user);

        // The bot side: the lookup module's own visible-id call, which is what
        // its search and its selection list are built on.
        $bot = app(AccountSearchService::class)->visibleIds($user->fresh());
        sort($bot);

        $this->assertSame($web, array_map('intval', $bot), "[{$role}] bot and web disagree");
    }

    public function test_every_bot_search_result_is_also_web_visible(): void
    {
        // Stronger than the id comparison: it exercises the real search path,
        // including the exact-identifier branch with a complete UT in both
        // spellings (the UT suffix branch is retired), and checks that nothing
        // it returns is outside what the web would show the same person.
        $terms = ['700', '710', '900', '720', 'SN-700', 'SN-900', 'SN-720'];
        foreach (['700', '900', '720'] as $number) {
            $terms[] = self::ut($number);
            $terms[] = substr(self::ut($number), 2);
        }
        foreach ([$this->supervisor(), $this->sender(), $this->admin()] as $user) {
            $web = $this->visibleIds($user);

            foreach ($terms as $term) {
                $found = app(AccountSearchService::class)->search($user->fresh(), $term)['accounts']
                    ->pluck('id')->map(fn ($id): int => (int) $id)->all();

                foreach ($found as $id) {
                    $this->assertContains($id, $web, "[{$term}] returned an account the web would hide");
                }
            }
        }
    }

    public function test_a_restricted_bot_search_returns_nothing_for_a_foreign_identifier(): void
    {
        foreach ([$this->supervisor(), $this->sender()] as $user) {
            foreach (['900', 'SN-900', self::ut('900'), strtoupper(substr(self::ut('900'), 2))] as $term) {
                $result = app(AccountSearchService::class)->search($user->fresh(), $term);

                $this->assertTrue($result['accounts']->isEmpty(), "[{$term}] surfaced a foreign account");
                $this->assertFalse($result['truncated'], 'a foreign match leaked through the truncation flag');
            }
        }

        // Control: every term names the foreign account — whoever may see it
        // finds it, so the emptiness above is the scope and not a dead search.
        foreach (['900', 'SN-900', self::ut('900'), strtoupper(substr(self::ut('900'), 2))] as $term) {
            $found = app(AccountSearchService::class)->search($this->admin()->fresh(), $term)['accounts'];
            $this->assertSame([$this->foreign->id], $found->pluck('id')->map(fn ($id): int => (int) $id)->all(), "[{$term}]");
        }
    }

    public function test_a_foreign_identifier_and_an_unknown_one_produce_the_same_bot_result(): void
    {
        $supervisor = $this->supervisor();
        $search = app(AccountSearchService::class);

        $unknown = $search->search($supervisor->fresh(), 'M-DOES-NOT-EXIST');
        $unknownUt = $search->search($supervisor->fresh(), self::ut('999'));
        $this->assertSame($unknown['accounts']->count(), $unknownUt['accounts']->count(), 'an unknown UT answers unlike an unknown number');
        foreach (['900', 'SN-900', '720', 'SN-720', self::ut('900'), substr(self::ut('720'), 2)] as $hidden) {
            $actual = $search->search($supervisor->fresh(), $hidden);

            $this->assertSame($unknown['accounts']->count(), $actual['accounts']->count(), "[{$hidden}] count differs");
            $this->assertSame($unknown['truncated'], $actual['truncated'], "[{$hidden}] truncation differs");
        }
    }

    /** @return array<string,array{string}> */
    public static function everyRole(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'sender' => [User::ROLE_SENDER],
            'billing' => [User::ROLE_BILLING],
        ];
    }

    public function test_a_foreign_account_is_absent_for_every_restricted_role(): void
    {
        foreach ([$this->supervisor(), $this->sender()] as $user) {
            $this->assertNotContains($this->foreign->id, $this->visibleIds($user));
        }
    }

    public function test_a_sibling_entity_is_absent_for_a_sender(): void
    {
        $this->assertNotContains($this->mineInSiblingEntity->id, $this->visibleIds($this->sender()));
    }

    public function test_a_known_excluded_account_is_indistinguishable_from_an_unknown_one(): void
    {
        // Two accounts a supervisor may not see: one that exists in the
        // activation-ready pool, one that exists in another classification. And
        // one account number that does not exist at all. All three resolve to
        // the same thing — nothing — so a known number tells the searcher
        // nothing a random number would not.
        $supervisor = $this->supervisor();

        foreach ([$this->availableInventory, $this->foreign] as $hidden) {
            $this->assertSame(
                $this->lookup($supervisor, 'M-DOES-NOT-EXIST'),
                $this->lookup($supervisor, (string) $hidden->account_number),
                'a hidden account answered differently from an unknown one',
            );
        }
    }

    public function test_the_available_pool_is_hidden_from_restricted_roles_by_every_identifier(): void
    {
        foreach ([$this->supervisor(), $this->sender()] as $user) {
            foreach (['720', 'SN-720'] as $term) {
                $this->assertSame([], $this->lookup($user, $term), "[{$term}] surfaced available inventory");
            }
        }
    }

    public function test_billing_resolves_to_no_accounts_at_all(): void
    {
        $billing = User::factory()->create(['role' => User::ROLE_BILLING]);

        $this->assertSame([], $this->visibleIds($billing));
        foreach (['700', '710', '900', '720', 'SN-700', 'nonsense'] as $term) {
            $this->assertSame([], $this->lookup($billing, $term), "billing saw a result for [{$term}]");
        }
    }

    // -- the restricted projection ---------------------------------------------

    /**
     * Renamed from `test_the_restricted_card_is_exactly_the_canonical_sixteen`.
     *
     * It stopped being sixteen when five hierarchy and payment fields left, and
     * the name has been describing a count it does not assert ever since. What
     * it actually pins — and the only thing worth pinning — is the DIRECTION:
     * the bot may never carry a field the web page withholds from the same
     * role.
     */
    public function test_the_restricted_card_carries_no_field_the_web_withholds(): void
    {
        $supervisor = $this->supervisor();
        $web = app(AccountCapabilities::class)->visibleColumns($supervisor);

        /*
         * A subset now, not an equality.
         *
         * These used to be the same sixteen fields, and the equality was the
         * right assertion while the bot and the web page were answering the
         * same question. They are not any more: everything the bot sends
         * crosses Telegram's servers, so it carries strictly less than the web
         * page shows the same person over an authenticated session.
         *
         * The direction still matters and is still checked — the bot may never
         * carry a field the web page withholds from this role. What is no
         * longer required is that it carries all of them.
         */
        /*
         * One named exception: `device_type`. The owner's detailed card shows
         * it as «النوع», and it tells this reader nothing the web withholds —
         * the account number both surfaces show already encodes it (`M…` is a
         * mini, digits alone a standard; `AccountNumber` enforces that
         * grammar). It is named here rather than added to the web projection,
         * which this change does not touch.
         */
        foreach (AccountCardFormatter::RESTRICTED_KEYS as $key) {
            if ($key === 'device_type') {
                continue;
            }
            $this->assertContains(
                $key,
                $web,
                "[{$key}] is sent over Telegram but withheld from this role on the web",
            );
        }

        /*
         * The hierarchy stays out, named, so removing this rule is a visible act
         * rather than a silent widening. The two payment dates used to be on
         * this list and left it on the owner's decision (the detailed card);
         * the Classification and Distribution Place names are held back
         * pending a separate owner decision, and the Entity follows its policy.
         */
        foreach (['classification', 'entity', 'distribution_place'] as $gone) {
            $this->assertNotContains(
                $gone,
                AccountCardFormatter::RESTRICTED_KEYS,
                "[{$gone}] is back in a Telegram reply",
            );
        }
        /*
         * Fifteen now. The detailed card added `device_type` (as «النوع», in
         * place of the legacy `type` text) and the two payment dates.
         *
         * The number is asserted rather than the list, so widening the card is
         * a deliberate edit here; the loop above is what proves the two
         * surfaces agree about WHICH fields.
         */
        $this->assertCount(15, AccountCardFormatter::RESTRICTED_KEYS);
    }

    public function test_the_full_card_carries_money_only_when_the_caller_cleared_it(): void
    {
        /*
         * Was `…_for_an_admin_only`. The formatter never knew the role — it
         * renders the block for a caller that cleared it and omits it
         * entirely otherwise — and what clears it moved in RBAC v2 from "the
         * admin role AND the permission" to the effective
         * `sensitive-fields.view` alone. Who is cleared is asserted end to end
         * in `LookupSensitiveDataTest` and `FinancialBlockPermissionTest`;
         * this holds the formatter's half.
         */
        $account = $this->mineInMyEntity;
        $account->forceFill([
            'financial_status' => 'FINSECRET',
            'billing_account' => 'BILLSECRET',
        ])->save();

        $formatter = app(AccountCardFormatter::class);

        $cleared = $formatter->card($account->fresh(), true, false);
        $this->assertStringContainsString('BILLSECRET', $cleared);
        $this->assertStringContainsString('FINSECRET', $cleared);

        // The same card for anyone the caller did not clear.
        $other = $formatter->card($account->fresh(), false, false);
        $this->assertStringNotContainsString('BILLSECRET', $other);
        $this->assertStringNotContainsString('FINSECRET', $other);
        // Not even the heading: an empty section announces that something exists.
        $this->assertStringNotContainsString('البيانات المالية', $other);
    }

    /**
     * Replaces `test_the_hierarchy_stays_out_of_every_card_including_an_admin_s`.
     *
     * That test required `entity` to be in NEVER_SENT beside `classification`
     * and `distribution_place`, and asserted that none of the three labels
     * reached even an administrator's card. Two thirds of it are unchanged and
     * are kept exactly: the Classification and the Distribution Place still
     * have no flag, no exception and no opt-in.
     *
     * The Entity moved, and only the Entity. The owner decided a Classification
     * may opt ITS OWN branch names into Telegram, so "never" became "not unless
     * this branch asked for it" — which is a different invariant, not a weaker
     * version of the same one. It is asserted in both directions below rather
     * than deleted, because a conditional rule tested only in the negative is
     * indistinguishable from the rule having been removed.
     */
    public function test_the_classification_and_the_place_stay_out_of_every_card(): void
    {
        foreach (['classification', 'distribution_place'] as $key) {
            $this->assertContains(
                $key,
                AccountCardFormatter::NEVER_SENT,
                "[{$key}] left NEVER_SENT",
            );
        }

        // The Entity is no longer unconditional, and is named as conditional
        // rather than merely absent from the list.
        $this->assertNotContains('entity', AccountCardFormatter::NEVER_SENT);
        $this->assertContains('entity', AccountCardFormatter::CONDITIONALLY_SENT);

        $card = app(AccountCardFormatter::class)->card($this->mineInMyEntity->fresh(), true, false);

        foreach (['التصنيف', 'الجهة الفرعية', 'مكان التوزيع'] as $label) {
            $this->assertStringNotContainsString($label, $card, "[{$label}] reached an admin card");
        }
    }

    public function test_with_the_flag_off_the_entity_still_reaches_no_card(): void
    {
        // The default, and the behaviour every existing Classification keeps.
        $this->assertFalse((bool) $this->mineInMyEntity->classificationRecord?->telegram_show_entity_names);

        $formatter = app(AccountCardFormatter::class);

        foreach ([true, false] as $restricted) {
            $this->assertStringNotContainsString(
                'الجهة',
                $formatter->card($this->mineInMyEntity->fresh(), true, $restricted),
                'an opted-out branch was named',
            );
        }
    }

    public function test_with_the_flag_on_the_entity_is_named_on_both_cards(): void
    {
        /*
         * The control that makes the test above mean something: without it, a
         * formatter that simply never printed a branch would satisfy every
         * assertion in this file.
         *
         * Both cards, because the owner's rule is about the reader already
         * being authorised for the account — which a restricted caller is —
         * and not about how much else they may see.
         */
        $this->mineInMyEntity->classificationRecord
            ->forceFill(['telegram_show_entity_names' => true])->save();

        $formatter = app(AccountCardFormatter::class);
        $name = $this->mineInMyEntity->entityRecord->name;

        foreach ([true, false] as $restricted) {
            $card = $formatter->card($this->mineInMyEntity->fresh(), true, $restricted);

            $this->assertStringContainsString('الجهة', $card);
            $this->assertStringContainsString($name, $card);
        }
    }

    public function test_the_flag_never_opens_the_classification_or_the_place(): void
    {
        /*
         * The scope of the opt-in, asserted where it would be easiest to widen
         * by accident: a shared "show the hierarchy" helper would pass the test
         * above and fail this one.
         */
        $this->mineInMyEntity->classificationRecord
            ->forceFill(['telegram_show_entity_names' => true])->save();

        $card = app(AccountCardFormatter::class)->card($this->mineInMyEntity->fresh(), true, false);

        $this->assertStringNotContainsString('التصنيف', $card);
        $this->assertStringNotContainsString('الجهة الفرعية', $card);
        $this->assertStringNotContainsString('مكان التوزيع', $card);
        $this->assertStringNotContainsString(
            (string) $this->mineInMyEntity->classificationRecord->name,
            $card,
            'the classification name rode in on the entity flag',
        );
        $this->assertStringNotContainsString(
            (string) $this->mineInMyEntity->distributionPlaceRecord?->name,
            $card,
            'the distribution place name rode in on the entity flag',
        );
    }

    public function test_one_classification_opting_in_does_not_affect_another(): void
    {
        // The setting is per branch. A second Classification with the flag off
        // must keep its current behaviour exactly.
        $this->mineInMyEntity->classificationRecord
            ->forceFill(['telegram_show_entity_names' => true])->save();

        $formatter = app(AccountCardFormatter::class);

        $opted = $formatter->card($this->mineInMyEntity->fresh(), true, false);
        $this->assertStringContainsString('الجهة', $opted);

        // `foreign` belongs to the other Classification, which did not opt in.
        $this->assertStringNotContainsString(
            'الجهة',
            $formatter->card($this->foreign->fresh(), true, false),
            'a classification that opted out was named anyway',
        );
    }

    public function test_no_excluded_value_reaches_a_restricted_card(): void
    {
        $account = $this->mineInMyEntity;
        $account->forceFill([
            'financial_status' => 'FINSECRET',
            'billing_account' => 'BILLSECRET',
            'ameen_code' => 'TEMPSECRET',
            'inventory_service_status' => 'INVSECRET',
            'origin' => 'ORIGINSECRET',
            'row_color' => 'COLORSECRET',
        ])->save();

        $card = app(AccountCardFormatter::class)->card($account->fresh(), true, true);

        foreach (['FINSECRET', 'BILLSECRET', 'TEMPSECRET', 'INVSECRET', 'ORIGINSECRET', 'COLORSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $card, "[{$secret}] reached a restricted card");
        }
        // Field names too, not only values.
        foreach (['حالة المخزون', 'الإتاحة', 'الحالة المالية', 'حساب الفوترة', 'رمز الأمين'] as $label) {
            $this->assertStringNotContainsString($label, $card, "[{$label}] reached a restricted card");
        }
    }

    public function test_a_restricted_card_never_shows_the_database_id_or_a_place_code(): void
    {
        // Account Lookup is an account-information surface. The Distribution
        // Place public code belongs to Phase 6's intake bot, and adding it here
        // would be the seventeenth field.
        $place = DistributionPlace::query()->findOrFail($this->mineInMyEntity->distribution_place_id);
        $place->forceFill(['public_code' => 'B29RHT'])->save();

        $card = app(AccountCardFormatter::class)->card($this->mineInMyEntity->fresh(), false, true);

        $this->assertStringNotContainsString('B29RHT', $card);
        $this->assertStringNotContainsString('"id"', $card);
    }

    /**
     * «النوع» is the device type now, and notes follow their permission.
     *
     * This used to assert that «النوع» carried the legacy `type` text and that
     * device type was absent. The owner's detailed card maps «النوع» to
     * `device_type` (ميني / ستاندرد), so the legacy text is what is asserted
     * absent now; and notes reach the card only with
     * `telegram-account-lookup.notes.view`, asserted in both directions.
     */
    public function test_a_restricted_card_shows_the_device_type_and_notes_only_when_permitted(): void
    {
        $this->mineInMyEntity->forceFill([
            'type' => 'ثابت',
            'device_type' => 'mini',
            'notes' => 'ملاحظة تشغيلية',
        ])->save();

        $formatter = app(AccountCardFormatter::class);
        $card = $formatter->card($this->mineInMyEntity->fresh(), false, true, true);

        $this->assertStringContainsString('النوع', $card);
        $this->assertStringContainsString('ميني', $card);
        $this->assertStringNotContainsString('ثابت', $card, 'the legacy type text is still on the card');
        $this->assertStringContainsString('ملاحظة تشغيلية', $card);
        $this->assertStringContainsString('آخر تحديث', $card);
        $this->assertStringNotContainsString('نوع الجهاز', $card);

        $withoutNotes = $formatter->card($this->mineInMyEntity->fresh(), false, true, false);
        $this->assertStringNotContainsString('ملاحظة تشغيلية', $withoutNotes);
        $this->assertStringNotContainsString('ملاحظات', $withoutNotes, 'an empty notes heading announces there is something to see');
    }

    /**
     * The full card's markers.
     *
     * «الإتاحة» was the second marker and «حالة المخزون» the third. Both left
     * the card with «حالة المخزون التقنية» (owner, 2026-10-14): they described
     * the retired allocation queue, nothing writes them, and they confused the
     * reader. «نوع الجهاز» and the money block still mark the full card.
     */
    public function test_the_full_card_is_unchanged_for_an_admin(): void
    {
        $this->mineInMyEntity->forceFill(['inventory_service_status' => 'جاهز'])->save();
        $card = app(AccountCardFormatter::class)->card($this->mineInMyEntity->fresh(), true, false);

        $this->assertStringContainsString('نوع الجهاز', $card);
        $this->assertStringContainsString('البيانات المالية', $card);
        foreach (['الإتاحة', 'حالة المخزون'] as $retired) {
            $this->assertStringNotContainsString($retired, $card);
        }
    }

    // -- helpers ---------------------------------------------------------------

    /** @param list<string> $expected */
    private function assertVisible(User $user, array $expected): void
    {
        $numbers = StarlinkAccount::query()
            ->whereIn('id', $this->visibleIds($user))
            ->orderBy('account_number')
            ->pluck('account_number')
            ->all();

        sort($expected);
        $this->assertSame($expected, $numbers);
    }

    /** @return list<int> */
    private function visibleIds(User $user): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user->fresh())
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Whatever a search for this term returns for this user. @return list<int> */
    private function lookup(User $user, string $term): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user->fresh())
            ->where(function ($q) use ($term): void {
                $q->where('account_number', $term)->orWhere('serial_number', $term);
            })
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function userFor(string $role): User
    {
        return match ($role) {
            User::ROLE_ADMIN => $this->admin(),
            User::ROLE_CLASSIFICATION_SUPERVISOR => $this->supervisor(),
            User::ROLE_SENDER => $this->sender(),
            default => User::factory()->create(['role' => $role]),
        };
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function sender(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $this->myEntity->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    /** A complete terminal id per account number, in the provider's prefixed spelling. */
    private static function ut(string $number): string
    {
        return sprintf('ut%08d-%08d-%08d', (int) $number, (int) $number, (int) $number);
    }

    private function account(
        string $number,
        Entity $entity,
        string $serial,
        ?AllocationStatus $allocation = null,
    ): StarlinkAccount {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان '.$number])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'serial_number' => $serial,
            'ut_number' => self::ut($number),
            'account_name' => 'حساب '.$number,
        ] + ($allocation !== null ? ['allocation_status' => $allocation->value] : []))->save();

        return $account->fresh();
    }
}
