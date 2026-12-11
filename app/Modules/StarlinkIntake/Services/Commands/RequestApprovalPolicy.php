<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

/**
 * Whether a request type needs a Classification Supervisor's approval before an
 * Operator may act on it — and, if so, what pressing «موافقة» does.
 *
 * ## Why this is a table and not `$command === 'new_activation'`
 *
 * That comparison was written four times: twice in `IntakeBotService`, once in
 * `SenderRequestSubmissionService::route()` and once in the approval callback
 * that decides whether to ask for a package. Three of them decided ROUTING and
 * the fourth decided a KEYBOARD, and nothing tied them together — so the owner
 * adding stop, temporary stop and reactivation to the gate meant finding all
 * four and hoping. A request gated on Telegram and ungated on the web is not a
 * cosmetic inconsistency: it is an Operator acting on work nobody approved.
 *
 * `CommandRegistry` already answers the other per-command questions
 * (`destinationModeFor`, `isAccountScoped`), so the policy sits beside them and
 * every surface reads the same row.
 *
 * ## The package is part of the policy, not a separate fact
 *
 * New Activation's approval asks the Supervisor which package to activate,
 * because approving one IS choosing it — the activation workflow cannot start
 * without it. Stopping a device has no such choice, so «موافقة» there approves
 * directly and nothing asks for a package it would then ignore.
 *
 * The two live in one enum because they are one decision made twice: a future
 * type that needs approval must state which kind it needs, and there is nowhere
 * to add it that the keyboard would not see.
 */
enum RequestApprovalPolicy: string
{
    /**
     * Straight to the Operator.
     *
     * `fault` and `password_change`. Neither changes what a device costs or
     * whether it runs, and the owner has not asked for them to be gated —
     * adding them here would silently put a supervisor in front of every
     * broken dish.
     */
    case NotRequired = 'not_required';

    /** Supervisor approval, and approving means choosing the package. */
    case SupervisorWithPackage = 'supervisor_with_package';

    /** Supervisor approval, and approving is the whole action. */
    case SupervisorDirect = 'supervisor_direct';

    public function requiresSupervisor(): bool
    {
        return $this !== self::NotRequired;
    }

    /**
     * Does pressing «موافقة» have to ask for a package first?
     *
     * Only New Activation. Asked as a property of the policy rather than by
     * re-testing the command key at the keyboard, so a new gated type cannot
     * accidentally inherit the package step by being spelled similarly.
     */
    public function selectsPackage(): bool
    {
        return $this === self::SupervisorWithPackage;
    }
}
