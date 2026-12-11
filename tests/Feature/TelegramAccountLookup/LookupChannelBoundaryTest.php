<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\TelegramAccountLookup\Services\AccountCardFormatter;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What may cross Telegram, asserted as one rule rather than field by field.
 *
 * The other tests in this directory check a role sees the right things. This
 * one checks something different and, for a third-party channel, more
 * important: that a named set of values never appears in an outgoing message
 * **whoever asked and whatever they hold**.
 *
 * The distinction matters because every previous version of this rule was
 * about the reader. Hierarchy was hidden from a supervisor and shown to an
 * admin; financial data was gated on `accounts.view_sensitive`. Both answered
 * "who is asking". The hierarchy rule answers a different question — where
 * does the reply go — and a message that has left for Telegram is in their
 * storage and in a chat history on a phone this company does not administer.
 * Seniority does not change that.
 *
 * The financial columns are no longer part of this rule. The owner decided
 * internal readers may have them from the bot — first administrators only,
 * then, under RBAC v2, whoever holds `sensitive-fields.view` — so they moved
 * out of PLANTED and into `LookupSensitiveDataTest` and
 * `FinancialBlockPermissionTest`, which check both halves of that boundary. `ameen_code` stays: nothing asked for
 * it and it was never in scope.
 *
 * The hierarchy is what this file is now about, and it has no exception for
 * seniority — the loop below still runs an administrator through it.
 *
 * Written as a loop over every entry point rather than as one assertion per
 * field, because the way this regresses is a new command or a new line in a
 * formatter, not somebody editing an existing assertion.
 */
final class LookupChannelBoundaryTest extends LookupTestCase
{
    use RefreshDatabase;

    /** Distinctive values planted in every excluded column. */
    private const PLANTED = [
        'ameen_code' => 'TEMPSECRET',
    ];

