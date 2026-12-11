<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderIdentityResolver;
use App\Modules\StarlinkIntake\Services\Identity\BotSenderProvisioningService;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\InviteCollisionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Provisioning thirty Telegram senders without thirty manual onboardings.
 *
 * ## What was audited before any of this was built
 *
 * `SenderIdentityResolver::fromTelegramChat()` maps a chat to
 * `users.telegram_chat_id`, then requires the user is not disabled, the role is
 * `sender`, an ACTIVE `intake_senders` row is linked by `user_id`, and the
 * entity grants resolve. It reads neither `password_set_at` nor two-factor
 * enrolment — so a person who will only ever use the bot needs neither a
 * password ceremony nor a TOTP enrolment, and this import performs neither.
 *
 * The test at the bottom drives that resolver against a freshly provisioned
 * sender, so the claim is checked rather than asserted.
 *
 * ## What is deliberately not faked
 *
 * `password_set_at` stays null. It means "has set a web password", the senders
 * page derives a status from it and `InviteCollisionGuard` reads it as
 * "established". Stamping it would claim a credential nobody holds.
 */
final class BotSenderImportTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $first;

    private Entity $second;

    private User $admin;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.bot_sender_email_domain', 'bot-senders.invalid');

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->first = $this->entity($this->classification, 'A115');
        $this->second = $this->entity($this->classification, 'A116');
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->file = tempnam(sys_get_temp_dir(), 'roster').'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    // ---- the ordinary case ---------------------------------------------------

    public function test_a_dry_run_reports_without_writing_anything(): void
    {
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);

        $this->artisan('intake:import-bot-senders', $this->args())->assertSuccessful();

        $this->assertSame(0, User::where('telegram_chat_id', '111')->count(), 'the dry run wrote a user');
        $this->assertSame(0, IntakeSender::count(), 'the dry run wrote a sender');
    }

    public function test_apply_provisions_a_bot_ready_sender(): void
    {
        Mail::fake();
        Notification::fake();
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $user = User::where('telegram_chat_id', '111')->firstOrFail();
        $this->assertSame(User::ROLE_SENDER, $user->role);
        $this->assertSame('أحمد علي', $user->name);
        $this->assertSame('tg-111@bot-senders.invalid', $user->email);

        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('111', $sender->telegram_id);
        $this->assertTrue((bool) $sender->is_active);
        $this->assertSame('أحمد علي', $sender->label);

        $this->assertSame([$this->first->id], $this->grants($user));

        // Nothing was mailed and nobody was invited: these people are not being
        // onboarded to the web at all.
        $this->assertSame(0, UserInvite::count(), 'an invitation was created for a bot-only sender');
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_no_password_or_two_factor_ceremony_is_required(): void
    {
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $user = User::where('telegram_chat_id', '111')->firstOrFail();

        // Honest, not tidy: they have not set a web password, so the marker
        // that says they have stays null.
        $this->assertNull($user->password_set_at, 'a web credential state was faked');
        $this->assertFalse($user->hasTwoFactorEnrolled(), 'a bot-only sender was enrolled in TOTP');
        // The hash exists because the column and the auth stack want one, and
        // it is not a shared literal.
        $this->assertNotSame('', (string) $user->password);
    }

    public function test_the_provisioned_sender_is_recognised_by_the_bot(): void
    {
        // The claim the whole feature rests on, driven through the real
        // resolver rather than asserted about it.
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $resolved = app(SenderIdentityResolver::class)->fromTelegramChat('111');

        $this->assertNull($resolved['reason'], 'the bot refused a sender this import just created');
        $this->assertNotNull($resolved['identity']);
    }

    public function test_the_synthetic_address_is_derived_from_the_id_and_never_the_username(): void
    {
        $this->assertSame('tg-111@bot-senders.invalid', BotSenderProvisioningService::emailFor('111'));
        $this->assertSame(
            BotSenderProvisioningService::emailFor('111'),
            BotSenderProvisioningService::emailFor(' 111 '),
            'the address is not sensitive to padding',
        );
        $this->assertNotSame(
            BotSenderProvisioningService::emailFor('111'),
            BotSenderProvisioningService::emailFor('112'),
        );
    }

    public function test_a_synthetic_address_can_never_be_invited(): void
    {
        // A username can be renamed by its owner; a synthetic address is not a
        // mailbox anybody controls, so it must not be mistaken for one.
        $this->expectExceptionMessage(InviteCollisionGuard::ERR_SYNTHETIC);

        app(InviteCollisionGuard::class)->assertInvitable(
            BotSenderProvisioningService::emailFor('111'),
            User::ROLE_SENDER,
        );
    }

    // ---- refusals ------------------------------------------------------------

    public function test_an_entity_outside_the_classification_is_refused(): void
    {
        $other = Classification::create(['name' => 'تصنيف ب']);
        $this->entity($other, 'B900');
        $this->roster([['B900', '@one', '111', 'أحمد']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();

        $this->assertSame(0, User::where('telegram_chat_id', '111')->count());
    }

    public function test_an_unknown_entity_is_refused_rather_than_matched_loosely(): void
    {
        // No fuzzy matching. A near miss is a failure, because a wrong branch
        // is an authorisation given to the wrong people.
        $this->roster([['A11', '@one', '111', 'أحمد']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();
        $this->assertSame(0, IntakeSender::count());
    }

    public function test_the_same_telegram_id_twice_in_one_file_is_refused(): void
    {
        $this->roster([
            ['A115', '@one', '111', 'أحمد'],
            ['A116', '@two', '111', 'أحمد'],
        ]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();

        // The first row still applied; the second is refused rather than
        // silently moving the person to another branch.
        $this->assertSame([$this->first->id], $this->grants(User::where('telegram_chat_id', '111')->firstOrFail()));
    }

    public function test_a_telegram_id_already_on_another_user_is_refused(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $other->forceFill(['telegram_chat_id' => '111', 'telegram_linked_at' => now()])->save();
        $this->roster([['A115', '@one', '111', 'أحمد']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();

        $this->assertSame(User::ROLE_EMPLOYEE, $other->fresh()->role, 'an unrelated account was re-roled');
        $this->assertSame(0, IntakeSender::count());
    }

    public function test_a_telegram_id_already_on_another_sender_is_refused(): void
    {
        $stranger = User::factory()->create(['role' => User::ROLE_SENDER]);
        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $stranger->id,
            'telegram_id' => '111',
            'label' => 'شخص آخر',
            'entity_id' => $this->first->id,
            'classification_id' => $this->classification->id,
            'is_active' => true,
        ])->save();
        $this->roster([['A115', '@one', '111', 'أحمد']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();

        $this->assertSame(1, IntakeSender::count(), 'a second allow-list row was created for one chat');
        $this->assertSame($stranger->id, (int) $sender->fresh()->user_id, 'an existing row was taken over');
    }

    public function test_an_unresolved_row_is_refused_and_never_guessed(): void
    {
        $this->rosterRaw([
            ['A115', '@ghost', '', '', 'not_found', 'not_found'],
        ]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();
        $this->assertSame(0, IntakeSender::count());
    }

    public function test_a_row_with_no_display_name_is_refused_rather_than_substituted(): void
    {
        // The name becomes the account name and the allow-list label for good.
        $this->roster([['A115', '@one', '111', '']]);

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();
        $this->assertSame(0, User::where('telegram_chat_id', '111')->count());
    }

    // ---- rerunning -----------------------------------------------------------

    public function test_rerunning_the_same_file_changes_nothing(): void
    {
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $user = User::where('telegram_chat_id', '111')->firstOrFail();
        $before = [$user->name, $user->password, $user->email, $this->grants($user)];

        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $after = User::where('telegram_chat_id', '111')->firstOrFail();
        $this->assertSame($before, [$after->name, $after->password, $after->email, $this->grants($after)]);
        $this->assertSame(1, IntakeSender::count(), 'a rerun created a second allow-list row');
        $this->assertSame(1, User::where('telegram_chat_id', '111')->count());
    }

    public function test_a_new_branch_for_an_existing_sender_is_refused_by_default(): void
    {
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $this->roster([['A116', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertFailed();

        $this->assertSame(
            [$this->first->id],
            $this->grants(User::where('telegram_chat_id', '111')->firstOrFail()),
            'an import widened somebody access without being asked to',
        );
    }

    public function test_the_extend_flag_adds_a_branch_without_removing_the_others(): void
    {
        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $this->roster([['A116', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true, extend: true))->assertSuccessful();

        $this->assertSame(
            [$this->first->id, $this->second->id],
            $this->grants(User::where('telegram_chat_id', '111')->firstOrFail()),
        );
    }

    public function test_an_import_never_touches_somebody_elses_grants(): void
    {
        $bystander = User::factory()->create(['role' => User::ROLE_SENDER]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $bystander->id,
            'scope_key' => 'e:'.$this->second->id,
            'entity_id' => $this->second->id,
            'granted_at' => now(),
        ])->save();

        $this->roster([['A115', '@one', '111', 'أحمد علي']]);
        $this->artisan('intake:import-bot-senders', $this->args(apply: true))->assertSuccessful();

        $this->assertSame([$this->second->id], $this->grants($bystander));
    }

    // ---- helpers -------------------------------------------------------------

    /** @return list<int> */
    private function grants(User $user): array
    {
        return UserScopeGrant::where('user_id', $user->id)->whereNotNull('entity_id')
            ->pluck('entity_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    /** @return array<string,mixed> */
    private function args(bool $apply = false, bool $extend = false): array
    {
        return array_filter([
            'file' => $this->file,
            '--classification' => (string) $this->classification->id,
            '--actor' => (string) $this->admin->id,
            '--apply' => $apply,
            '--extend-existing-scopes' => $extend,
        ]);
    }

    /** @param list<array{0:string,1:string,2:string,3:string}> $rows */
    private function roster(array $rows): void
    {
        $this->rosterRaw(array_map(
            fn (array $r): array => [$r[0], $r[1], $r[2], $r[3], 'ok', ''],
            $rows,
        ));
    }

    /** @param list<array<int,string>> $rows */
    private function rosterRaw(array $rows): void
    {
        $handle = fopen($this->file, 'wb');
        fputcsv($handle, [
            'row', 'entity', 'telegram_username', 'telegram_user_id',
            'display_name', 'generated_email', 'resolution_status', 'resolution_error',
        ]);
        foreach ($rows as $index => $row) {
            fputcsv($handle, [
                $index + 2, $row[0], $row[1], $row[2], $row[3],
                $row[2] === '' ? '' : BotSenderProvisioningService::emailFor($row[2]),
                $row[4] ?? 'ok', $row[5] ?? '',
            ]);
        }
        fclose($handle);
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }
}
