<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The account package CHECK on the engine that enforces it.
 *
 * A commercial New Activation writes `package = 'commercial'` onto the account
 * at success. `starlink_accounts_package_chk` exists only on MySQL, so the
 * SQLite suite activated commercial plans happily while every such activation
 * in production would have failed at the CHECK. Every package
 * `AccountPackage` names is written here, an unknown one is still refused,
 * and the rollback is run to the end — refused while a commercial account
 * exists, then narrowed, then widened again.
 */
final class MySqlCommercialAccountPackageTest extends TestCase
{
    private const MIGRATION = 'app/Modules/Accounts/Database/migrations/2026_10_29_000006_allow_commercial_account_package.php';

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
        DB::table('starlink_accounts')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_every_package_the_account_can_carry_is_accepted_and_nothing_else(): void
    {
        foreach (array_keys(AccountPackage::all()) as $index => $package) {
            $this->account('90'.$index, $package);
        }
        $this->assertSame(
            [AccountPackage::ONE_HUNDRED_GB, AccountPackage::COMMERCIAL, AccountPackage::UNLIMITED],
            DB::table('starlink_accounts')->orderBy('package')->pluck('package')->all(),
        );

        $this->expectException(QueryException::class);
        $this->account('999', 'not_a_package');
    }

    public function test_rollback_refuses_while_a_commercial_account_exists_then_narrows_and_widens_again(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->account('801', AccountPackage::COMMERCIAL);

        try {
            $migration->down();
            $this->fail('the CHECK was narrowed under a commercial account');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('commercial package', $refused->getMessage());
        }
        $this->assertSame(1, DB::table('starlink_accounts')->where('package', AccountPackage::COMMERCIAL)->count(), 'the refusal changed the account');

        DB::table('starlink_accounts')->delete();
        $migration->down();
        try {
            $this->account('802', AccountPackage::COMMERCIAL);
            $this->fail('the narrowed CHECK still accepted the commercial package');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->account('803', AccountPackage::UNLIMITED);   // the control: the legacy packages survived the narrowing

        $migration->up();
        $this->account('804', AccountPackage::COMMERCIAL);
        $this->assertSame(1, DB::table('starlink_accounts')->where('package', AccountPackage::COMMERCIAL)->count());
    }

    private function account(string $number, string $package): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['package' => $package])->saveQuietly();
    }
}
