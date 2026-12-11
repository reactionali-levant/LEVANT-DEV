<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The read-only consolidation preflight.
 *
 * This command is the only thing that will be deployed to production before the
 * merge is designed, and its whole value rests on two claims: it never writes,
 * and it refuses to call an ambiguous mapping deterministic. Both are asserted
 * here rather than assumed from reading the code.
 */
final class AuditIntakePartyMergeCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'classifications:audit-intake-party-merge';

    /** Tables the command reads; none of them may change while it runs. */
    private const WATCHED = [
        'classifications', 'entities', 'distribution_places', 'starlink_accounts',
        'intake_parties', 'intake_senders', 'intake_party_supervisors',
        'intake_operator_party', 'intake_submissions', 'intake_activation_jobs',
        'intake_groups', 'users', 'audit_events',
    ];

    // ---- read-only guarantee ---------------------------------------------

    public function test_it_writes_nothing_at_all(): void
    {
        $this->fixture();
        $before = $this->snapshot();

        Artisan::call(self::COMMAND);

        $this->assertSame($before, $this->snapshot(), 'the preflight modified the database');
    }

    public function test_running_it_twice_leaves_every_table_unchanged(): void
    {
        $this->fixture();
        Artisan::call(self::COMMAND);
        $afterFirst = $this->snapshot();

        Artisan::call(self::COMMAND);

        $this->assertSame($afterFirst, $this->snapshot());
    }

    public function test_it_does_not_write_an_audit_event(): void
    {
        $this->fixture();
        $before = DB::table('audit_events')->count();

        Artisan::call(self::COMMAND);

        // A preflight that audits itself would be a write, and this command runs
        // on production before anything has been approved.
        $this->assertSame($before, DB::table('audit_events')->count());
    }

    public function test_a_party_with_no_match_is_reported_as_a_proposal_not_created(): void
    {
        IntakeParty::create(['name' => 'جهة بلا تصنيف']);
        $before = Classification::query()->count();

        $report = $this->report();

        $this->assertSame(1, $report['plan']['create_new']);
        $this->assertSame($before, Classification::query()->count(), 'the preflight must not create the classification it proposes');
    }

    // ---- mapping reporting -----------------------------------------------

    public function test_an_explicit_link_is_reported_as_reuse(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'اسم مختلف']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        $report = $this->report();

        $this->assertSame(1, $report['plan']['reuse_explicit_link']);
        $this->assertSame(0, $report['plan']['create_new']);
        $row = collect($report['plan']['rows'])->firstWhere('party_id', $party->id);
        $this->assertSame('reuse', $row['action']);
        $this->assertSame(1, $row['rule']);
        $this->assertSame($classification->id, $row['classification_id']);
    }

    public function test_a_normalised_name_match_is_reported_as_reuse(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => '  شركة   الشام ']);

        $report = $this->report();

        $this->assertSame(1, $report['plan']['reuse_name_match']);
        $row = collect($report['plan']['rows'])->firstWhere('party_id', $party->id);
        $this->assertSame(2, $row['rule']);
        $this->assertSame($classification->id, $row['classification_id']);
    }

    public function test_it_counts_what_each_party_owns(): void
    {
        $party = $this->fixture();

        $report = $this->report();

        $row = collect($report['relationships']['per_party'])->firstWhere('party_id', $party->id);
        $this->assertSame(1, $row['senders']);
        $this->assertSame(1, $row['supervisors']);
        $this->assertSame(1, $row['submissions']);
        $this->assertSame(1, $row['accounts']);
        $this->assertNotNull($row['group_id']);
    }

    // ---- blockers → non-zero ---------------------------------------------

    public function test_duplicate_normalised_names_block_the_merge(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);
        IntakeParty::create(['name' => 'شركة  الشام']);

        [$exit, $report] = $this->runJson();

        $this->assertNotSame(0, $exit);
        $this->assertFalse($report['safe_to_merge']);
    }

    public function test_two_parties_claiming_one_classification_block_the_merge(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        foreach (['أولى', 'ثانية'] as $name) {
            IntakeParty::create(['name' => $name])
                ->forceFill(['classification_id' => $classification->id])->save();
        }

        $this->assertNotSame(0, Artisan::call(self::COMMAND));
    }

    public function test_an_account_whose_classification_disagrees_blocks_the_merge(): void
    {
        $partyClassification = Classification::create(['name' => 'تصنيف الجهة']);
        $otherClassification = Classification::create(['name' => 'تصنيف مختلف']);
        $party = IntakeParty::create(['name' => 'جهة']);
        $party->forceFill(['classification_id' => $partyClassification->id])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $account->forceFill([
            'intake_party_id' => $party->id,
            'classification_id' => $otherClassification->id,
            'device_type' => 'standard',
        ])->save();

        [$exit, $report] = $this->runJson();

        $this->assertNotSame(0, $exit);
        $this->assertSame(1, $report['inventory']['accounts_with_conflicting_classification']);
    }

    public function test_an_allocation_order_collision_blocks_the_merge(): void
    {
        // Two parties that would both map to the same classification by name...
        $classification = Classification::create(['name' => 'شركة الشام']);
        $first = IntakeParty::create(['name' => 'أولى']);
        $second = IntakeParty::create(['name' => 'ثانية']);
        $first->forceFill(['classification_id' => $classification->id])->save();
        $second->forceFill(['classification_id' => $classification->id])->save();

        // ...each holding position 1 of its own FIFO queue for the same device.
        foreach ([[$first, '500'], [$second, '600']] as [$party, $number]) {
            $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
            $account->forceFill([
                'intake_party_id' => $party->id,
                'device_type' => 'standard',
                'allocation_order' => 1,
            ])->save();
        }

        [$exit, $report] = $this->runJson();

        $this->assertNotSame(0, $exit);
        $this->assertGreaterThan(0, $report['inventory']['allocation_order_collisions']);
        $this->assertNotSame([], $report['blockers']);
    }

    public function test_the_full_report_is_printed_even_when_it_returns_non_zero(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);
        IntakeParty::create(['name' => 'شركة  الشام']);

        [$exit, $report] = $this->runJson();

        $this->assertNotSame(0, $exit);
        // Every section still present, so the operator can act on the output.
        foreach (['totals', 'links', 'relationships', 'plan', 'inventory', 'blockers'] as $section) {
            $this->assertArrayHasKey($section, $report);
        }
    }

    public function test_a_clean_dataset_returns_zero(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        IntakeParty::create(['name' => 'شركة الشام'])
            ->forceFill(['classification_id' => $classification->id])->save();

        $this->assertSame(0, Artisan::call(self::COMMAND));
    }

    // ---- output shape and safety -----------------------------------------

    public function test_json_output_is_valid_json_on_stdout(): void
    {
        $this->fixture();

        Artisan::call(self::COMMAND, ['--json' => true]);
        $decoded = json_decode(trim(Artisan::output()), true);

        $this->assertIsArray($decoded, 'output was not valid JSON');
        $this->assertArrayHasKey('safe_to_merge', $decoded);
    }

    public function test_no_secret_or_message_payload_appears_in_the_output(): void
    {
        $this->fixture();
        config()->set('starlink_intake.bot_token', '1234567:FAKE-INTAKE-TOKEN');
        config()->set('starlink_intake.webhook_secret', 'fake-intake-webhook-secret');
        config()->set('telegram_account_lookup.bot_token', '7654321:FAKE-LOOKUP-TOKEN');

        Artisan::call(self::COMMAND, ['--json' => true]);
        $output = Artisan::output();

        foreach ([
            'FAKE-INTAKE-TOKEN', 'fake-intake-webhook-secret', 'FAKE-LOOKUP-TOKEN',
            'ut00508d06',              // submission identifier payload
            'secret', 'password', 'token',
        ] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $output, "output leaked: {$forbidden}");
        }

        // Telegram chat identities are not needed to decide the mapping.
        $this->assertStringNotContainsString('700100', $output);
        $this->assertStringNotContainsString('700200', $output);
    }

    // ---- helpers ---------------------------------------------------------

    /** One party owning one of everything, so counts are non-trivial. */
    private function fixture(): IntakeParty
    {
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1001234', 'is_active' => true]);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['group_id' => $group->id])->save();

        IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id, 'is_active' => true]);
        IntakePartySupervisor::create([
            'intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700200', 'is_active' => true,
        ]);
        IntakeSubmission::create([
            'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'أحمد', 'device_type' => 'mini',
            'sender_telegram_id' => '700100', 'party_id' => $party->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);
        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $account->forceFill(['intake_party_id' => $party->id, 'device_type' => 'standard'])->save();

        return $party->fresh();
    }

    /** @return array<string,mixed> */
    private function report(): array
    {
        return $this->runJson()[1];
    }

    /**
     * Runs the command in JSON mode and returns [exit code, decoded report].
     *
     * @return array{0:int,1:array<string,mixed>}
     */
    private function runJson(): array
    {
        $exit = Artisan::call(self::COMMAND, ['--json' => true]);

        return [$exit, $this->reportFrom(Artisan::output())];
    }

    /** @return array<string,mixed> */
    private function reportFrom(string $output): array
    {
        // Non-JSON runs render a table; pull the JSON object when present.
        $start = strpos($output, '{');
        $decoded = $start === false ? null : json_decode(substr($output, $start), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Row count plus a content fingerprint per table, so an UPDATE that keeps
     * the row count constant is still detected.
     *
     * @return array<string,string>
     */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (self::WATCHED as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            $rows = DB::table($table)->orderBy('id')->get();
            $snapshot[$table] = count($rows).':'.md5((string) json_encode($rows));
        }

        return $snapshot;
    }
}
