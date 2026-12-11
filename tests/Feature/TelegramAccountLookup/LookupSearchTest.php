<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\TelegramAccountLookup\Models\TelegramLookupConversation;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * What the bot finds, and how it answers.
 *
 * The rule the tests exist to hold: an account outside the sender's scope and an
 * account that does not exist produce byte-identical replies.
 */
final class LookupSearchTest extends LookupTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->linkedUser('700100');
        $this->grant($this->user, ['classification_id' => $this->shams->id]);
    }

    private User $user;

    public function test_an_exact_account_number_returns_a_card(): void
    {
        $this->account('500', $this->zuhur);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('500', $text);
    }

    public function test_a_mini_account_number_is_found(): void
    {
        $this->account('M500', $this->zuhur);

        $this->say('M500');

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
        $this->assertStringContainsString('ميني', $this->telegram->lastText());
    }

    public function test_case_differences_do_not_matter(): void
    {
        $this->account('M500', $this->zuhur);

        $this->say('m500');

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_surrounding_and_inner_whitespace_is_normalised(): void
    {
        $this->account('500', $this->zuhur);

        $this->say("  500\u{200F} ");

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_each_device_identifier_matches_exactly(): void
    {
        $this->account('500', $this->zuhur, [
            'serial_number' => 'M1HT12345678',
            'kit_number' => 'KIT00011122',
            'ut_number' => 'ut00508d06-01c9851c-18cf9437',
            'acc_number' => 'ACC-1234-5678-90',
        ]);

        foreach (['ut00508d06-01c9851c-18cf9437', 'KIT00011122', 'M1HT12345678', 'ACC-1234-5678-90'] as $identifier) {
            $this->say($identifier);
            $this->assertStringContainsString(
                'تم العثور',
                $this->telegram->lastText(),
                "failed to match on: {$identifier}",
            );
        }
    }

    /**
     * The last digits of a UT no longer find the account.
     *
     * This test asserted the opposite: `cf9437` found this account through the
     * UT suffix search Levant Link documented ("the last 5 digits or more").
     * The owner retired it (2026-10-17) — a lookup names a terminal whole, or
     * it is not a UT lookup — so the same suffix that found a real account in
     * production now finds nothing. The complete id still does: the refusal
     * is the rule, not a bot that stopped finding UTs.
     */
    public function test_the_last_digits_of_a_ut_no_longer_find_the_account(): void
    {
        $this->account('500', $this->zuhur, ['ut_number' => 'ut00508d06-01c9851c-18cf9437']);

        $this->say('cf9437');
        $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText());

        $this->say('ut00508d06-01c9851c-18cf9437');
        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_a_middle_fragment_of_a_ut_does_not_match(): void
    {
        $this->account('500', $this->zuhur, ['ut_number' => 'ut00508d06-01c9851c-18cf9437']);

        $this->say('01c9851c');

        $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText());
    }

    /**
     * The account-name search is the one LIKE left, now that the UT suffix
     * search is gone, so the escape is pinned there. This used `%508d06`
     * against a UT through the suffix search.
     */
    public function test_a_wildcard_is_treated_as_a_literal(): void
    {
        config()->set('telegram_account_lookup.search.account_name_search', true);
        $this->account('500', $this->zuhur, ['account_name' => 'مدرسة الزهور']);

        // If LIKE metacharacters leaked through, each would match everything.
        foreach (['%%%', '___'] as $wildcards) {
            $this->say($wildcards);
            $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText(), $wildcards);
        }

        // Control: the same search does find by the name itself.
        $this->say('الزهور');
        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_an_account_outside_scope_reads_exactly_like_one_that_does_not_exist(): void
    {
        $this->account('M600', $this->center); // شركة الفرات — not granted

        $this->say('M600');
        $outsideScope = $this->telegram->lastText();

        $this->say('M601'); // does not exist at all
        $nonexistent = $this->telegram->lastText();

        // Byte-identical. Anything else is an existence oracle.
        $this->assertSame($nonexistent, $outsideScope);
    }

    public function test_several_matches_produce_a_numbered_list_and_a_pending_selection(): void
    {
        $this->twoNamedAlike();

        $this->say('مشترك');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('حساباً مطابقاً', $text);
        $this->assertStringContainsString('500', $text);
        $this->assertStringContainsString('501', $text);
        $this->assertDatabaseHas('telegram_lookup_conversations', ['chat_id' => '700100']);
    }

    public function test_a_numeric_reply_selects_from_the_pending_list(): void
    {
        $this->twoNamedAlike();
        $this->say('مشترك');

        $this->say('2');

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
        $this->assertStringContainsString('501', $this->telegram->lastText());
        // Answering consumes the selection.
        $this->assertDatabaseMissing('telegram_lookup_conversations', ['chat_id' => '700100']);
    }

    public function test_a_number_outside_the_list_is_searched_and_the_list_survives(): void
    {
        $this->twoNamedAlike();
        $this->say('مشترك');

        $this->say('9');

        // 9 is not a position in a two-item list, so it is a search — and it
        // found nothing. The list stays open and the reply says so.
        $text = $this->telegram->lastText();
        $this->assertStringContainsString('لا يوجد حساب مطابق', $text);
        $this->assertStringContainsString('القائمة السابقة ما زالت متاحة', $text);
        $this->assertDatabaseHas('telegram_lookup_conversations', ['chat_id' => '700100']);
    }

    public function test_an_account_number_pasted_while_a_list_is_open_is_still_a_search(): void
    {
        // Account numbers here are routinely three digits, so a short number
        // must not be swallowed as a menu position. `500` is account 500.
        $this->twoNamedAlike();
        $this->say('مشترك');

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('500', $text);
    }

    public function test_a_selection_is_revalidated_against_current_scope(): void
    {
        $this->twoNamedAlike();
        $this->say('مشترك');

        // The grant that produced the list is withdrawn before the answer.
        UserScopeGrant::query()->where('user_id', $this->user->id)->delete();

        $this->say('1');

        $this->assertStringContainsString('لا يوجد حساب مطابق', $this->telegram->lastText());
    }

    public function test_a_long_list_pages_forward_and_back(): void
    {
        config()->set('telegram_account_lookup.search.page_size', 2);
        foreach (['500', '501', '502'] as $i => $number) {
            $place = $i === 2 ? $this->amal : ($i === 1 ? $this->nur : $this->zuhur);
            $this->account($number, $place, ['account_name' => "مشترك {$number}"]);
        }
        config()->set('telegram_account_lookup.search.account_name_search', true);

        $this->say('مشترك');
        $this->assertStringContainsString('صفحة 1 من 2', $this->telegram->lastText());

        $this->say('0');
        $this->assertStringContainsString('صفحة 2 من 2', $this->telegram->lastText());

        $this->say('#');
        $this->assertStringContainsString('صفحة 1 من 2', $this->telegram->lastText());
    }

    public function test_more_matches_than_the_cap_asks_for_a_narrower_search(): void
    {
        config()->set('telegram_account_lookup.search.max_results', 2);
        foreach (['500', '501', '502'] as $i => $number) {
            $place = $i === 2 ? $this->amal : ($i === 1 ? $this->nur : $this->zuhur);
            $this->account($number, $place, ['account_name' => "مشترك {$number}"]);
        }
        config()->set('telegram_account_lookup.search.account_name_search', true);

        $this->say('مشترك');

        $this->assertStringContainsString('النتائج كثيرة', $this->telegram->lastText());
        $this->assertDatabaseMissing('telegram_lookup_conversations', ['chat_id' => '700100']);
    }

    public function test_an_expired_selection_is_dropped_and_the_text_searched_afresh(): void
    {
        $this->twoNamedAlike();
        $this->say('مشترك');
        TelegramLookupConversation::query()->update(['expires_at' => now()->subMinute()]);

        $this->say('500');

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_cancel_clears_a_pending_selection(): void
    {
        $this->twoNamedAlike();
        $this->say('مشترك');

        $this->say('/cancel');

        $this->assertStringContainsString('تم الإلغاء', $this->telegram->lastText());
        $this->assertDatabaseMissing('telegram_lookup_conversations', ['chat_id' => '700100']);
    }

    /**
     * Still findable — and no longer badged «غير متاح».
     *
     * The badge meant `availability_status`, the retired allocation concept;
     * the owner removed it from the card with the allocation lines
     * (2026-10-14). The search rule this guards is unchanged: an unavailable
     * account is found, not hidden.
     */
    public function test_an_unavailable_account_is_findable_and_labelled(): void
    {
        $this->account('500', $this->zuhur, ['availability_status' => AvailabilityStatus::Unavailable->value]);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringNotContainsString('غير متاح', $text);
        $this->assertStringNotContainsString('الإتاحة', $text);
    }

    public function test_an_archived_account_is_labelled_rather_than_hidden(): void
    {
        $this->account('500', $this->zuhur, ['is_active' => false]);

        $this->say('500');

        $this->assertStringContainsString('مؤرشف', $this->telegram->lastText());
    }

    public function test_an_unresolved_imported_value_is_labelled_not_presented_as_master_data(): void
    {
        $account = $this->account('500', $this->zuhur);
        $account->forceFill([
            'entity_id' => null,
            'pending_entity_name' => 'جهة غير مسجلة',
            'pending_entity_hash' => hash('sha256', 'جهة غير مسجلة'),
        ])->save();

        $this->say('500');

        $text = $this->telegram->lastText();
        // The badge stays: "this account has an imported value nobody has
        // linked yet" is a state worth flagging, and it carries no name.
        $this->assertStringContainsString('قيمة مستوردة غير مربوطة', $text);
        // The value itself does not. It used to be printed in the hierarchy
        // row, and an unresolved entity name is still an entity name.
        $this->assertStringNotContainsString('جهة غير مسجلة', $text);
    }

    public function test_help_lists_the_supported_identifiers(): void
    {
        $this->say('/help');

        $text = $this->telegram->lastText();
        foreach (['رقم الحساب', 'السيريال', 'KIT', 'ACC', 'UT'] as $fragment) {
            $this->assertStringContainsString($fragment, $text);
        }
        // It offered «أو آخر 5 خانات منه أو أكثر» while the UT suffix search
        // existed; a UT is now asked for whole, with or without its `ut`.
        $this->assertStringNotContainsString('آخر', $text);
        $this->assertStringContainsString('بدونها', $text);
    }

    public function test_start_explains_that_no_command_is_needed(): void
    {
        $this->say('/start');

        $this->assertStringContainsString('لا حاجة لأي أمر', $this->telegram->lastText());
    }

    public function test_input_longer_than_the_cap_is_refused(): void
    {
        config()->set('telegram_account_lookup.search.max_input_length', 10);

        $this->say(str_repeat('9', 11));

        $this->assertStringContainsString('النص طويل', $this->telegram->lastText());
    }

    /**
     * Two accounts one search returns together, for the chooser's tests.
     *
     * They shared a UT suffix (`99437`) while the suffix search existed. A
     * complete UT names one terminal, and the identifiers are unique, so the
     * route to a list is now the account-name search — off by default, on
     * here.
     */
    private function twoNamedAlike(): void
    {
        config()->set('telegram_account_lookup.search.account_name_search', true);
        $this->account('500', $this->zuhur, ['account_name' => 'مشترك أول']);
        $this->account('501', $this->nur, ['account_name' => 'مشترك ثانٍ']);
    }

    private function say(string $text): void
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', $text));
    }
}
