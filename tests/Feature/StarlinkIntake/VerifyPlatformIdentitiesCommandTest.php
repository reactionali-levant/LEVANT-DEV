<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `intake:verify-platform-identities` — the gate on the entity-bound intake
 * flow. Its job is to be loud while the estate is half-migrated and silent only
 * when every active identity actually agrees with its platform user.
 */
final class VerifyPlatformIdentitiesCommandTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = $this->entity($this->classification, 'جهة أ١');
    }

    public function test_an_empty_estate_exits_zero(): void
    {
        $this->artisan('intake:verify-platform-identities')
            ->expectsOutputToContain('Checked 0 sender(s) and 0 supervisor(s).')
            ->assertExitCode(0);
    }

    public function test_a_fully_migrated_estate_exits_zero(): void
    {
        $this->linkedSender('80001');
        $this->linkedSupervisor('80002');

        $this->artisan('intake:verify-platform-identities')
            ->expectsOutputToContain('Every active intake identity agrees with its platform user.')
            ->assertExitCode(0);
    }

    public function test_a_supervisor_with_no_record_at_all_is_reported(): void
    {
        // Both original checks walk outwards from `IntakePartySupervisor`, so a
        // supervisor with no record was invisible: the command could report
        // every kind of broken link except the one where the link is absent,
        // and reported a clean estate while a supervisor on production could
        // read a queue and decide nothing in it.
        $user = User::factory()->create(['email' => 'stranded@example.test']);
        $user->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $this->artisan('intake:verify-platform-identities')
            ->expectsOutputToContain('record_missing')
            ->assertExitCode(1);
    }

    public function test_a_disabled_supervisor_with_no_record_does_not_block(): void
    {
        // Nobody can decide from a disabled account, so it is not a reason to
        // hold a cutover — and "reactivate them" is not a repair anybody should
        // be nudged into by a red line.
        $user = User::factory()->create(['email' => 'gone@example.test']);
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'disabled_at' => now(),
        ])->save();

        $this->artisan('intake:verify-platform-identities')->assertExitCode(0);
    }

    /** @return array<string,array{string,string}> */
    public static function blockingStates(): array
    {
        return [
            'an unlinked active sender' => ['sender_unlinked', 'not_linked'],
            'a sender linked but with no entity' => ['sender_no_entity', 'entity_unassigned'],
            'a sender whose grant points elsewhere' => ['sender_grant_elsewhere', 'assignment_mismatch'],
            'a sender with no grant at all' => ['sender_no_grant', 'assignment_missing'],
            'a sender whose user was re-roled' => ['sender_role_changed', 'role_mismatch'],
            'a sender whose user was disabled' => ['sender_user_disabled', 'user_disabled'],
            'a sender pointing at a deactivated entity' => ['sender_entity_inactive', 'entity_inactive'],
            'a sender whose entity is in another classification' => ['sender_classification_mismatch', 'classification_mismatch'],
            'an unlinked active supervisor' => ['supervisor_unlinked', 'not_linked'],
            'a supervisor with no classification' => ['supervisor_no_classification', 'classification_unset'],
            'a supervisor assigned to another classification' => ['supervisor_grant_elsewhere', 'assignment_mismatch'],
            'a supervisor whose user was re-roled' => ['supervisor_role_changed', 'role_mismatch'],
        ];
    }

    #[DataProvider('blockingStates')]
    public function test_each_invalid_active_state_exits_non_zero(string $breakage, string $reason): void
    {
        $this->break($breakage);

        $this->artisan('intake:verify-platform-identities')
            ->expectsOutputToContain($reason)
            ->assertExitCode(1);
    }

    public function test_an_inactive_record_is_reported_without_blocking(): void
    {
        $sender = IntakeSender::create([
            'telegram_id' => '80003', 'label' => 'قديم', 'is_active' => false,
        ]);
        $sender->forceFill(['classification_id' => $this->classification->id])->save();

        $this->artisan('intake:verify-platform-identities')
            ->expectsOutputToContain('reported, not blocking')
            ->assertExitCode(0);
    }

    public function test_a_historical_record_is_never_something_the_verifier_deletes(): void
    {
        $sender = IntakeSender::create([
            'telegram_id' => '80004', 'label' => 'قديم', 'is_active' => false,
        ]);

        $this->artisan('intake:verify-platform-identities')->assertExitCode(0);

        // The submissions it filed still name it.
        $this->assertNotNull($sender->fresh());
    }

    public function test_the_verifier_writes_nothing(): void
    {
        $this->linkedSender('80005');
        $this->break('sender_unlinked');

        $before = [
            'senders' => DB::table('intake_senders')->orderBy('id')->get()->toJson(),
            'supervisors' => DB::table('intake_party_supervisors')->orderBy('id')->get()->toJson(),
            'grants' => DB::table('user_scope_grants')->orderBy('id')->get()->toJson(),
            'users' => DB::table('users')->orderBy('id')->get()->toJson(),
        ];

        $this->artisan('intake:verify-platform-identities')->assertExitCode(1);

        foreach ($before as $table => $json) {
            $this->assertSame($json, DB::table(match ($table) {
                'senders' => 'intake_senders',
                'supervisors' => 'intake_party_supervisors',
                'grants' => 'user_scope_grants',
                'users' => 'users',
            })->orderBy('id')->get()->toJson());
        }
    }

    public function test_the_json_report_carries_ids_and_reasons_only(): void
    {
        $this->break('sender_unlinked');

        $this->assertSame(1, Artisan::call('intake:verify-platform-identities', ['--json' => true]));

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertFalse($report['verified']);
        $this->assertSame('not_linked', $report['problems'][0]['reason']);
        $this->assertSame('sender', $report['problems'][0]['type']);
        // Ids and reasons. Not a directory of people.
        $this->assertArrayNotHasKey('label', $report['problems'][0]);
        $this->assertArrayNotHasKey('telegram_id', $report['problems'][0]);
        $this->assertArrayNotHasKey('email', $report['problems'][0]);
    }

    // ---- fixtures ----------------------------------------------------------------

    private function break(string $breakage): void
    {
        match ($breakage) {
            'sender_unlinked' => (function (): void {
                $sender = IntakeSender::create(['telegram_id' => '81001', 'label' => 'مرسل', 'is_active' => true]);
                $sender->forceFill(['classification_id' => $this->classification->id])->save();
            })(),
            'sender_no_entity' => (function (): void {
                $user = $this->user(User::ROLE_SENDER, 'a@example.test');
                $this->senderRow('81002', $user, null);
            })(),
            'sender_grant_elsewhere' => (function (): void {
                $other = $this->entity($this->classification, 'جهة أ٢');
                $user = $this->user(User::ROLE_SENDER, 'b@example.test');
                $this->grant($user, ['entity_id' => $other->id]);
                $this->senderRow('81003', $user, $this->entity);
            })(),
            'sender_no_grant' => (function (): void {
                $user = $this->user(User::ROLE_SENDER, 'c@example.test');
                $this->senderRow('81004', $user, $this->entity);
            })(),
            'sender_role_changed' => (function (): void {
                $user = $this->linkedSender('81005');
                $user->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
            })(),
            'sender_user_disabled' => (function (): void {
                $user = $this->linkedSender('81006');
                $user->forceFill(['disabled_at' => now()])->save();
            })(),
            'sender_entity_inactive' => (function (): void {
                $this->linkedSender('81007');
                $this->entity->forceFill(['is_active' => false])->save();
            })(),
            'sender_classification_mismatch' => (function (): void {
                $foreign = Classification::create(['name' => 'تصنيف ب']);
                $user = $this->user(User::ROLE_SENDER, 'd@example.test');
                $this->grant($user, ['entity_id' => $this->entity->id]);
                $sender = IntakeSender::create(['telegram_id' => '81008', 'label' => 'مرسل', 'is_active' => true]);
                // The row claims one classification; its entity says another.
                $sender->forceFill([
                    'user_id' => $user->id,
                    'entity_id' => $this->entity->id,
                    'classification_id' => $foreign->id,
                ])->save();
            })(),
            'supervisor_unlinked' => (function (): void {
                IntakePartySupervisor::create([
                    'classification_id' => $this->classification->id,
                    'name' => 'مشرف', 'telegram_id' => '81009', 'is_active' => true,
                ]);
            })(),
            'supervisor_no_classification' => (function (): void {
                IntakePartySupervisor::create([
                    'name' => 'مشرف', 'telegram_id' => '81010', 'is_active' => true,
                ]);
            })(),
            'supervisor_grant_elsewhere' => (function (): void {
                $other = Classification::create(['name' => 'تصنيف ب']);
                $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, 'e@example.test');
                $this->grant($user, ['classification_id' => $other->id]);
                $record = IntakePartySupervisor::create([
                    'classification_id' => $this->classification->id,
                    'name' => 'مشرف', 'telegram_id' => '81011', 'is_active' => true,
                ]);
                $record->forceFill(['user_id' => $user->id])->save();
            })(),
            'supervisor_role_changed' => (function (): void {
                $user = $this->linkedSupervisor('81012');
                $user->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
            })(),
            default => throw new \InvalidArgumentException($breakage),
        };
    }

    private function linkedSender(string $telegramId): User
    {
        $user = $this->user(User::ROLE_SENDER, "sender{$telegramId}@example.test");
        $this->grant($user, ['entity_id' => $this->entity->id]);
        $this->senderRow($telegramId, $user, $this->entity);

        return $user;
    }

    private function linkedSupervisor(string $telegramId): User
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, "sup{$telegramId}@example.test");
        $this->grant($user, ['classification_id' => $this->classification->id]);
        $record = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف', 'telegram_id' => $telegramId, 'is_active' => true,
        ]);
        $record->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    private function senderRow(string $telegramId, User $user, ?Entity $entity): IntakeSender
    {
        $sender = IntakeSender::create([
            'telegram_id' => $telegramId, 'label' => 'مرسل', 'is_active' => true,
        ]);
        $sender->forceFill([
            'user_id' => $user->id,
            'entity_id' => $entity?->id,
            'classification_id' => $this->classification->id,
        ])->save();

        return $sender;
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function user(string $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->forceFill(['role' => $role])->save();

        return $user->fresh();
    }
}
