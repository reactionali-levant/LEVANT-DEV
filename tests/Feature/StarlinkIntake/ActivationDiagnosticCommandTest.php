<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ActivationDiagnosticCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_workflow_is_successful_only_when_explicitly_allowed(): void
    {
        $this->assertFalse((bool) config('starlink_intake.activation_workflow.enabled'));

        $this->artisan('intake:activation-diagnose', ['--allow-disabled' => true])
            ->expectsOutput('workflow_enabled: no')
            ->expectsOutput('schema_ready: yes')
            ->expectsOutput('migrations_recorded: yes')
            ->expectsOutput('workflow_status: disabled')
            ->expectsOutput('allocation_gate: blocked')
            ->expectsOutput('telegram_dispatch: installed_disabled')
            ->assertSuccessful();
    }

    public function test_disabled_workflow_without_explicit_allowance_exits_non_zero(): void
    {
        $this->artisan('intake:activation-diagnose')
            ->expectsOutput('workflow_status: disabled')
            ->assertFailed();
    }

    public function test_enabled_diagnostic_accepts_distinct_general_destinations(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => null,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => null,
        ])->save();

        $this->artisan('intake:activation-diagnose')
            ->expectsOutput('destinations_ready: yes')
            ->assertFailed();
    }

    public function test_missing_migration_record_is_a_hard_failure_even_when_disabled_is_allowed(): void
    {
        DB::table('migrations')->where('migration', '2026_07_15_000040_create_intake_activation_workflow_tables')->delete();

        $this->artisan('intake:activation-diagnose', ['--allow-disabled' => true])
            ->expectsOutput('schema_ready: yes')
            ->expectsOutput('migrations_recorded: no')
            ->assertFailed();
    }
}
