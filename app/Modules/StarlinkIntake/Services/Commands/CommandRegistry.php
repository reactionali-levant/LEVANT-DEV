<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * Maps an incoming command keyword (e.g. "/جديد") to a command key
 * ("new_activation") and that key to its output topic thread id. Adding a
 * command later = a config row + a handler; no change here.
 *
 * It is also where the per-command POLICY tables live — the destination mode
 * and the supervisor approval gate. Both are properties of the request type,
 * both are consulted by several unrelated surfaces, and both were previously
 * spelled as `=== 'new_activation'` in whichever file needed them. See
 * `RequestApprovalPolicy` for what that cost.
 */
final class CommandRegistry
{
    /** @var array<string,CommandHandler> */
    private array $handlers;

    /** @var array<string,RequestDestinationMode> */
    private array $destinationModes;

    /** @var array<string,RequestApprovalPolicy> */
    private array $approvalPolicies;

    public function __construct(
        private readonly Config $config,
        NewActivationCommand $newActivation,
        FaultCommand $fault,
        PasswordChangeCommand $passwordChange,
        DeviceStopCommand $deviceStop,
        DeviceTemporaryStopCommand $deviceTemporaryStop,
        StoppedDeviceReactivationCommand $reactivation,
        PlanChangeCommand $planChange,
        TechnicalAccountAdditionCommand $technicalAccount,
    ) {
        $this->handlers = [
            $newActivation->key() => $newActivation,
            $fault->key() => $fault,
            $passwordChange->key() => $passwordChange,
            $deviceStop->key() => $deviceStop,
            $deviceTemporaryStop->key() => $deviceTemporaryStop,
            $reactivation->key() => $reactivation,
            $planChange->key() => $planChange,
            $technicalAccount->key() => $technicalAccount,
        ];

        $this->destinationModes = [
            $newActivation->key() => RequestDestinationMode::NewDestination,
            $fault->key() => RequestDestinationMode::ExistingAccount,
            $passwordChange->key() => RequestDestinationMode::ExistingAccount,
            $deviceStop->key() => RequestDestinationMode::ExistingAccount,
            $deviceTemporaryStop->key() => RequestDestinationMode::ExistingAccount,
            $reactivation->key() => RequestDestinationMode::ExistingAccount,
            $planChange->key() => RequestDestinationMode::ExistingAccount,
            $technicalAccount->key() => RequestDestinationMode::ExistingAccount,
        ];

        /*
         * The supervisor gate, in one table.
         *
         * The owner extended it from New Activation alone to the three requests
         * that change whether a device RUNS. Those are the ones a branch can be
         * billed for, or left without service, by somebody who only had to know
         * a device number — so a Classification Supervisor sees them first.
         *
         * `fault` and `password_change` stay ungated deliberately: neither
         * changes the service state of an account, and putting a supervisor in
         * front of a broken dish delays a repair to approve nothing.
         *
         * `plan_change` is gated (owner, 2026-10-03): it changes what a device
         * costs. Direct, not with a package — the target is derived from the
         * account (`PlanChangeIntentResolver`), so approving it chooses nothing.
         *
         * `technical_account_addition` is ungated (owner, 2026-10-22): «رقم
         * الجهاز → الإيميل → الرقم» and then ordinary Operator work, like a
         * password change — it changes neither the service nor the bill.
         */
        $this->approvalPolicies = [
            $newActivation->key() => RequestApprovalPolicy::SupervisorWithPackage,
            $fault->key() => RequestApprovalPolicy::NotRequired,
            $passwordChange->key() => RequestApprovalPolicy::NotRequired,
            $deviceStop->key() => RequestApprovalPolicy::SupervisorDirect,
            $deviceTemporaryStop->key() => RequestApprovalPolicy::SupervisorDirect,
            $reactivation->key() => RequestApprovalPolicy::SupervisorDirect,
            $planChange->key() => RequestApprovalPolicy::SupervisorDirect,
            $technicalAccount->key() => RequestApprovalPolicy::NotRequired,
        ];
    }

    /** @return string|null command key, or null if the text is not a command */
    public function resolve(string $text): ?string
    {
        $map = (array) $this->config->get('starlink_intake.commands', []);

        $text = mb_strtolower(trim($text));
        $normalized = array_change_key_case($map, CASE_LOWER);

        return $normalized[$text] ?? null;
    }

    public function handlerFor(string $commandKey): ?CommandHandler
    {
        return $this->handlers[$commandKey] ?? null;
    }

    public function destinationModeFor(string $commandKey): ?RequestDestinationMode
    {
        return $this->destinationModes[$commandKey] ?? null;
    }

    public function requiresDestinationRouting(string $commandKey): bool
    {
        return $this->destinationModeFor($commandKey) === RequestDestinationMode::NewDestination;
    }

    public function isAccountScoped(string $commandKey): bool
    {
        return $this->destinationModeFor($commandKey) === RequestDestinationMode::ExistingAccount;
    }

    /**
     * An unknown key is treated as needing approval, not as exempt.
     *
     * The fail-safe direction. A command that reaches routing without a policy
     * row is a bug either way, and the two ways of being wrong are not equal:
     * defaulting to `NotRequired` puts unapproved work in an Operator's queue
     * silently, while defaulting the other way stops in front of a supervisor
     * who can see something is off.
     */
    public function approvalPolicyFor(string $commandKey): RequestApprovalPolicy
    {
        return $this->approvalPolicies[$commandKey] ?? RequestApprovalPolicy::SupervisorDirect;
    }

    /**
     * Does this request type wait for a Classification Supervisor?
     *
     * The single authority. Every surface that routes a new request — the
     * Telegram wizard, the shared submission service, the operator queue and
     * the approval keyboard — asks this rather than naming a command, which is
     * what let a request be gated on one surface and not another.
     */
    public function requiresSupervisorApproval(string $commandKey): bool
    {
        return $this->approvalPolicyFor($commandKey)->requiresSupervisor();
    }

    /** Does approving it mean choosing a package? New Activation only. */
    public function approvalSelectsPackage(string $commandKey): bool
    {
        return $this->approvalPolicyFor($commandKey)->selectsPackage();
    }

    /** @return array<string,array{destination_mode:string,account_scoped:bool,requires_destination_routing:bool}> */
    public function requestTypes(): array
    {
        $types = [];
        foreach ($this->destinationModes as $key => $mode) {
            $types[$key] = [
                'destination_mode' => $mode->value,
                'account_scoped' => $mode === RequestDestinationMode::ExistingAccount,
                'requires_destination_routing' => $mode === RequestDestinationMode::NewDestination,
                'approval_policy' => $this->approvalPolicyFor($key)->value,
            ];
        }

        return $types;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->destinationModes);
    }

    public function outputThreadId(string $commandKey): ?int
    {
        $id = $this->config->get("starlink_intake.threads.{$commandKey}");

        return $id === null || $id === '' ? null : (int) $id;
    }
}