    /**
     * Every role that can reach the bot at all, most-privileged first.
     *
     * @return array<string,array{string}>
     */
    public static function readers(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
        ];
    }

    #[DataProvider('readers')]
    public function test_no_excluded_value_crosses_the_channel_for_any_role(string $role): void
    {
        $user = $this->linkedUser('700100', "{$role}@example.test", $role);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, self::PLANTED);

        $this->say('500');
        $text = $this->telegram->lastText();

        // It found the account — otherwise every assertion below passes on an
        // error message, which is the failure mode this whole session has been
        // about.
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('500', $text);

        foreach (self::PLANTED as $column => $value) {
            $this->assertStringNotContainsString($value, $text, "[{$column}] crossed for {$role}");
        }

        // The hierarchy, by the names the fixture gives it.
        foreach (['شركة الشام', 'المدير محمد', 'مدرسة الزهور'] as $name) {
            $this->assertStringNotContainsString($name, $text, "[{$name}] crossed for {$role}");
        }

        // And the labels, because an empty row still discloses the concept and
        // that this account has one. The financial labels are gone from this
        // list: a holder of the sensitive permission — an administrator by
        // role — is meant to see them now, and asserting their absence here
        // would contradict `LookupSensitiveDataTest`.
        foreach (['التصنيف', 'الجهة', 'الجهة الفرعية', 'مكان التوزيع', 'الهيكل'] as $label) {
            $this->assertStringNotContainsString($label, $text, "the [{$label}] label crossed for {$role}");
        }
    }

    public function test_the_chooser_does_not_name_a_place_either(): void
    {
        /*
         * The leak that was easiest to miss. Every card was checked and the
         * multi-result list was not — and it printed the entity name beside
         * each account number, so one search that matched ten accounts
         * disclosed ten of them at once, without anybody opening a thing.
         */
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        // A shared account-name fragment is how a search legitimately returns
        // more than one account — the same route the chooser tests use. It
        // was a shared UT suffix until that search was retired (2026-10-17).
        config()->set('telegram_account_lookup.search.account_name_search', true);
        $this->account('500', $this->zuhur, ['account_name' => 'مشترك أول']);
        $this->account('501', $this->nur, ['account_name' => 'مشترك ثانٍ']);

        $this->say('مشترك');

        $text = $this->telegram->lastText();

        // Proof the chooser is what is being measured. Without this the
        // assertions below pass just as happily against "no account found",
        // which is exactly how a test ends up guarding nothing.
        $this->assertStringContainsString('حساباً مطابقاً', $text);
        $this->assertStringContainsString('500', $text);
        $this->assertStringContainsString('501', $text);

        foreach (['شركة الشام', 'المدير محمد', 'مدرسة الزهور', 'مدرسة النور'] as $name) {
            $this->assertStringNotContainsString($name, $text, "[{$name}] reached the chooser");
        }
    }

    private function say(string $text): void
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', $text));
    }

    public function test_a_held_device_is_never_labelled_with_the_bare_word_reserved(): void
    {
        /*
         * `محجوز` belongs to the service status now, where it means "this
         * device was put into the activation inventory". `allocation_status =
         * reserved` meant the opposite — a request has already taken it.
         *
         * This used to assert the card said «محجوز لتفعيل جارٍ» under
         * «حالة المخزون». The owner removed the allocation lines from the card
         * (2026-10-14), so the held state is not printed at all; what stays is
         * the rule that the bare word never labels it. The assertion is on the
         * whole card, because the failure mode is the word appearing anywhere.
         */
        $user = $this->linkedUser('700100', 'ops@example.test', User::ROLE_EMPLOYEE);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('720', $this->zuhur, [
            'allocation_status' => 'reserved',
            'reserved_at' => now(),
        ]);

        $this->say('720');
        $text = $this->telegram->lastText();

        $this->assertStringContainsString('حالة الخدمة', $text, 'the control: the card was sent');
        $this->assertStringNotContainsString('حالة المخزون', $text);
        $this->assertDoesNotMatchRegularExpression(
            '/محجوز(?! لتفعيل)/u',
            $text,
            'the bare word محجوز is back on a held device',
        );
    }

    /**
     * No allocation state is printed, whatever the account carries.
     *
     * This was the control for the test above: an account still in the V1
     * inventory said «متاح للتفعيل». Since 2026-10-14 the card prints none of
     * «الإتاحة», «حالة المخزون» or «حالة المخزون التقنية» — they described the
     * retired allocation queue and confused the reader — so an inventory
     * account's card carries none of them either, and «حالة الخدمة» stays.
     */
    public function test_an_account_in_the_inventory_still_says_so(): void
    {
        $user = $this->linkedUser('700100', 'ops2@example.test', User::ROLE_EMPLOYEE);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('721', $this->zuhur, [
            'allocation_status' => 'available',
            'allocation_order' => 7,
        ]);

        $this->say('721');
        $text = $this->telegram->lastText();

        $this->assertStringContainsString('حالة الخدمة', $text, 'the control: the card was sent');
        foreach (['متاح للتفعيل', 'حالة المخزون', 'الإتاحة'] as $retired) {
            $this->assertStringNotContainsString($retired, $text);
        }
    }

    /**
     * ARCH-08. A V2 account carries `allocation_status = disabled` by default
     * and no technical inventory status, and the full card told every one of
     * them «حالة المخزون: غير متاح». Neither retired line is printed for it —
     * nor, since 2026-10-14, for any account (the two tests above).
     */
    public function test_a_v2_account_is_not_told_it_is_unavailable_inventory(): void
    {
        $user = $this->linkedUser('700100', 'ops3@example.test', User::ROLE_EMPLOYEE);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('722', $this->zuhur, ['allocation_status' => 'disabled', 'inventory_service_status' => null]);

        $this->say('722');
        $text = $this->telegram->lastText();

        $this->assertStringContainsString('حالة الخدمة', $text, 'the control: the operational block is still there');
        $this->assertStringNotContainsString('حالة المخزون', $text);
    }

    public function test_the_excluded_list_and_the_sent_list_do_not_overlap(): void
    {
        // A structural check on the two constants, so the rule cannot be
        // broken by adding a field to the projection without noticing it is
        // one of the forbidden ones.
        $overlap = array_intersect(
            AccountCardFormatter::RESTRICTED_KEYS,
            AccountCardFormatter::NEVER_SENT,
        );

        $this->assertSame(
            [],
            array_values($overlap),
            'a field is listed as both sendable and never-sent: '.implode(', ', $overlap),
        );
    }
}
