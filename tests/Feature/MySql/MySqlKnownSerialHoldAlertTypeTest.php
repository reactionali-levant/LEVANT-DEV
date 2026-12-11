<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The operational-alert CHECK on the engine that enforces it.
 *
 * `intake_operational_alert_deliveries.alert_type` is a CHECK listing every
 * `ActivationOperationalAlertType` on MySQL; SQLite has none, so a type the
 * enum gained without its widening migration passes every SQLite test and
 * fails the first insert in production. The known-serial hold alert
 * (2026-10-17) is inserted here, every case of the enum with it, and the
 * rollback is run to the end — refused while such a row exists, then
 * narrowed, then widened again.
 */
final class MySqlKnownSerialHoldAlertTypeTest extends TestCase
{
    private const MIGRATION = 'app/Modules/StarlinkIntake/Database/migrations/2026_10_17_000001_add_known_serial_hold_operational_alert_type.php';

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
        DB::table('intake_operational_alert_deliveries')->delete();
        DB::table('intake_bot_admins')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_every_alert_type_the_enum_names_is_accepted_and_nothing_else(): void
    {
        $admin = $this->recipient();

        foreach (ActivationOperationalAlertType::cases() as $type) {
            $this->insert($type->value, $admin->id);
        }
        $this->assertSame(count(ActivationOperationalAlertType::cases()), DB::table('intake_operational_alert_deliveries')->count());

        $this->expectException(QueryException::class);
        $this->insert('not_a_type', $admin->id);
    }

    public function test_rollback_refuses_while_a_hold_alert_exists_then_narrows_and_widens_again(): void
    {
        $migration = require base_path(self::MIGRATION);
        $admin = $this->recipient();
        $this->insert('known_serial_hold', $admin->id);

        try {
            $migration->down();
            $this->fail('the CHECK was narrowed under a known_serial_hold row');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('known_serial_hold', $refused->getMessage());
        }
        $this->assertSame(1, DB::table('intake_operational_alert_deliveries')->count(), 'the refusal deleted history');

        DB::table('intake_operational_alert_deliveries')->delete();
        $migration->down();
        try {
            $this->insert('known_serial_hold', $admin->id);
            $this->fail('the narrowed CHECK still accepted known_serial_hold');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->insert('serial_duplicate', $admin->id);   // the control: the rest survived the narrowing

        $migration->up();
        $this->insert('known_serial_hold', $admin->id);
        $this->assertSame(2, DB::table('intake_operational_alert_deliveries')->count());
    }

    private function recipient(): IntakeBotAdmin
    {
        return IntakeBotAdmin::create(['telegram_id' => '881500', 'name' => 'Ops', 'is_active' => true, 'can_receive_operational_alerts' => true]);
    }

    private function insert(string $type, int $adminId): void
    {
        DB::table('intake_operational_alert_deliveries')->insert([
            'event_key' => $type.':test:'.bin2hex(random_bytes(4)), 'alert_type' => $type, 'bot_admin_id' => $adminId,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
