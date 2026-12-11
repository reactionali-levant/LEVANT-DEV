<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\StarlinkIntake\Data\BookNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * «رقم الكتاب»'s invariant, held by the engine production uses.
 *
 * `BookNumber` holds the three states in PHP on every engine; MySQL holds them
 * again as two CHECK constraints, so a write that goes around the value object
 * — a raw query, a future import — still cannot store a value nobody was asked
 * for, or a "provided" with nothing in it. SQLite has no such constraints here,
 * so only this suite can show they are enforced: each is asserted by a refused
 * INSERT, never by reading the catalogue.
 *
 * Skips rather than fails elsewhere, and the first test exists so a skipped run
 * can never be mistaken for a passing one.
 */
final class MySqlIntakeBookNumberTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        DB::table('intake_submissions')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasColumns('intake_submissions', ['book_number_status', 'book_number']));
    }

    public function test_the_three_states_are_stored_and_a_reference_reads_back_as_typed(): void
    {
        $this->insert('BOOKMY01', BookNumber::NOT_ASKED, null);
        $this->insert('BOOKMY02', BookNumber::NONE, null);
        $this->insert('BOOKMY03', BookNumber::PROVIDED, '00012/A-26');
        // The column's full width, in Arabic: 64 characters, not 64 bytes.
        $this->insert('BOOKMY04', BookNumber::PROVIDED, str_repeat('ب', BookNumber::MAX_LENGTH));

        $this->assertSame('00012/A-26', DB::table('intake_submissions')->where('reference', 'BOOKMY03')->value('book_number'));
        $this->assertSame(str_repeat('ب', BookNumber::MAX_LENGTH), DB::table('intake_submissions')->where('reference', 'BOOKMY04')->value('book_number'));
    }

    public function test_a_row_that_names_no_state_is_not_asked(): void
    {
        DB::table('intake_submissions')->insert($this->row('BOOKMY05'));

        $this->assertSame(BookNumber::NOT_ASKED, DB::table('intake_submissions')->where('reference', 'BOOKMY05')->value('book_number_status'));
    }

    public function test_not_asked_with_a_value_is_refused(): void
    {
        $this->assertRefused(BookNumber::NOT_ASKED, '00017');
    }

    public function test_none_with_a_value_is_refused(): void
    {
        $this->assertRefused(BookNumber::NONE, '00017');
    }

    public function test_provided_without_a_value_is_refused(): void
    {
        $this->assertRefused(BookNumber::PROVIDED, null);
        $this->assertRefused(BookNumber::PROVIDED, '');
    }

    public function test_a_state_outside_the_three_is_refused(): void
    {
        $this->assertRefused('maybe', null);
    }

    private function assertRefused(string $status, ?string $value): void
    {
        try {
            $this->insert('BOOKBAD1', $status, $value);
            $this->fail("{$status} / ".var_export($value, true).' was stored');
        } catch (QueryException $e) {
            // 3819: «Check constraint … is violated».
            $this->assertSame(3819, $e->errorInfo[1] ?? null, $e->getMessage());
        }

        $this->assertSame(0, DB::table('intake_submissions')->where('reference', 'BOOKBAD1')->count());
    }

    private function insert(string $reference, string $status, ?string $value): void
    {
        DB::table('intake_submissions')->insert($this->row($reference) + [
            'book_number_status' => $status,
            'book_number' => $value,
        ]);
    }

    /** @return array<string,mixed> */
    private function row(string $reference): array
    {
        return [
            'reference' => $reference,
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT'.random_int(10000000, 99999999),
            'holder_name' => 'Ahmad Ali',
            'sender_telegram_id' => '500',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
