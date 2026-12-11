<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `intake:verify-identities` — the read-only tool the owner runs on production
 * for the «ليس ضمن نطاق إشرافك» case, before anybody decides a repair.
 *
 * Each drift fixture is built directly, because no supported flow produces it
 * any more — that is the point of the guard. What is asserted is that the tool
 * names the condition, says where a Supervisor's press would land, and writes
 * nothing.
 */
final class VerifyIntakeIdentitiesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const SENDER_CHAT = '820100';

    private const SUPERVISOR_CHAT = '820200';

    private Classification $classification;

    private Entity $entity;

    private User $senderUser;

    private User $supervisorUser;

    private IntakePartySupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => 'M903', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place->id,
        ])->save();

        $this->senderUser = $this->user(User::ROLE_SENDER, self::SENDER_CHAT);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER_CHAT, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id, 'user_id' => $this->senderUser->id, 'is_active' => true,
        ])->save();

        $this->supervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR_CHAT);
        $this->supervisor = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT, 'is_active' => true,
        ]);
        $this->supervisor->forceFill(['user_id' => $this->supervisorUser->id])->save();
    }

    // ---- 26: a healthy graph -----------------------------------------------------------

    public function test_a_healthy_identity_graph_reports_clean(): void
    {
        $submission = $this->convertedFaultFiledBySender();

        $exit = Artisan::call('intake:verify-identities', ['--identifier' => 'm903']);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('account #', $output);
        $this->assertStringContainsString('M903 (matched by account_number)', $output);
        $this->assertStringContainsString('REQUEST #'.$submission->id, $output);
        $this->assertStringContainsString('produced the current command', $output);
        $this->assertStringContainsString('decision: may approve · receives a card: yes', $output);
        $this->assertStringContainsString('resolves to row #'.$this->supervisor->id, $output);
        $this->assertStringNotContainsString('[ERROR]', $output);
        $this->assertStringContainsString('SUMMARY: 0 error(s)', $output);
    }

    // ---- 27: C2 -------------------------------------------------------------------------

    public function test_a_supervisor_row_linked_to_the_filing_sender_is_flagged(): void
    {
        // The Supervisor row points at the platform user who filed as the
        // Sender — two people the data now calls one.
        $submission = $this->convertedFaultFiledBySender();
        $this->supervisor->forceFill(['user_id' => $this->senderUser->id, 'telegram_id' => self::SENDER_CHAT])->save();

        $report = $this->report(['--submission' => $submission->reference]);

        $codes = $this->codes($report);
        $this->assertContains('supervisor_role_mismatch', $codes);
        $this->assertContains('supervisor_user_is_a_sender', $codes);
        $this->assertContains('supervisor_user_filed_as_sender', $codes);
        $this->assertContains('no_supervisor_can_approve', $codes);
        // The approval path's own answer for that row: the requester, and no
        // conversion exception for a Supervisor row that is really the Sender.
        $this->assertSame('self_original_request', $report['submissions'][0]['supervisors'][0]['decision']['refusal']);
    }

    // ---- 28: C3 -------------------------------------------------------------------------

    public function test_a_supervisor_row_on_a_chat_its_user_left_is_flagged_with_where_the_press_lands(): void
    {
        $this->convertedFaultFiledBySender();
        $this->supervisor->forceFill(['telegram_id' => '820299'])->save();

        $exit = Artisan::call('intake:verify-identities', ['--identifier' => 'M903']);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[ERROR] supervisor_chat_mismatch', $output);
        $this->assertStringContainsString('a press from chat '.self::SUPERVISOR_CHAT.' resolves to NO Supervisor row', $output);
    }

    public function test_a_supervisor_row_answering_to_the_requesters_chat_is_flagged(): void
    {
        $this->convertedFaultFiledBySender();
        $other = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, '820300');
        $row = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'مشرف ثان',
            'telegram_id' => self::SENDER_CHAT, 'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $other->id])->save();

        $this->assertContains('supervisor_chat_is_the_requesters', $this->codes($this->report(['--identifier' => 'm903'])));
    }

    // ---- 29: C11 ------------------------------------------------------------------------

    public function test_a_supervisor_row_keyed_to_a_group_chat_is_flagged(): void
    {
        $this->convertedFaultFiledBySender();
        IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'مجموعة',
            'telegram_id' => '-1001234567890', 'is_active' => true,
        ]);

        $report = $this->report(['--identifier' => 'm903']);

        $this->assertContains('supervisor_chat_not_a_person', $this->codes($report));
        $estate = $this->report(['--all' => true]);
        $this->assertContains('supervisor_chat_not_a_person', $this->codes($estate));
    }

    // ---- Operators: the census before the callback binding ships ------------------------

    /**
     * The bot answers an Operator only from the user's CURRENT chat, so every
     * active Operator row whose user has no chat, another chat, or whose chat
     * another user holds is named — the owner's census and repair list.
     */
    public function test_the_estate_names_every_operator_whose_chat_its_user_does_not_hold(): void
    {
        $employee = fn (?string $chat): User => User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => $chat]);
        $bound = $employee('830100');
        $unlinked = $employee(null);
        $moved = $employee('830399');
        $blocked = $employee(null);
        $employee('830400');
        $inactive = $employee(null);
        foreach ([[$bound, '830100', true], [$unlinked, '830200', true], [$moved, '830300', true],
            [$blocked, '830400', true], [$inactive, '830500', false]] as [$user, $chat, $active]) {
            IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => $active]);
        }

        $estate = $this->report(['--all' => true]);

        $byRow = collect($estate['operators'])->mapWithKeys(fn (array $row): array => [
            $row['telegram_id'] => array_column($row['findings'], 'code'),
        ])->all();
        $this->assertSame([
            '830200' => ['operator_chat_unlinked'],
            '830300' => ['operator_chat_mismatch'],
            '830400' => ['operator_chat_held_by_another_user'],
        ], $byRow, 'a bound row and an inactive one are not listed');
        $this->assertSame(1, Artisan::call('intake:verify-identities', ['--all' => true]), 'an ERROR exits non-zero');
    }

    // ---- 30: zero writes ----------------------------------------------------------------

    public function test_the_verifier_writes_nothing_in_any_mode(): void
    {
        $submission = $this->convertedFaultFiledBySender();
        $this->supervisor->forceFill(['telegram_id' => '820299'])->save();

        $tables = ['users', 'intake_senders', 'intake_party_supervisors', 'intake_submissions', 'intake_submission_conversions', 'audit_events', 'starlink_accounts'];
        $before = $this->snapshot($tables);

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        foreach ([
            ['--identifier' => 'm903'], ['--submission' => (string) $submission->id], ['--telegram-id' => self::SUPERVISOR_CHAT],
            ['--username' => '@Test_User1'], ['--all' => true], ['--identifier' => 'm903', '--json' => true],
        ] as $options) {
            Artisan::call('intake:verify-identities', $options);
        }

        $this->assertNotEmpty($statements, 'the listener saw nothing, so it proves nothing');
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $sql);
        }
        $this->assertSame($before, $this->snapshot($tables));
    }

    public function test_the_write_trap_refuses_a_write_while_the_command_runs(): void
    {
        // The trap is what keeps a future edit from turning this into a
        // repair tool. Exercise it: arm it through the command, then attempt
        // a write from inside a query the command makes.
        $this->convertedFaultFiledBySender();
        $attempted = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted): void {
            if (! $attempted && str_contains($query->sql, 'intake_party_supervisors')) {
                $attempted = true;
                DB::table('audit_events')->insert(['occurred_at' => now(), 'module' => 'x', 'action' => 'x', 'result' => 'x']);
            }
        });

        try {
            Artisan::call('intake:verify-identities', ['--identifier' => 'm903']);
            $this->fail('a write during the run was not refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('read-only', $e->getMessage());
        }
        $this->assertSame(0, DB::table('audit_events')->where('module', 'x')->count());
    }

    // ---- the selectors ------------------------------------------------------------------

    public function test_a_username_is_found_only_where_it_is_stored(): void
    {
        $submission = $this->convertedFaultFiledBySender();

        $report = $this->report(['--username' => '@test_user1']);

        $this->assertSame('test_user1', $report['query']['username']);
        $this->assertSame([$submission->id], array_column($report['submissions'], 'id'));
        $this->assertSame('Test_User1', $report['submissions'][0]['sender_username']);
    }

    public function test_requests_typed_on_the_web_are_found_by_the_same_identifier(): void
    {
        $bot = $this->convertedFaultFiledBySender();
        $web = $this->submission('m903', 'device_stop', 0);

        $ids = array_column($this->report(['--identifier' => 'M903'])['submissions'], 'id');

        $this->assertEqualsCanonicalizing([$bot->id, $web->id], $ids);
    }

    public function test_exactly_one_selector_is_required(): void
    {
        $this->assertSame(2, Artisan::call('intake:verify-identities'));
        $this->assertSame(2, Artisan::call('intake:verify-identities', ['--identifier' => 'm903', '--all' => true]));
    }

    public function test_an_unknown_identifier_is_reported_without_guessing(): void
    {
        $report = $this->report(['--identifier' => 'M999']);

        $this->assertSame('not_matched', $report['account']['outcome']);
        $this->assertNull($report['account']['account']);
        $this->assertSame([], $report['submissions']);
    }

    // ---- fixtures -----------------------------------------------------------------------

    private function convertedFaultFiledBySender(): IntakeSubmission
    {
        $submission = $this->submission('M903', 'stopped_device_reactivation', 1);

        $operatorUser = $this->user(User::ROLE_EMPLOYEE, '820400');
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => '820400', 'is_active' => true]);
        $conversion = new IntakeSubmissionConversion;
        $conversion->forceFill([
            'submission_id' => $submission->id, 'revision' => 1, 'from_command' => 'fault',
            'to_command' => 'stopped_device_reactivation', 'from_payload' => [],
            'previous_approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'new_approval_status' => IntakeSubmission::APPROVAL_PENDING, 'reason' => 'تشخيص المشغل',
            'converted_by_user_id' => $operatorUser->id, 'converted_by_operator_id' => $operator->id, 'created_at' => now(),
        ])->save();

        return $submission;
    }

    private function submission(string $identifier, string $command, int $revision): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'R'.random_int(100000, 999999),
            'command' => $command,
            'command_revision' => $revision,
            'identifier_type' => 'account_number',
            'identifier_value' => $identifier,
            'sender_telegram_id' => self::SENDER_CHAT,
            'sender_username' => 'Test_User1',
            'created_by_user_id' => $this->senderUser->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
        ])->save();

        return $submission->fresh();
    }

    private function user(string $role, string $chat): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@verify.test']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat])->save();

        return $user->fresh();
    }

    /** @return array<string,mixed> */
    private function report(array $options): array
    {
        Artisan::call('intake:verify-identities', $options + ['--json' => true]);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function codes(array $report): array
    {
        $codes = [];
        array_walk_recursive($report, function (mixed $value, string|int $key) use (&$codes): void {
            if ($key === 'code') {
                $codes[] = (string) $value;
            }
        });

        return $codes;
    }

    /** @param list<string> $tables @return array<string,string> */
    private function snapshot(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn (string $t): array => [
            $t => md5((string) json_encode(DB::table($t)->orderBy('id')->get())),
        ])->all();
    }
}
