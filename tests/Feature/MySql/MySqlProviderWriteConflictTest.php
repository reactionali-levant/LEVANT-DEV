<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The provider writer's identifier refusals, on the engine production uses.
 *
 * Two things SQLite cannot prove:
 *
 *  - **MySQL's unique indexes are case-insensitive** (`utf8mb4_unicode_ci`),
 *    SQLite's are not. A KIT differing only by case is a conflict in
 *    production, and the writer must refuse it BEFORE the index does — with
 *    the domain code and the owning account, not a database error.
 *  - **A duplicate-key error inside the caller's transaction** must roll back
 *    the writer's savepoint and leave the caller's transaction usable. The
 *    data-entry service writes the account and closes its work item in one
 *    transaction; a refused write must not poison it.
 *
 * `composer test:mysql`. Skips anywhere else, and the first test exists so a
 * skip can never be mistaken for a pass.
 */
final class MySqlProviderWriteConflictTest extends TestCase
{
    private static bool $migrated = false;

    private User $actor;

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

        DB::table('audit_events')->delete();
        DB::table('starlink_accounts')->delete();
        $this->actor = User::factory()->create();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('starlink_accounts'));
    }

    public function test_a_kit_differing_only_by_case_is_refused_before_the_index(): void
    {
        $owner = $this->account('2301', ['kit_number' => 'KIT4059010954MQ']);
        $mine = $this->account('2300', ['account_name' => 'BEFORE']);

        try {
            $this->write($mine, ['kit_number' => 'kit4059010954mq', 'account_name' => 'AFTER']);
            $this->fail('a case-variant KIT was accepted');
        } catch (ProviderWriteRefused $refused) {
            $this->assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
            $this->assertSame((int) $owner->id, $refused->conflictingAccountId, 'the index answered, not the pre-check');
        }

        $this->assertSame('BEFORE', $mine->fresh()->account_name);
        $this->assertNull($mine->fresh()->kit_number);
    }

    public function test_a_duplicate_key_race_rolls_back_the_write_and_leaves_the_callers_transaction_usable(): void
    {
        $mine = $this->account('2300', ['account_name' => 'BEFORE']);
        $bystander = $this->account('2302', ['account_name' => 'UNTOUCHED']);

        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_contains($query->sql, 'LOWER(kit_number)')) {
                return;
            }
            $raced = true;
            $this->account('2303', ['kit_number' => 'KIT-RACED']);
        });

        DB::transaction(function () use ($mine, $bystander): void {
            // The caller's own work, before and after the refused write.
            $bystander->forceFill(['account_name' => 'BEFORE THE WRITE'])->save();

            try {
                $this->write($mine, ['kit_number' => 'KIT-RACED', 'account_name' => 'AFTER']);
                $this->fail('the race was not refused');
            } catch (ProviderWriteRefused $refused) {
                $this->assertSame(ProviderWriteRefused::IDENTIFIER_CONFLICT, $refused->code());
            }

            $bystander->forceFill(['account_name' => 'AFTER THE WRITE'])->save();
        });

        $this->assertTrue($raced, 'the race was never staged, so this proves nothing');
        $this->assertSame('BEFORE', $mine->fresh()->account_name, 'the refused write left a field behind');
        $this->assertNull($mine->fresh()->kit_number);
        $this->assertSame('AFTER THE WRITE', $bystander->fresh()->account_name, "the caller's transaction did not survive");
    }

    /** @param array<string,mixed> $fields */
    private function write(StarlinkAccount $account, array $fields): void
    {
        app(ProviderDetailsWriter::class)->updateWithoutAllocationMutation($account, $fields, $this->actor);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill(['device_type' => DeviceType::Standard] + $attributes)->saveQuietly();

        return $account->fresh();
    }
}
