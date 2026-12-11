<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Exceptions\ActivationSettingsException;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ActivationSettingsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    public function test_destination_read_requires_admin(): void
    {
        $this->freshEmployee();
        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/platform/admin/intake/bot-settings/destinations')
            ->assertForbidden();
    }

    public function test_fresh_admin_can_store_distinct_destinations(): void
    {
        $admin = $this->freshAdmin();

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                'activation_group_chat_id' => '-100123',
                'activation_group_topic_id' => 10,
                'billing_group_chat_id' => '-100123',
                'billing_group_topic_id' => 20,
            ])->assertOk()
            ->assertJsonPath('destinations.activation_group_topic_id', 10)
            ->assertJsonPath('destinations.billing_group_topic_id', 20);

        $this->assertDatabaseHas('intake_bot_settings', ['id' => 1, 'updated_by_user_id' => $admin->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.activation.settings_updated', 'result' => 'success']);
    }

    public function test_distinct_chats_with_general_topics_are_accepted(): void
    {
        $this->freshAdmin();

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                'activation_group_chat_id' => '-100123',
                'activation_group_topic_id' => null,
                'billing_group_chat_id' => '-100456',
                'billing_group_topic_id' => null,
            ])->assertOk()
            ->assertJsonPath('destinations.activation_group_topic_id', null)
            ->assertJsonPath('destinations.billing_group_topic_id', null);
    }

    public function test_identical_chat_and_general_topic_are_rejected_without_mutation(): void
    {
        $this->freshAdmin();

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                'activation_group_chat_id' => '-100123',
                'activation_group_topic_id' => null,
                'billing_group_chat_id' => '-100123',
                'billing_group_topic_id' => null,
            ])->assertUnprocessable()
            ->assertJsonPath('code', 'activation_destinations_must_differ');

        $this->assertNull(IntakeBotSetting::find(1));
    }

    public function test_zero_and_negative_topics_are_rejected_without_mutation(): void
    {
        $this->freshAdmin();

        foreach ([0, -1] as $topic) {
            $this->withHeaders(['Referer' => 'http://localhost/'])
                ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                    'activation_group_chat_id' => '-100123',
                    'activation_group_topic_id' => $topic,
                    'billing_group_chat_id' => '-100456',
                    'billing_group_topic_id' => null,
                ])->assertUnprocessable();
        }
        $this->assertNull(IntakeBotSetting::find(1));
    }

    public function test_identical_chat_and_topic_are_rejected_without_mutation(): void
    {
        $this->freshAdmin();

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                'activation_group_chat_id' => '-100123',
                'activation_group_topic_id' => 10,
                'billing_group_chat_id' => '-100123',
                'billing_group_topic_id' => 10,
            ])->assertUnprocessable()
            ->assertJsonPath('code', 'activation_destinations_must_differ');

        $this->assertNull(IntakeBotSetting::find(1));
    }

    public function test_service_layer_rejects_non_admin_even_without_http_middleware(): void
    {
        $employee = $this->freshEmployee();

        try {
            app(ActivationSettingsService::class)->update($employee, [
                'activation_group_chat_id' => '-100123',
                'billing_group_chat_id' => '-100456',
            ]);
            $this->fail('Expected service-level authorization failure.');
        } catch (ActivationSettingsException $e) {
            $this->assertSame('forbidden', $e->getMessage());
        }

        $this->assertNull(IntakeBotSetting::find(1));
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.activation.settings_update_denied', 'result' => 'denied']);
    }

    public function test_settings_write_requires_fresh_two_factor(): void
    {
        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => now()->subMinutes(20)->timestamp]);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->putJson('/api/platform/admin/intake/bot-settings/destinations', [
                'activation_group_chat_id' => '-100123',
                'billing_group_chat_id' => '-100456',
            ])->assertForbidden()
            ->assertJsonPath('code', '2fa_fresh_required');
    }
}
