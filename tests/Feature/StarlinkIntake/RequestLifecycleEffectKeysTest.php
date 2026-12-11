<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use Tests\TestCase;

/**
 * The lifecycle table must speak the vocabulary the submission rows actually
 * carry.
 *
 * `intake_submissions.command` stores `CommandHandler::key()` —
 * `device_stop`, `device_temporary_stop`, `stopped_device_reactivation`. The
 * table originally matched the ASCII slash aliases (`stop`, `tempstop`,
 * `reactivate`) from `PublicRequestTypes::TYPES[...]['command']`, which no
 * submission ever stores — so the completion card, the `service_status`
 * write, the Data-Entry task and the customer completion message silently
 * never fired in production while every fixture used the same wrong words.
 */
final class RequestLifecycleEffectKeysTest extends TestCase
{
    public function test_real_stored_command_keys_map_to_their_effects(): void
    {
        $stop = RequestLifecycleEffect::forCommand('device_stop');
        $this->assertNotNull($stop, 'device_stop — the stored command key — has no lifecycle effect');
        $this->assertSame(ServiceStatus::Suspended, $stop->serviceStatus);
        $this->assertSame(RequestLifecycleEffect::OPERATION_STOP, $stop->operation);

        $tempStop = RequestLifecycleEffect::forCommand('device_temporary_stop');
        $this->assertNotNull($tempStop, 'device_temporary_stop has no lifecycle effect');
        $this->assertSame(ServiceStatus::Suspended, $tempStop->serviceStatus);
        $this->assertSame(RequestLifecycleEffect::OPERATION_TEMPORARY_STOP, $tempStop->operation);

        $reactivation = RequestLifecycleEffect::forCommand('stopped_device_reactivation');
        $this->assertNotNull($reactivation, 'stopped_device_reactivation has no lifecycle effect');
        $this->assertSame(ServiceStatus::Active, $reactivation->serviceStatus);
        $this->assertSame(RequestLifecycleEffect::OPERATION_REACTIVATION, $reactivation->operation);
    }

    /**
     * Pins the vocabulary to the registry so the two cannot drift apart again:
     * every key with an account effect is a real registered command key, the
     * split between effectful and effect-free types is exactly the documented
     * one, and the retired slash-alias spellings stay dead.
     */
    public function test_effect_keys_are_registered_command_keys_and_nothing_else(): void
    {
        $registered = $this->app->make(CommandRegistry::class)->keys();

        $withEffect = array_values(array_filter(
            $registered,
            static fn (string $key): bool => RequestLifecycleEffect::touchesAccount($key),
        ));

        $this->assertSame(
            ['device_stop', 'device_temporary_stop', 'stopped_device_reactivation'],
            $withEffect,
            'the set of registered commands with an account effect moved',
        );

        // The control: the effect-free types stay effect-free.
        $this->assertNull(RequestLifecycleEffect::forCommand('fault'));
        $this->assertNull(RequestLifecycleEffect::forCommand('password_change'));
        $this->assertNull(RequestLifecycleEffect::forCommand('new_activation'));

        // The wrong vocabulary that hid this defect: no submission row ever
        // stored these, and matching them again would be a second spelling of
        // one contract.
        $this->assertNull(RequestLifecycleEffect::forCommand('stop'));
        $this->assertNull(RequestLifecycleEffect::forCommand('tempstop'));
        $this->assertNull(RequestLifecycleEffect::forCommand('reactivate'));
    }
}
