<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;

/**
 * Which Classification names may be drawn on an Operator's Classification
 * question — the one place a Classification name reaches Telegram.
 *
 * Telegram is a third party, and the rule everywhere else is that no
 * Classification name crosses it (ARCHITECTURE § 5). The owner made one narrow
 * exception (2026-10-21): an Intake Operator choosing which of their
 * Classifications a New Activation is for may see the names of the active
 * Classifications they are assigned to, on that question's buttons. A code or
 * a list of branches is a poor way to choose between Classifications somebody
 * serves by name every day.
 *
 * The exception is bounded here, by construction:
 *
 * - **Their own, live.** The names are read from the Operator's current
 *   `intake_operator_party` assignments to active Classifications
 *   (`OperatorHierarchyScopeResolver::classificationsFor()`), at the moment the
 *   buttons are drawn. A Classification reached only through
 *   `starlink-intake.requests.submit-anywhere` is not theirs and is not named.
 * - **This question only.** The routing state machine asks it only when it is
 *   drawing the Classification question, which only an Operator is asked
 *   (`RequestDestinationService::classificationChoicesFor()` is empty for a
 *   Sender and a Supervisor). No review, card, confirmation or other message
 *   reads it.
 * - **Captions only.** The button carries the Classification's id; the name is
 *   never read back.
 *
 * It grants nothing. Which Classifications are offered is the destination
 * authority's decision; this only says how an offered one is drawn.
 */
final readonly class ClassificationChooserNamePolicy
{
    public function __construct(
        private OperatorHierarchyScopeResolver $operatorScope,
    ) {}

    /**
     * Classification id => the name this Operator may be shown for it on the
     * Classification question. A blank name is left out, and is drawn the way
     * a Classification that may not be named is.
     *
     * @return array<int,string>
     */
    public function namesFor(User $user): array
    {
        $names = [];
        foreach ($this->operatorScope->classificationsFor($user) as $classification) {
            $name = trim((string) $classification->name);
            if ($name !== '') {
                $names[(int) $classification->getKey()] = $name;
            }
        }

        return $names;
    }
}
