<?php

declare(strict_types=1);

namespace Tests\Unit\Intake;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use PHPUnit\Framework\TestCase;

/**
 * What completing a request does to its account, decided in one place.
 *
 * A pure lookup with no I/O, so the rule can be read and tested on its own —
 * and so the Telegram path and the web path cannot come to different
 * conclusions about the same request type, which is the failure this object
 * exists to make impossible.
 *
 * The interesting property is that stop and temporary stop CONVERGE on the
 * account and stay DISTINCT as requests. The business difference is real and
 * lives in the request type, its history and what the customer is told; the
 * account, meanwhile, has one honest answer for both — the service is
 * suspended. Modelling that as one field would lose the request distinction;
 * modelling it as two account statuses would invent a state the estate does
 * not have.
 *
 * The keys here are the STORED command keys (`device_stop`, …) — the values
 * `CommandHandler::key()` writes — not the ASCII slash aliases. The table
 * once matched the aliases and the whole lifecycle silently never fired;
 * RequestLifecycleEffectKeysTest pins the vocabulary to the registry.
 */
final class RequestLifecycleEffectTest extends TestCase
{
    public function test_stop_and_temporary_stop_both_suspend_the_account(): void
    {
        $this->assertSame(ServiceStatus::Suspended, RequestLifecycleEffect::forCommand('device_stop')?->serviceStatus);
        $this->assertSame(ServiceStatus::Suspended, RequestLifecycleEffect::forCommand('device_temporary_stop')?->serviceStatus);
    }

    public function test_reactivation_activates_the_account(): void
    {
        $this->assertSame(ServiceStatus::Active, RequestLifecycleEffect::forCommand('stopped_device_reactivation')?->serviceStatus);
    }

    public function test_stop_and_temporary_stop_remain_distinct_operations(): void
    {
        // The account effect converges; the operation must not, or Data Entry
        // and the workspace lose the ability to tell them apart.
        $this->assertNotSame(
            RequestLifecycleEffect::forCommand('device_stop')?->operation,
            RequestLifecycleEffect::forCommand('device_temporary_stop')?->operation,
        );
    }

    public function test_a_request_type_with_no_account_effect_has_none(): void
    {
        /*
         * The control, and the reason this returns null rather than a
         * do-nothing effect: a fault or a password change completing must not
         * touch `service_status` at all. An effect object that "applies
         * nothing" would still be a write path somebody could later widen by
         * accident.
         *
         * `new` is here too. New activation already writes the account through
         * ActivationWorkflowService::applyActivation(), and a second writer for
         * the same transition is how two paths start disagreeing.
         */
        foreach (['fault', 'password_change', 'new_activation'] as $command) {
            $this->assertNull(
                RequestLifecycleEffect::forCommand($command),
                "{$command} must not carry an account effect",
            );
        }
    }

    public function test_an_unknown_command_has_no_effect_rather_than_a_default(): void
    {
        // Fails closed. A command this does not recognise writes nothing,
        // rather than falling through to whichever case is listed first.
        $this->assertNull(RequestLifecycleEffect::forCommand('package_change'));
        $this->assertNull(RequestLifecycleEffect::forCommand(''));
    }

    public function test_every_effect_names_the_operation_it_records(): void
    {
        // The operation is stored on the Data Entry task explicitly, so the web
        // UI and the Telegram message never infer it from display text.
        foreach (['device_stop', 'device_temporary_stop', 'stopped_device_reactivation'] as $command) {
            $operation = RequestLifecycleEffect::forCommand($command)?->operation;
            $this->assertIsString($operation);
            $this->assertNotSame('', $operation);
        }
    }
}
