<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A UT lookup names the terminal whole, or it is not a UT lookup.
 *
 * Owner, 2026-10-17: the suffix search (`LIKE '%input'`, five characters up)
 * is retired. A UT is found only as the complete id `UserTerminalId` defines —
 * three full eight-digit hex groups, with or without `ut` — compared with both
 * stored spellings, case-insensitively. Every other identifier keeps its exact
 * match, and the scope is the query's, as before.
 */
final class CompleteUtLookupTest extends LookupTestCase
{
    use RefreshDatabase;

    private const HEX = '2130880c-80616403-d992e656';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->linkedUser('700100');
        $this->grant($this->user, ['classification_id' => $this->shams->id]);
    }

    // ---- the complete id, every spelling -------------------------------------------

    /** @return array<string,array{string,string}> stored, typed */
    public static function completeSpellings(): array
    {
        return [
            'with ut finds stored with ut' => ['ut'.self::HEX, 'ut'.self::HEX],
            'without ut finds stored with ut' => ['ut'.self::HEX, self::HEX],
            'with ut finds stored without ut' => [self::HEX, 'ut'.self::HEX],
            'without ut finds stored without ut' => [self::HEX, self::HEX],
            'upper case typed' => ['ut'.self::HEX, strtoupper('ut'.self::HEX)],
            'upper case stored' => [strtoupper('ut'.self::HEX), 'ut'.self::HEX],
            'mixed case both ways' => ['Ut2130880C-80616403-D992e656', '2130880c-80616403-D992E656'],
        ];
    }

    #[DataProvider('completeSpellings')]
    public function test_a_complete_ut_finds_its_terminal_in_any_spelling(string $stored, string $typed): void
    {
        $account = $this->account('500', $this->zuhur, ['ut_number' => $stored]);
        // A second terminal, so a match on "any UT" cannot pass for this one.
        $this->account('501', $this->nur, ['ut_number' => 'ut00508d06-01c9851c-18cf9437']);

        $result = $this->search($typed);

        $this->assertSame([$account->id], $this->ids($result));
        $this->assertSame('exact_identifier', $result['kind']);
        // A lookup reads; it never rewrites the stored spelling.
        $this->assertSame($stored, $account->fresh()->ut_number);
    }

    // ---- anything less is not a UT --------------------------------------------------

    /** @return array<string,array{string}> */
    public static function partialOrMalformed(): array
    {
        return [
            'the last group' => ['d992e656'],
            'the last two groups' => ['80616403-d992e656'],
            'a truncated first group' => ['0880c-80616403-d992e656'],
            'ut and the last group' => ['utd992e656'],
            'ut and the last two groups' => ['ut80616403-d992e656'],
            'the first two groups' => ['ut2130880c-80616403'],
            'a middle fragment' => ['80616403'],
            'the last five characters' => ['2e656'],
            'one character short' => ['ut2130880c-80616403-d992e65'],
            'one character short, no ut' => ['2130880c-80616403-d992e65'],
            'one character extra' => ['ut2130880c-80616403-d992e6566'],
            'one character extra at the start' => ['ut92130880c-80616403-d992e656'],
            'a non-hex digit' => ['ut2130880g-80616403-d992e656'],
            'groups without dashes' => ['ut2130880c80616403d992e656'],
        ];
    }

    #[DataProvider('partialOrMalformed')]
    public function test_a_partial_or_malformed_ut_finds_nothing(string $typed): void
    {
        $this->account('500', $this->zuhur, ['ut_number' => 'ut'.self::HEX]);

        $result = $this->search($typed);

        $this->assertSame([], $this->ids($result), "[{$typed}] resolved an account");
        $this->assertSame('none', $result['kind']);
    }

    /** The same rule whichever way the row was stored. */
    public function test_a_suffix_finds_nothing_against_an_unprefixed_row_either(): void
    {
        $this->account('500', $this->zuhur, ['ut_number' => self::HEX]);

        foreach (['d992e656', '80616403-d992e656', 'utd992e656'] as $typed) {
            $this->assertSame([], $this->ids($this->search($typed)), $typed);
        }
        // Control: the row is findable — the refusal above is the rule.
        $this->assertCount(1, $this->ids($this->search('ut'.self::HEX)));
    }

    /**
     * The production case the rule retires, through the bot: a suffix long
     * enough for the old search found a real account; it now finds none.
     */
    public function test_a_suffix_that_found_a_real_account_now_finds_none(): void
    {
        $this->account('500', $this->zuhur, ['ut_number' => 'ut'.self::HEX]);

        $this->say('d992e656');
        $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText());

        $this->say(self::HEX);
        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    /**
     * A stored value outside the grammar is not a terminal id, and typing it is
     * not a UT lookup — `lookupForms()` would hand it back as typed, which is
     * exactly the fallback this search must not take for proof. The account
     * stays reachable by its other identifiers.
     */
    public function test_a_stored_value_outside_the_grammar_is_not_a_ut_lookup(): void
    {
        $account = $this->account('500', $this->zuhur, ['ut_number' => 'ut0001-abcd', 'kit_number' => 'KIT00011122']);

        $this->assertSame([], $this->ids($this->search('ut0001-abcd')));
        $this->assertSame([$account->id], $this->ids($this->search('KIT00011122')));
    }

    /**
     * A fragment never reaches an identifier column as a substring — not even
     * with the account-name search switched on, the one LIKE left.
     */
    public function test_the_name_search_does_not_bring_back_a_ut_fragment(): void
    {
        config()->set('telegram_account_lookup.search.account_name_search', true);
        $account = $this->account('500', $this->zuhur, ['ut_number' => 'ut'.self::HEX, 'account_name' => 'مدرسة الزهور']);

        foreach (['d992e656', '80616403-d992e656', 'utd992e656'] as $typed) {
            $this->assertSame([], $this->ids($this->search($typed)), $typed);
        }
        // Control: the name search itself still works, unchanged.
        $named = $this->search('الزهور');
        $this->assertSame([$account->id], $this->ids($named));
        $this->assertSame('account_name', $named['kind']);
    }

    // ---- every other identifier, unchanged ------------------------------------------

    public function test_the_other_identifiers_still_match_exactly(): void
    {
        $account = $this->account('M500', $this->zuhur, [
            'serial_number' => 'M1HT12345678',
            'kit_number' => 'KIT00011122',
            'acc_number' => 'ACC-1234-5678-90',
            'ut_number' => 'ut'.self::HEX,
        ]);

        foreach (['M500', 'm500', 'M1HT12345678', 'm1ht12345678', 'KIT00011122', 'ACC-1234-5678-90', 'acc-1234-5678-90'] as $typed) {
            $this->assertSame([$account->id], $this->ids($this->search($typed)), $typed);
        }
        // And exact means exact for them too.
        foreach (['M50', 'M1HT1234567', 'KIT0001112', 'ACC-1234-5678-9'] as $typed) {
            $this->assertSame([], $this->ids($this->search($typed)), $typed);
        }
    }

    // ---- scope, unchanged -----------------------------------------------------------

    /**
     * A complete UT outside the scope reads exactly as one that exists nowhere:
     * the same result from the search, the same bytes from the bot.
     */
    public function test_an_out_of_scope_complete_ut_reads_like_a_nonexistent_one(): void
    {
        $this->account('M600', $this->center, ['ut_number' => 'ut'.self::HEX]); // شركة الفرات — not granted
        $unknown = 'ut00508d06-01c9851c-18cf9437';

        foreach (['ut'.self::HEX, self::HEX, strtoupper(self::HEX)] as $typed) {
            $foreign = $this->search($typed);
            $missing = $this->search($unknown);
            $this->assertSame([], $this->ids($foreign), $typed);
            $this->assertSame([$missing['truncated'], $missing['kind']], [$foreign['truncated'], $foreign['kind']], $typed);

            $this->say($typed);
            $outsideScope = $this->telegram->lastText();
            $this->say($unknown);
            $this->assertSame($this->telegram->lastText(), $outsideScope, $typed);
        }

        // Control: granted the Classification, the same UT is found.
        $this->grant($this->user, ['classification_id' => $this->furat->id]);
        $this->assertCount(1, $this->ids($this->search('ut'.self::HEX)));
    }

    /**
     * Retired with its search, not left to suggest one: a later reader who
     * finds the knob assumes the feature behind it.
     */
    public function test_no_setting_offers_a_partial_ut_search(): void
    {
        $this->assertArrayNotHasKey('ut_suffix_min_length', config('telegram_account_lookup.search'));
        $this->assertArrayHasKey('max_results', config('telegram_account_lookup.search'), 'the control: this is the search block');
    }

    /** The cap is the cap: more matches than it ask for a narrower search. */
    public function test_the_result_cap_is_unchanged(): void
    {
        config()->set('telegram_account_lookup.search.max_results', 2);
        config()->set('telegram_account_lookup.search.account_name_search', true);
        foreach (['500', '501', '502'] as $number) {
            $this->account($number, $this->zuhur, ['account_name' => "مشترك {$number}"]);
        }

        $capped = $this->search('مشترك');
        $this->assertCount(2, $capped['accounts']);
        $this->assertTrue($capped['truncated']);

        // A complete UT names one terminal, under any cap.
        StarlinkAccount::query()->where('account_number', '501')->update(['ut_number' => 'ut'.self::HEX]);
        $one = $this->search(self::HEX);
        $this->assertSame(['501'], $one['accounts']->pluck('account_number')->all());
        $this->assertFalse($one['truncated']);
    }

    /** @return array{accounts:Collection<int,StarlinkAccount>,truncated:bool,kind:string} */
    private function search(string $typed): array
    {
        $service = app(AccountSearchService::class);
        $service->forgetScope($this->user);

        return $service->search($this->user->fresh(), $typed);
    }

    /**
     * @param  array{accounts:Collection<int,StarlinkAccount>}  $result
     * @return list<int>
     */
    private function ids(array $result): array
    {
        return $result['accounts']->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function say(string $text): void
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', $text));
    }
}
