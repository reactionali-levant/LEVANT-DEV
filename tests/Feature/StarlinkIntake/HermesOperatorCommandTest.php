<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestOfferCards;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityVerifier;
use App\Modules\StarlinkIntake\Services\Identity\OperatorTelegramBinding;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * `intake:hermes-operator` — the one audited path that provisions and revokes
 * the dormant Hermes org-wide operator.
 *
 * These pin the trust gates the two independent reviews required: non-interactivity
 * is made true by CONSTRUCTION (a usable password with a cleared marker is
 * neutralised, not trusted); every human signal refuses and is audited; the
 * token carries only the explicit agent abilities (never `*`); the flag is the
 * not-fillable `forceFill`; provision and revoke are atomic with their audit;
 * revoke refuses a non-Hermes identity, releases owned work, and records the
 * count under a key the deny-list does not redact; and a declined confirmation
 * exits non-zero.
 */
final class HermesOperatorCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(IntakeTelegramClient::class, new FakeIntakeTelegramClient);
    }

    public function test_it_provisions_a_clean_service_identity_with_explicit_abilities(): void
    {
        [$user, $operator] = $this->serviceIdentity();

        $this->artisan('intake:hermes-operator', [
            'email' => $user->email, '--abilities' => 'read,operate', '--ttl-hours' => '6', '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($operator->fresh()->operates_all_classifications);

        $token = $user->fresh()->tokens()->latest('id')->first();
        $this->assertNotNull($token);
        $abilities = (array) $token->abilities;
        $this->assertEqualsCanonicalizing(
            [PairingService::INTAKE_READ_ABILITY, PairingService::INTAKE_OPERATE_ABILITY],
            $abilities,
        );
        $this->assertNotContains('*', $abilities);
        $this->assertNotNull($token->expires_at);
        $this->assertTrue($token->expires_at->lessThanOrEqualTo(now()->addHours(6)->addMinute()));

        // Audited with a null actor (a human at a shell, not Hermes), the target
        // user, and no secret key.
        $row = AuditEvent::where('action', 'intake.hermes.provisioned')->sole();
        $this->assertSame('success', $row->result);
        $this->assertNull($row->actor_user_id ?? $row->user_id ?? null);
        $this->assertSame($user->id, $row->metadata['target_user_id'] ?? null);
        $this->assertSame('console', $row->metadata['via'] ?? null);
        foreach (array_keys($row->metadata) as $key) {
            $this->assertDoesNotMatchRegularExpression('/token|password|secret/i', (string) $key, 'no secret key in audit metadata');
        }
    }

    public function test_default_abilities_are_read_only(): void
    {
        [$user] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(0);
        $this->assertSame([PairingService::INTAKE_READ_ABILITY], (array) $user->fresh()->tokens()->latest('id')->first()->abilities);
    }

    public function test_provisioning_neutralises_a_usable_password_with_a_cleared_marker(): void
    {
        // The finding-1 scenario: an admin password-reset leaves a USABLE hash
        // with password_set_at null. The command must not trust the marker; it
        // overwrites the password so the identity provably cannot sign in.
        [$user] = $this->serviceIdentity();
        $user->forceFill(['password' => Hash::make('temp-reset-password'), 'password_set_at' => null])->save();
        $this->assertTrue(Hash::check('temp-reset-password', $user->fresh()->password), 'fixture: the password is usable');

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(0);

        $this->assertFalse(Hash::check('temp-reset-password', $user->fresh()->password), 'the password was neutralised');
        $this->assertNull($user->fresh()->password_set_at);
    }

    public function test_reprovisioning_rotates_the_token(): void
    {
        [$user] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--abilities' => 'read', '--force' => true])->assertExitCode(0);
        $first = $user->fresh()->tokens()->latest('id')->first();

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--abilities' => 'operate', '--force' => true])->assertExitCode(0);

        $tokens = $user->fresh()->tokens;
        $this->assertCount(1, $tokens);
        $this->assertNull(PersonalAccessToken::find($first->id));
        $this->assertSame([PairingService::INTAKE_OPERATE_ABILITY], (array) $tokens->first()->abilities);
    }

    #[DataProvider('humanSignals')]
    public function test_it_refuses_a_human_signal_and_audits_the_denial(callable $makeHuman, string $reason): void
    {
        [$user, $operator] = $this->serviceIdentity();
        $makeHuman($user);

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(1);

        $this->assertFalse($operator->fresh()->operates_all_classifications);
        $this->assertSame(0, $this->agentTokenCount($user), 'nothing minted on a refusal');
        $this->assertSame($reason, AuditEvent::where('action', 'intake.hermes.denied')->sole()->metadata['reason'] ?? null);
    }

    public static function humanSignals(): array
    {
        return [
            'admin' => [fn (User $u) => $u->forceFill(['is_admin' => true, 'role' => User::ROLE_ADMIN])->save(), 'is_admin'],
            'web password' => [fn (User $u) => $u->forceFill(['password_set_at' => now()])->save(), 'has_web_password'],
            'linked chat' => [fn (User $u) => $u->forceFill(['telegram_chat_id' => '777001'])->save(), 'has_linked_chat'],
            'has logged in' => [fn (User $u) => $u->forceFill(['last_login_at' => now()])->save(), 'has_logged_in'],
            'disabled' => [fn (User $u) => $u->forceFill(['disabled_at' => now()])->save(), 'user_disabled'],
        ];
    }

    public function test_it_refuses_a_user_with_no_active_operator_row(): void
    {
        $user = User::factory()->create(['password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(1);

        IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => (string) random_int(100000, 999999), 'is_active' => false]);
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(1);
        $this->assertSame(0, $this->agentTokenCount($user));
    }

    public function test_create_operator_mints_a_service_operator_without_a_chat(): void
    {
        // A clean, never-logged-in service user with NO operator row.
        $user = User::factory()->create([
            'email' => 'hermes-new@agent.test', 'password_set_at' => null,
            'telegram_chat_id' => null, 'last_login_at' => null,
        ]);
        $this->assertSame(0, IntakeOperator::query()->where('user_id', $user->id)->count(), 'fixture: no operator');

        $this->artisan('intake:hermes-operator', [
            'email' => $user->email, '--abilities' => 'read', '--create-operator' => true, '--force' => true,
        ])->assertExitCode(0);

        $operator = IntakeOperator::query()->where('user_id', $user->id)->sole();
        $this->assertTrue((bool) $operator->is_active, 'the service operator is active');
        $this->assertTrue((bool) $operator->operates_all_classifications, 'org-wide');
        // The chat is the repo's existing chat-less placeholder `pending:<id>`,
        // not a bespoke sentinel: `IntakeIdentityLinkGuard::chatOf()` reads it as
        // "no chat" (so reactivation is not blocked and the admin page shows
        // "unlinked"), and the `^\d{1,32}$` send gate rejects it (so no bot card).
        $this->assertSame('pending:'.$user->id, $operator->telegram_id);
        $this->assertDoesNotMatchRegularExpression('/^\d{1,32}$/', (string) $operator->telegram_id);

        $this->assertSame([PairingService::INTAKE_READ_ABILITY], (array) $user->fresh()->tokens()->latest('id')->first()->abilities);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.hermes.operator_created', 'result' => 'success']);

        // The created service operator is a clean identity to the estate verifier
        // — its chat-less placeholder does not trip the chat-binding checks
        // (skipped for a service identity), so it raises no finding.
        $report = app(IntakeIdentityVerifier::class)->forEstate();
        $this->assertNull(
            collect($report['operators'])->firstWhere('id', $operator->id),
            'the created service operator raises no verifier finding',
        );

        // Control for the assertNull above: the verifier IS capable of flagging
        // this operator — give its user a password and a finding appears — so the
        // clean-pass is meaningful, not vacuous.
        $user->forceFill(['password_set_at' => now()])->save();
        $flagged = app(IntakeIdentityVerifier::class)->forEstate();
        $this->assertNotNull(
            collect($flagged['operators'])->firstWhere('id', $operator->id),
            'control: an interactive signal on the user does raise a verifier finding',
        );
    }

    public function test_create_operator_is_idempotent(): void
    {
        // A second --create-operator run must reuse the row, not create a second
        // one and not re-audit operator_created (the under-lock re-query by
        // user_id, not a stale key, is what makes this hold).
        $user = User::factory()->create([
            'email' => 'hermes-idem@agent.test', 'password_set_at' => null,
            'telegram_chat_id' => null, 'last_login_at' => null,
        ]);

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--create-operator' => true, '--force' => true])->assertExitCode(0);
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--create-operator' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame(1, IntakeOperator::query()->where('user_id', $user->id)->count(), 'no second operator row');
        $this->assertSame(1, AuditEvent::where('action', 'intake.hermes.operator_created')->count(), 'operator_created audited once');
        $this->assertSame(1, $this->agentTokenCount($user->fresh()), 'the second run rotated, not accumulated');
    }

    public function test_an_inactive_row_is_refused_as_operator_inactive_even_with_create_operator(): void
    {
        // An existing INACTIVE row is never silently reactivated, even under
        // --create-operator; it is refused by its own reason and not duplicated.
        $user = User::factory()->create(['password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => (string) random_int(100000, 999999), 'is_active' => false,
        ]);

        $this->artisan('intake:hermes-operator', [
            'email' => $user->email, '--create-operator' => true, '--force' => true,
        ])->assertExitCode(1);

        $this->assertFalse((bool) $operator->fresh()->is_active, 'the inactive row was not reactivated');
        $this->assertSame(1, IntakeOperator::query()->where('user_id', $user->id)->count(), 'no duplicate row');
        $this->assertSame('operator_inactive', AuditEvent::where('action', 'intake.hermes.denied')->sole()->metadata['reason'] ?? null);
        $this->assertSame(0, $this->agentTokenCount($user));
    }

    public function test_provisioning_an_existing_active_row_leaves_its_chat_untouched(): void
    {
        // The historical path: an active operator with a real numeric chat is
        // reused as-is. Provisioning only flips the flag and mints the token; it
        // must not rewrite the chat to a placeholder.
        [$user, $operator] = $this->serviceIdentity();
        $chat = $operator->telegram_id;
        $this->assertMatchesRegularExpression('/^\d{1,32}$/', (string) $chat, 'fixture: a numeric chat');

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--create-operator' => true, '--force' => true])->assertExitCode(0);

        $this->assertSame($chat, $operator->fresh()->telegram_id, 'the existing chat is untouched');
        $this->assertTrue((bool) $operator->fresh()->operates_all_classifications);
    }

    public function test_a_service_operators_owned_request_is_never_sent_a_telegram_card(): void
    {
        // The headline guarantee: a chat-less service operator receives no bot
        // message. A numeric-chat operator serving the same Classification is the
        // control — it DOES get a card — so the assertion is not vacuous.
        $fake = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $fake);

        $user = User::factory()->create(['email' => 'hermes-send@agent.test', 'password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--create-operator' => true, '--force' => true])->assertExitCode(0);
        $service = IntakeOperator::query()->where('user_id', $user->id)->sole();

        $human = IntakeOperator::create([
            'user_id' => User::factory()->create()->id, 'telegram_id' => '880077', 'is_active' => true,
        ]);
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $submission = $this->ownedPendingRequest($classification, $service);

        $cards = app(RequestOfferCards::class);
        $this->assertFalse($cards->offer($service, $submission), 'offer() to the chat-less service operator is refused');
        $this->assertTrue($cards->offer($human, $submission), 'control: offer() to a numeric-chat operator sends');

        $chatsSentTo = array_map(fn ($m) => $m->chatId, $fake->renderHistory());
        $this->assertNotContains($service->telegram_id, $chatsSentTo, 'no card to the service placeholder chat');
        $this->assertContains('880077', $chatsSentTo, 'control: the human chat was sent to');
    }

    public function test_the_created_service_operator_can_be_deactivated_and_reactivated(): void
    {
        // The direct control for the finding-1 fix: with the `pending:`
        // placeholder, `OperatorTelegramBinding::setActive()` reactivates the
        // chat-less service operator without an activationConflict. A bespoke
        // `service:` sentinel (read as a real chat) would throw here.
        $user = User::factory()->create(['email' => 'hermes-react@agent.test', 'password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--create-operator' => true, '--force' => true])->assertExitCode(0);
        $operator = IntakeOperator::query()->where('user_id', $user->id)->sole();

        $binding = app(OperatorTelegramBinding::class);
        $binding->setActive($operator, false);
        $this->assertFalse((bool) $operator->fresh()->is_active);

        $reactivated = $binding->setActive($operator, true);
        $this->assertTrue((bool) $reactivated->is_active, 'the chat-less service operator reactivates cleanly');
    }

    public function test_create_operator_still_refuses_an_interactive_user(): void
    {
        // The service-identity checks run before the operator check, so
        // --create-operator never creates one for a human-signal user.
        $user = User::factory()->create([
            'email' => 'human@agent.test', 'password_set_at' => now(), 'telegram_chat_id' => null, 'last_login_at' => null,
        ]);

        $this->artisan('intake:hermes-operator', [
            'email' => $user->email, '--abilities' => 'read', '--create-operator' => true, '--force' => true,
        ])->assertExitCode(1);

        $this->assertSame(0, IntakeOperator::query()->where('user_id', $user->id)->count(), 'no operator created for a human');
        $this->assertSame(0, $user->fresh()->tokens()->count());
    }

    #[DataProvider('otherIdentities')]
    public function test_it_refuses_a_user_that_holds_another_identity_or_authority(callable $giveIdentity): void
    {
        // A clean, non-interactive user that nonetheless already carries another
        // intake identity. The negative gates all pass, but it is a real person's
        // account and must be refused — never flagged org-wide, never have its
        // password dashed. (Control: the same clean user with no such row DOES
        // provision — test_create_operator_mints_a_service_operator_without_a_chat.)
        $user = User::factory()->create(['password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $giveIdentity($user);

        $this->artisan('intake:hermes-operator', [
            'email' => $user->email, '--create-operator' => true, '--force' => true,
        ])->assertExitCode(1);

        $this->assertSame(0, IntakeOperator::query()->where('user_id', $user->id)->count(), 'no operator created');
        $this->assertSame(0, $this->agentTokenCount($user), 'no token minted');
        $this->assertSame('holds_other_identity', AuditEvent::where('action', 'intake.hermes.denied')->sole()->metadata['reason'] ?? null);
    }

    public static function otherIdentities(): array
    {
        return [
            'sender' => [function (User $u): void {
                IntakeSender::create(['telegram_id' => '700901', 'label' => 'مرسل', 'is_active' => true])
                    ->forceFill(['user_id' => $u->id])->save();
            }],
            'supervisor' => [function (User $u): void {
                $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
                IntakePartySupervisor::create([
                    'classification_id' => $classification->id, 'name' => 'مشرف', 'telegram_id' => '800901', 'is_active' => true,
                ])->forceFill(['user_id' => $u->id])->save();
            }],
        ];
    }

    public function test_the_provisioned_audit_records_the_credential_neutralisation(): void
    {
        [$user] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--force' => true])->assertExitCode(0);

        $meta = AuditEvent::where('action', 'intake.hermes.provisioned')->sole()->metadata;
        $this->assertTrue($meta['credential_neutralised'] ?? null, 'the neutralisation is recorded');
        $this->assertArrayHasKey('two_factor_cleared', $meta, 'the 2FA-drop fact is recorded');
        $this->assertNotNull($meta['os_user'] ?? null, 'the invoking OS user is recorded for attribution');
        // Still no secret-shaped key despite the additions.
        foreach (array_keys($meta) as $key) {
            $this->assertDoesNotMatchRegularExpression('/token|password|secret|code/i', (string) $key);
        }
    }

    public function test_it_refuses_an_unknown_ability(): void
    {
        [$user, $operator] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--abilities' => 'read,write', '--force' => true])->assertExitCode(1);
        $this->assertFalse($operator->fresh()->operates_all_classifications);
        $this->assertSame(0, $this->agentTokenCount($user));
    }

    #[DataProvider('badTtls')]
    public function test_it_refuses_an_out_of_range_ttl(string $ttl): void
    {
        [$user] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--ttl-hours' => $ttl, '--force' => true])->assertExitCode(1);
        $this->assertSame(0, $this->agentTokenCount($user));
    }

    public static function badTtls(): array
    {
        return [['0'], ['999'], ['abc'], ['-5']];
    }

    public function test_a_declined_confirmation_changes_nothing_and_exits_non_zero(): void
    {
        [$user, $operator] = $this->serviceIdentity();

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--abilities' => 'read'])
            ->expectsConfirmation(
                "Provision Hermes org-wide operator for {$user->email} with abilities [".PairingService::INTAKE_READ_ABILITY.'], token valid 12h?',
                'no',
            )
            ->assertExitCode(1);

        $this->assertFalse($operator->fresh()->operates_all_classifications);
        $this->assertSame(0, $this->agentTokenCount($user));
    }

    public function test_revoke_deletes_agent_tokens_clears_the_flag_and_releases_owned_work(): void
    {
        [$user, $operator] = $this->serviceIdentity();
        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--abilities' => 'read,operate', '--force' => true])->assertExitCode(0);

        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $owned = $this->ownedPendingRequest($classification, $operator);
        $keep = $user->createToken('other', ['something.else'])->accessToken;

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--revoke' => true, '--force' => true])->assertExitCode(0);

        $this->assertFalse($operator->fresh()->operates_all_classifications);
        $this->assertNull($owned->fresh()->owner_operator_id);
        $this->assertSame(0, $this->agentTokenCount($user->fresh()));
        $this->assertNotNull(PersonalAccessToken::find($keep->id), 'a non-agent token survives revoke');

        $row = AuditEvent::where('action', 'intake.hermes.deprovisioned')->sole();
        // The count is recorded under a key the deny-list does not redact.
        $this->assertSame(1, $row->metadata['credentials_revoked'] ?? null);
    }

    public function test_revoke_refuses_an_identity_that_is_not_hermes(): void
    {
        // A plain operator, never provisioned: no flag, no agent token. A
        // mistyped email must not have its owned work released.
        $user = User::factory()->create(['password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => (string) random_int(100000, 999999), 'is_active' => true]);
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $owned = $this->ownedPendingRequest($classification, $operator);

        $this->artisan('intake:hermes-operator', ['email' => $user->email, '--revoke' => true, '--force' => true])->assertExitCode(1);

        $this->assertSame((int) $operator->id, (int) $owned->fresh()->owner_operator_id, 'work is untouched');
        $this->assertSame('not_a_hermes_identity', AuditEvent::where('action', 'intake.hermes.denied')->sole()->metadata['reason'] ?? null);
    }

    public function test_an_unknown_email_fails(): void
    {
        $this->artisan('intake:hermes-operator', ['email' => 'nobody@nowhere.test', '--force' => true])->assertExitCode(1);
    }

    // ---- fixtures ---------------------------------------------------------------------

    /** @return array{0:User,1:IntakeOperator} a clean, never-logged-in, non-interactive user with an active operator row */
    private function serviceIdentity(): array
    {
        $user = User::factory()->create([
            'email' => 'hermes-'.uniqid().'@agent.test',
            'password_set_at' => null, 'telegram_chat_id' => null, 'last_login_at' => null,
        ]);
        // The mirror telegram_id column is NOT NULL; the service-identity test
        // keys on the USER's chat, which is null.
        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => (string) random_int(100000, 999999), 'is_active' => true,
        ]);

        return [$user, $operator->fresh()];
    }

    private function agentTokenCount(User $user): int
    {
        return $user->tokens()->get()->filter(function (PersonalAccessToken $t): bool {
            $a = (array) $t->abilities;

            return in_array(PairingService::INTAKE_READ_ABILITY, $a, true) || in_array(PairingService::INTAKE_OPERATE_ABILITY, $a, true);
        })->count();
    }

    private function ownedPendingRequest(Classification $classification, IntakeOperator $operator): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => 'REQ-REL-'.uniqid(), 'command' => 'stopped_device_reactivation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-rel', 'holder_name' => 'عميل',
            'sender_telegram_id' => '500', 'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved',
        ]);
        $request->forceFill(['command_revision' => 1, 'owner_operator_id' => $operator->id])->save();

        return $request->fresh();
    }
}
