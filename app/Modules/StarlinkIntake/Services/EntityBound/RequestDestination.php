<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;

/**
 * Where one request is going, fully resolved and fully authorised.
 *
 * The Entity, the classification derived from it, the platform user whose
 * authority it was checked against — and the Distribution Place, when there
 * is one.
 *
 * ## The Place is optional metadata (owner, 2026-10-20)
 *
 * Classification → Entity is the authority. «الجهة الفرعية» says where inside
 * an Entity a device is used, and it never decides whether a request belongs
 * to the person filing it: an Entity with no Place, and an account whose Place
 * is missing or retired, is still a destination. `$place` is null then, and it
 * is never a stand-in record invented to fill the slot. When it is set it is a
 * Place actively assigned to this Entity — checked, never assumed.
 *
 * Only ever constructed by `RequestDestinationService::authorizeFinalDestination()`,
 * after every check has passed. Holding one of these means the checks passed
 * *at the moment it was made* — which is why the service is asked again
 * immediately before the write rather than once at the start of the
 * conversation.
 *
 * The classification is derived, never selected. It is not part of the Telegram
 * flow at all: an operator picks an Entity, and the branch that Entity belongs
 * to follows from it.
 */
final readonly class RequestDestination
{
    public function __construct(
        public User $user,
        public Classification $classification,
        public Entity $entity,
        public ?DistributionPlace $place,
    ) {}

    /**
     * The three ids a submission must persist explicitly.
     *
     * Written out rather than inferred later. `entity_id` in particular cannot
     * be recovered from `distribution_place_id` once a Place is shared, so a
     * row missing it is a row whose destination is genuinely unknown. A null
     * `distribution_place_id` is not that: the Entity is known, and the
     * request simply names no Place inside it.
     *
     * @return array{classification_id:int,entity_id:int,distribution_place_id:?int}
     */
    public function columns(): array
    {
        return [
            'classification_id' => (int) $this->classification->getKey(),
            'entity_id' => (int) $this->entity->getKey(),
            'distribution_place_id' => $this->place === null ? null : (int) $this->place->getKey(),
        ];
    }
}
