<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Console\Commands\VerifySupervisorAttributionCommand;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The pre-migration gate for the approval foreign keys.
 *
 * The case that motivates this file is the mixed one: a submission whose
 * approver still exists and whose rejecter does not. The obvious single-join
 * query — `ON v.id IN (approved, rejected)` — matches the surviving approver,
 * so `v.id IS NULL` is false and the dangling rejection is reported as fine.
 * Both directions of that mix are covered below, because getting it wrong
 * means the RESTRICT migration fails halfway through a deployment on a row
 * the preflight said was clean.
 */
final class VerifySupervisorAttributionCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'intake:verify-supervisor-attribution';

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'تصنيف أ']);

        // A dangling attribution cannot exist while the foreign keys are
        // enforced — which is the point: the application cannot create one.
        // It arises from a hand-edited database, a partial restore, or an
        // import run with constraint checking off, so the fixtures reproduce
        // that by removing the constraints rather than by pretending the
        // application produced the row.
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropForeign(['approved_by_supervisor_id']);
            $table->dropForeign(['rejected_by_supervisor_id']);
        });
    }

    // ---- clean states ------------------------------------------------------------

    public function test_an_empty_estate_exits_zero(): void
    {
        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Checked 0 submission(s)')
            ->assertExitCode(0);
    }

    public function test_both_references_null_is_clean(): void
    {
        $this->submission();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Every approval and rejection still names a supervisor that exists.')
            ->assertExitCode(0);
    }

    public function test_both_references_valid_is_clean(): void
    {
        $approver = $this->supervisor('40001');
        $rejecter = $this->supervisor('40002');
        $this->submission([
            'approved_by_supervisor_id' => $approver->id,
            'rejected_by_supervisor_id' => $rejecter->id,
        ]);

        $this->artisan(self::COMMAND)->assertExitCode(0);
    }

    public function test_both_fields_pointing_at_the_same_valid_supervisor_is_clean(): void
    {
        // A supervisor that rejected a request and later approved the resubmit
        // is an ordinary shape, and must not be double-counted as a problem.
        $supervisor = $this->supervisor('40003');
        $this->submission([
            'approved_by_supervisor_id' => $supervisor->id,
            'rejected_by_supervisor_id' => $supervisor->id,
        ]);

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Checked 1 submission(s)')
            ->assertExitCode(0);
    }

    // ---- every broken shape --------------------------------------------------------

    /** @return array<string,array{bool,bool,list<string>}> */
    public static function referenceShapes(): array
    {
        return [
            'approved missing, rejected null' => [
                false, null, [VerifySupervisorAttributionCommand::MISSING_APPROVER],
            ],
            'rejected missing, approved null' => [
                null, false, [VerifySupervisorAttributionCommand::MISSING_REJECTER],
            ],
            'both missing' => [
                false, false, [
                    VerifySupervisorAttributionCommand::MISSING_APPROVER,
                    VerifySupervisorAttributionCommand::MISSING_REJECTER,
                ],
            ],
            // The two the naive single-join query gets wrong.
            'approved valid, rejected missing' => [
                true, false, [VerifySupervisorAttributionCommand::MISSING_REJECTER],
            ],
            'approved missing, rejected valid' => [
                false, true, [VerifySupervisorAttributionCommand::MISSING_APPROVER],
            ],
            'both valid' => [true, true, []],
            'both null' => [null, null, []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('referenceShapes')]
    public function test_each_reference_shape_is_judged_on_its_own(?bool $approved, ?bool $rejected, array $expected): void
    {
        $submissionId = $this->submissionWith($approved, $rejected);

        $exit = Artisan::call(self::COMMAND, ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($expected, array_column($report['orphans'], 'reason'));
        $this->assertSame($expected === [], $report['verified']);
        $this->assertSame($expected === [] ? 0 : 1, $exit);

        foreach ($report['orphans'] as $orphan) {
            $this->assertSame($submissionId, $orphan['submission_id']);
        }
    }

    public function test_a_valid_approver_does_not_mask_a_dangling_rejecter(): void
    {
        // Stated separately from the provider because it is the defect this
        // command exists for: a single join on `v.id IN (approved, rejected)`
        // matches the surviving approver and calls this row clean.
        $approver = $this->supervisor('40004');
        $missingId = $this->danglingSupervisorId();
        $id = $this->submission([
            'approved_by_supervisor_id' => $approver->id,
            'rejected_by_supervisor_id' => $missingId,
        ]);

        $exit = Artisan::call(self::COMMAND, ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertCount(1, $report['orphans']);
        $this->assertSame($id, $report['orphans'][0]['submission_id']);
        $this->assertSame('rejected_by_supervisor_id', $report['orphans'][0]['field']);
        $this->assertSame($missingId, $report['orphans'][0]['missing_supervisor_id']);
    }

    public function test_a_valid_rejecter_does_not_mask_a_dangling_approver(): void
    {
        $rejecter = $this->supervisor('40005');
        $missingId = $this->danglingSupervisorId();
        $id = $this->submission([
            'approved_by_supervisor_id' => $missingId,
            'rejected_by_supervisor_id' => $rejecter->id,
        ]);

        $exit = Artisan::call(self::COMMAND, ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertCount(1, $report['orphans']);
        $this->assertSame($id, $report['orphans'][0]['submission_id']);
        $this->assertSame('approved_by_supervisor_id', $report['orphans'][0]['field']);
        $this->assertSame($missingId, $report['orphans'][0]['missing_supervisor_id']);
    }

    public function test_a_submission_with_two_dangling_references_reports_both_fields(): void
    {
        $id = $this->submission([
            'approved_by_supervisor_id' => $a = $this->danglingSupervisorId(),
            'rejected_by_supervisor_id' => $b = $this->danglingSupervisorId(),
        ]);

        Artisan::call(self::COMMAND, ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertCount(2, $report['orphans']);
        $this->assertSame([$id, $id], array_column($report['orphans'], 'submission_id'));
        $this->assertSame(
            ['approved_by_supervisor_id', 'rejected_by_supervisor_id'],
            array_column($report['orphans'], 'field'),
        );
        $this->assertSame([$a, $b], array_column($report['orphans'], 'missing_supervisor_id'));
    }

    // ---- what it must not do ----------------------------------------------------------

    public function test_the_output_carries_ids_and_reasons_only(): void
    {
        $this->submission([
            'approved_by_supervisor_id' => $this->danglingSupervisorId(),
            'identifier_value' => 'ut-secret-identifier',
            'sender_telegram_id' => '987654321',
            'holder_name' => 'اسم العميل',
            'note' => 'ملاحظة داخلية',
        ]);

        Artisan::call(self::COMMAND, ['--json' => true]);
        $json = Artisan::output();

        foreach (['ut-secret-identifier', '987654321', 'اسم العميل', 'ملاحظة داخلية'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $json);
        }
        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['submission_id', 'field', 'missing_supervisor_id', 'reason'],
            array_keys($report['orphans'][0]),
        );
    }

    public function test_the_human_output_carries_ids_and_reasons_only(): void
    {
        $this->submission([
            'approved_by_supervisor_id' => $this->danglingSupervisorId(),
            'sender_telegram_id' => '987654321',
            'holder_name' => 'اسم العميل',
        ]);

        Artisan::call(self::COMMAND);
        $text = Artisan::output();

        $this->assertStringContainsString('approved_supervisor_missing', $text);
        $this->assertStringNotContainsString('987654321', $text);
        $this->assertStringNotContainsString('اسم العميل', $text);
    }

    public function test_the_command_writes_nothing(): void
    {
        $supervisor = $this->supervisor('40006');
        $this->submission(['approved_by_supervisor_id' => $supervisor->id]);
        $this->submission(['rejected_by_supervisor_id' => $this->danglingSupervisorId()]);

        $before = [
            'submissions' => DB::table('intake_submissions')->orderBy('id')->get()->toJson(),
            'supervisors' => DB::table('intake_party_supervisors')->orderBy('id')->get()->toJson(),
            'audit' => DB::table('audit_events')->count(),
        ];

        $this->artisan(self::COMMAND)->assertExitCode(1);

        $this->assertSame($before['submissions'], DB::table('intake_submissions')->orderBy('id')->get()->toJson());
        $this->assertSame($before['supervisors'], DB::table('intake_party_supervisors')->orderBy('id')->get()->toJson());
        $this->assertSame($before['audit'], DB::table('audit_events')->count());
    }

    public function test_the_existing_identity_verifiers_are_untouched_by_this_state(): void
    {
        // A dangling attribution is this command's business alone; the Phase 2
        // verifiers answer their own questions and must not start failing.
        $this->submission(['approved_by_supervisor_id' => $this->danglingSupervisorId()]);

        $this->artisan('intake:verify-platform-identities')->assertExitCode(0);
        $this->artisan('users:verify-assignments')->assertExitCode(0);
        $this->artisan(self::COMMAND)->assertExitCode(1);
    }

    // ---- fixtures -----------------------------------------------------------------------

    private function supervisor(string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف',
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    /**
     * An id no supervisor row has.
     *
     * Created and then removed with foreign keys off, which is exactly how a
     * hand-edited database or a partial restore produces one — the application
     * cannot.
     */
    private function danglingSupervisorId(): int
    {
        // A row that existed, was removed, and left its id behind in a
        // submission. `IntakePartySupervisor::delete()` refuses this on
        // purpose, so the fixture goes around the model exactly as a database
        // prompt would.
        $id = $this->supervisor('999'.random_int(100000, 999999))->id;
        DB::table('intake_party_supervisors')->where('id', $id)->delete();

        return $id;
    }

    /** Builds the requested combination of valid / dangling / null references. */
    private function submissionWith(?bool $approved, ?bool $rejected): int
    {
        $resolve = fn (?bool $state, string $chatId): ?int => match ($state) {
            null => null,
            true => $this->supervisor($chatId)->id,
            false => $this->danglingSupervisorId(),
        };

        return $this->submission(array_filter([
            'approved_by_supervisor_id' => $resolve($approved, '41001'),
            'rejected_by_supervisor_id' => $resolve($rejected, '41002'),
        ], fn ($value): bool => $value !== null));
    }

    /** @param array<string,mixed> $overrides */
    private function submission(array $overrides = []): int
    {
        return (int) DB::table('intake_submissions')->insertGetId([
            'reference' => 'ATTR'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'status' => 'pending',
            'approval_status' => 'approved',
            'classification_id' => $this->classification->id,
            'created_at' => now(),
            'updated_at' => now(),
        ] + $overrides);
    }
}
