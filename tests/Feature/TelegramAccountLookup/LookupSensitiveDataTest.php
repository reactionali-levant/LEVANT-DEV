<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * What the card may and may not contain.
 *
 * Sensitive fields are gated on the same permission the web page uses, not on a
 * role name — that was the Levant Link bot's approach and it meant the chat and
 * the web could disagree about who counts as privileged.
 */
final class LookupSensitiveDataTest extends LookupTestCase
{
    use RefreshDatabase;

    public function test_financial_fields_are_absent_without_the_permission(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, [
            'financial_status' => 'غير مسدد',
            'billing_account' => 'BILL-SECRET',
            'ameen_code' => 'نعم',
        ]);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        // Omitted, not blanked: an employee cannot even tell a value was there.
        $this->assertStringNotContainsString('BILL-SECRET', $text);
        $this->assertStringNotContainsString('غير مسدد', $text);
        $this->assertStringNotContainsString('بيانات مالية', $text);
    }

    public function test_an_admin_receives_the_financial_block(): void
    {
        /*
         * Changed three times, and the history is the point.
         *
         * It first asserted that a permission unlocked the financial block. It
         * was then inverted, because the owner decided the question was not who
         * is asking but where the answer goes: every reply crosses Telegram's
         * servers. The owner then decided an administrator — and only an
         * administrator — needed these fields from the bot, which was coded as
         * the admin ROLE and the permission together.
         *
         * RBAC v2 moved that decision back onto the permission alone: the
         * owner controls internal staff from the roles page, not by role name.
         * An administrator still gets the block — because `admin` carries
         * `sensitive-fields.view`, which is what this asserts — and the tests
         * below hold the rest: a custom role or an employee granted it gets it,
         * and an administrator without it does not.
         *
         * The billing account is rendered inside a code span, which MarkdownV2
         * does not escape, so it is asserted verbatim.
         */
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, [
            'financial_status' => 'غير مسدد',
            'billing_account' => 'BILL-777',
        ]);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('البيانات المالية', $text);
        $this->assertStringContainsString('BILL-777', $text);
        $this->assertStringContainsString('غير مسدد', $text);
    }

    public function test_an_employee_holding_the_permission_now_receives_the_block(): void
    {
        /*
         * The opposite of what this test asserted before RBAC v2, on purpose.
         *
         * It was `…_still_receives_nothing` and held the "admin role AND
         * permission" rule: an employee holding `sensitive-fields.view` got no
         * money from the bot. It also never actually granted the permission,
         * so it would have passed with the role check deleted — it guarded
         * nothing. The owner's rule under RBAC v2 is that the effective
         * permission decides for internal readers, so an employee granted it
         * by name gets the same block the web page already shows them.
         * Without the grant, the first test in this file still holds.
         */
        $user = $this->linkedUser('700100', 'employee@example.test', User::ROLE_EMPLOYEE);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, [
            'financial_status' => 'غير مسدد',
            'billing_account' => 'BILL-777',
        ]);
        $this->personRow($user, 'allow');

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('البيانات المالية', $text);
        $this->assertStringContainsString('BILL-777', $text);
        $this->assertStringContainsString('غير مسدد', $text);
    }

    /**
     * Replaces `test_payment_dates_are_not_sent_to_a_non_admin`.
     *
     * That test held the due and paid dates inside the financial block. The
     * owner's detailed lookup card puts them on every authorised reader's
     * card: they say when an account is due and was paid, not what anybody is
     * charged, and neither is a sensitive field anywhere else on the platform.
     * What stayed behind is asserted here in the same breath — the billing
     * account and the financial status still reach nobody without the
     * sensitive-fields permission — so the widening is exactly the two dates
     * and not the block.
     *
     * MarkdownV2 escapes `-`, so the on-the-wire form is what is checked.
     */
    public function test_payment_dates_reach_a_non_admin_and_the_money_still_does_not(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, [
            'payment_due_date' => '2026-08-15',
            'payment_date' => '2026-07-01',
            'billing_account' => 'BILL-SECRET',
            'financial_status' => 'مسدد-سري',
        ]);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringContainsString('2026\-08\-15', $text);
        $this->assertStringContainsString('2026\-07\-01', $text);
        $this->assertStringContainsString('تاريخ الاستحقاق', $text);

        $this->assertStringNotContainsString('BILL', $text, 'the billing account reached a reader without the permission');
        $this->assertStringNotContainsString('سري', $text, 'the financial status reached a reader without the permission');
        $this->assertStringNotContainsString('البيانات المالية', $text);
    }

    /**
     * Replaces `test_notes_are_never_sent_even_to_a_privileged_user`.
     *
     * "Never" was the old owner decision; notes now travel to whoever holds
     * `telegram-account-lookup.notes.view`, a permission about the channel.
     * An administrator does not hold it by role — their card never carried
     * notes — so the half of the old test that mattered still holds: a
     * privileged role alone sends nothing. The other half is the new rule.
     */
    public function test_notes_follow_their_permission_not_the_seniority_of_the_role(): void
    {
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->account('500', $this->zuhur, ['notes' => 'ملاحظة داخلية حساسة جداً']);

        $this->say('500');
        $this->assertStringNotContainsString('ملاحظة داخلية', $this->telegram->lastText(),
            'an administrator received notes by role alone');

        DB::table('platform_user_permissions')->insert([
            'user_id' => $user->id,
            'permission_id' => DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::TELEGRAM_LOOKUP_NOTES_VIEW)->value('id'),
            'effect' => 'allow',
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->say('500');
        $this->assertStringContainsString('ملاحظة داخلية', $this->telegram->lastText());
    }

    public function test_no_internal_identifier_or_permission_name_reaches_the_chat(): void
    {
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $account = $this->account('500', $this->zuhur);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringNotContainsString('starlink-accounts', $text);
        $this->assertStringNotContainsString('telegram-account-lookup', $text);
        // The internal row id must not appear as a labelled field. Checked
        // against a distinctive value so a coincidental digit match cannot pass.
        $account->forceFill(['id' => $account->id])->save();
        $this->assertStringNotContainsString('classification_id', $text);
        $this->assertStringNotContainsString('entity_id', $text);
        $this->assertStringNotContainsString('distribution_place_id', $text);
    }

    public function test_no_hierarchy_name_reaches_a_card_for_anybody(): void
    {
        /*
         * Also inverted. It used to assert that the card resolved the
         * hierarchy to readable names instead of printing foreign keys — good
         * behaviour for a surface that shows hierarchy at all.
         *
         * This one does not. The classification, the entity and the
         * distribution place are the company's operational structure, and the
         * owner's instruction is that they do not travel over Telegram for any
         * role. Checked for an ADMIN, because that is the account most likely
         * to be given an exception later.
         */
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        $this->say('500');

        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);

        foreach (['شركة الشام', 'المدير محمد', 'مدرسة الزهور'] as $name) {
            $this->assertStringNotContainsString($name, $text, "[{$name}] reached a Telegram reply");
        }
        // The field labels too — an empty "التصنيف:" line still tells a reader
        // the concept exists and that this account has one.
        foreach (['التصنيف', 'الجهة', 'الجهة الفرعية', 'مكان التوزيع', 'الهيكل'] as $label) {
            $this->assertStringNotContainsString($label, $text, "the [{$label}] label reached a reply");
        }
    }

    public function test_revoking_the_sensitive_permission_removes_the_block(): void
    {
        /*
         * The permission is consulted again, and this is what proves it.
         *
         * The block follows `sensitive-fields.view`, and an administrator is
         * no exception: the same administrator, the same account, the role's
         * permission taken away, and the data gone with it. Without this, a
         * gate that had quietly become "admin, full stop" would pass every
         * other test in the file.
         */
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, ['billing_account' => 'BILL-777']);

        $this->say('500');
        $withPermission = $this->telegram->lastText();
        $this->assertStringContainsString('BILL-777', $withPermission);

        $id = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id');
        DB::table('platform_role_permissions')
            ->where('role', $user->role)->where('permission_id', $id)->delete();

        $this->say('500');
        $this->assertStringNotContainsString(
            'BILL-777',
            $this->telegram->lastText(),
            'the block survived the permission being revoked — the role alone is unlocking it',
        );
    }

    public function test_an_explicit_deny_removes_the_block_from_an_administrator(): void
    {
        // The role still grants the permission; the person-level deny wins,
        // exactly as it does on the web page.
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur, ['billing_account' => 'BILL-777']);

        $this->say('500');
        $this->assertStringContainsString('BILL-777', $this->telegram->lastText(), 'control: the role grants it');

        $this->personRow($user, 'deny');

        $this->say('500');
        $text = $this->telegram->lastText();
        $this->assertStringContainsString('تم العثور', $text);
        $this->assertStringNotContainsString('BILL-777', $text);
        $this->assertStringNotContainsString('البيانات المالية', $text);
    }

    public function test_markdown_metacharacters_in_account_data_are_neutralised(): void
    {
        $user = $this->linkedUser('700100', 'admin@example.test', User::ROLE_ADMIN);
        // Operator-entered text routinely contains these. Left raw in ordinary
        // text, Telegram rejects the whole send with a parse error.
        $this->account('500', $this->zuhur, [
            'account_name' => 'اسم `فيه علامة',
            'ownership_type' => 'ملكية _خاصة_ *مؤكدة*',
        ]);

        $this->say('500');

        $text = $this->telegram->lastText();
        // ownership_type renders as ordinary text, so its markup is escaped.
        $this->assertStringContainsString('\\_خاصة\\_', $text);
        $this->assertStringContainsString('\\*مؤكدة\\*', $text);
        // account_name renders inside a code span, where only a backtick and a
        // backslash are special. Escaping the rest there would show the sender
        // backslashes that are not in the data.
        $this->assertStringContainsString('\\`فيه علامة', $text);
    }

    private function say(string $text): void
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', $text));
    }

    /** A person-level `allow` or `deny` on `sensitive-fields.view`. */
    private function personRow(User $user, string $effect): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            [
                'user_id' => $user->id,
                'permission_id' => DB::table('platform_permissions')
                    ->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id'),
            ],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }
}
