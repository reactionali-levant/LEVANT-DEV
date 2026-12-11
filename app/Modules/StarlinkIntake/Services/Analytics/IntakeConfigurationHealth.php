<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;

/**
 * Active Classifications that cannot do their intake job as configured.
 *
 * Administrator-only, and high-signal by design: every count here is a gap an
 * administrator closes on an existing page, and nothing is a warning about a
 * normal state.
 *
 * Both rules are asked of `IntakeRoutingService`, the code that routes the
 * requests, rather than re-stated: a Classification this page calls healthy
 * is one routing will actually use.
 *
 *   - no usable request group — since the env fallback was retired, its
 *     requests reach no group at all; the reason says why the group fails
 *   - no active Operator — nobody is told about its requests directly
 */
final readonly class IntakeConfigurationHealth
{
    public const GROUP_MISSING = 'missing';

    public const GROUP_INACTIVE = 'inactive';

    public const GROUP_INVALID_CHAT = 'invalid_chat_id';

    /** How many offenders are named, per list. The counts are always whole. */
    private const LISTED = 25;

    public function __construct(private IntakeRoutingService $routing) {}

    /** @return array<string,mixed> */
    public function summarize(): array
    {
        // One query per relation for every Classification, not one per row.
        $classifications = Classification::query()
            ->where('is_active', true)
            ->with(['group', 'operators.user'])
            ->orderBy('name')
            ->get();

        $withoutGroup = [];
        $withoutOperator = [];
        foreach ($classifications as $classification) {
            if ($this->routing->routableGroupFor($classification) === null) {
                $withoutGroup[] = [
                    'id' => $classification->id,
                    'name' => $classification->name,
                    'reason' => $this->groupFailure($classification),
                ];
            }
            if ($this->routing->operatorsFor($classification)->isEmpty()) {
                $withoutOperator[] = ['id' => $classification->id, 'name' => $classification->name];
            }
        }

        return [
            'classifications_active' => $classifications->count(),
            'classifications_with_group' => $classifications->count() - count($withoutGroup),
            'classifications_without_group' => count($withoutGroup),
            'classifications_without_group_list' => array_slice($withoutGroup, 0, self::LISTED),
            'classifications_without_operator' => count($withoutOperator),
            'classifications_without_operator_list' => array_slice($withoutOperator, 0, self::LISTED),
            // Jobs Billing never received: the dispatch to Telegram failed and
            // the recovery path has not delivered them yet.
            'activation_dispatch_failed' => IntakeActivationJob::query()
                ->where('status', ActivationStatus::DispatchFailed->value)
                ->count(),
        ];
    }

    private function groupFailure(Classification $classification): string
    {
        $group = $classification->group;
        if ($group === null) {
            return self::GROUP_MISSING;
        }

        return $group->is_active ? self::GROUP_INVALID_CHAT : self::GROUP_INACTIVE;
    }
}
