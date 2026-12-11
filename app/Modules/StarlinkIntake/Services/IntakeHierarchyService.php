<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Support\Collection;

/**
 * Supplies the Classification -> Entity -> Distribution Place options the
 * intake wizard offers, and validates what comes back.
 *
 * Telegram senders are not platform users — an `intake_senders` row is a chat
 * identity with no `user_scope_grants` — so their allowed hierarchy cannot come
 * from the account scope resolver. It comes from their intake party's
 * classification link instead.
 *
 * That link is **required** to file a new structured request. An unlinked party
 * grants nothing: `null` is the absence of a decision, not a wildcard, and
 * treating it as "every active classification" would hand a party the whole
 * organisation by omission. Senders of an unlinked party are told to ask an
 * administrator to link it. Existing submissions and jobs filed before the
 * hierarchy are untouched and stay readable through their snapshots.
 *
 * Nothing here creates master data. A missing entity or place is reported back
 * to the sender, never invented.
 */
final class IntakeHierarchyService
{
    /** Options shown per page in a Telegram list. */
    public const PAGE_SIZE = 20;

    /**
     * The classifications a sender may file under: exactly the one it belongs
     * to, or none.
     *
     * Read from `intake_senders.classification_id` directly — the sender belongs
     * to a classification, not to a party that points at one. The old two-hop
     * read through the intake party is gone.
     *
     * Returns an empty collection — never "all" — when the sender is unknown,
     * unassigned, or its classification has been deactivated. Callers turn that
     * into an "ask an administrator" reply.
     *
     * @return Collection<int,Classification>
     */
    public function classificationsFor(?IntakeSender $sender): Collection
    {
        if ($sender === null || $sender->classification_id === null) {
            return new Collection;
        }

        return Classification::query()
            ->where('is_active', true)
            ->whereKey($sender->classification_id)
            ->orderBy('name_normalized')
            ->get(['id', 'name']);
    }

    /** @return Collection<int,Entity> */
    public function entitiesFor(int $classificationId): Collection
    {
        return Entity::query()
            ->where('is_active', true)
            ->where('classification_id', $classificationId)
            ->orderBy('name_normalized')
            ->get(['id', 'name', 'classification_id']);
    }

    /** @return Collection<int,DistributionPlace> */
    public function placesFor(int $entityId): Collection
    {
        return DistributionPlace::query()
            ->where('is_active', true)
            ->where('entity_id', $entityId)
            ->orderBy('name_normalized')
            ->get(['id', 'name', 'entity_id']);
    }

    /**
     * Resolves a sender's typed answer against a list.
     *
     * Accepts the printed number, or an exact/partial name so a sender who
     * knows their branch can type it instead of counting. Ambiguous partial
     * matches are refused rather than guessed.
     *
     * @param  Collection<int,covariant \Illuminate\Database\Eloquent\Model>  $options
     */
    public function resolveChoice(Collection $options, string $answer, int $page = 0): ?int
    {
        $answer = trim($answer);
        if ($answer === '') {
            return null;
        }

        if (ctype_digit($answer)) {
            $index = ((int) $answer) - 1 + ($page * self::PAGE_SIZE);
            $match = $options->values()->get($index);

            return $match?->id;
        }

        $exact = $options->filter(fn ($option): bool => trim($option->name) === $answer);
        if ($exact->count() === 1) {
            return $exact->first()->id;
        }

        $partial = $options->filter(fn ($option): bool => mb_stripos($option->name, $answer) !== false);

        return $partial->count() === 1 ? $partial->first()->id : null;
    }

    /**
     * A numbered page of options plus whether more remain.
     *
     * @param  Collection<int,covariant \Illuminate\Database\Eloquent\Model>  $options
     * @return array{lines:list<string>,has_more:bool,total:int}
     */
    public function page(Collection $options, int $page = 0): array
    {
        $slice = $options->values()->slice($page * self::PAGE_SIZE, self::PAGE_SIZE);
        $lines = [];
        $number = $page * self::PAGE_SIZE + 1;
        foreach ($slice as $option) {
            $lines[] = $number.'. '.$option->name;
            $number++;
        }

        return [
            'lines' => $lines,
            'has_more' => $options->count() > ($page + 1) * self::PAGE_SIZE,
            'total' => $options->count(),
        ];
    }

    /**
     * Confirms a submitted triple still hangs together and is still active.
     * The wizard already constrains the choices; this is the check that a
     * replayed or hand-built payload cannot bypass.
     */
    public function isConsistent(?int $classificationId, ?int $entityId, ?int $placeId): bool
    {
        if ($classificationId === null || $entityId === null || $placeId === null) {
            return false;
        }

        // A classification deactivated mid-conversation invalidates the triple:
        // the wizard would no longer offer it, so a resumed conversation must
        // not slip past on a stale choice.
        if (! Classification::query()->where('is_active', true)->whereKey($classificationId)->exists()) {
            return false;
        }

        $entity = Entity::query()->where('is_active', true)->find($entityId);
        if ($entity === null || (int) $entity->classification_id !== $classificationId) {
            return false;
        }

        $place = DistributionPlace::query()->where('is_active', true)->find($placeId);

        return $place !== null && (int) $place->entity_id === $entityId;
    }

    /**
     * Canonical names for the snapshot columns, so history stays readable even
     * if a record is later renamed or deactivated.
     *
     * @return array{classification:?string,entity:?string,distribution_place:?string}
     */
    public function names(?int $classificationId, ?int $entityId, ?int $placeId): array
    {
        return [
            'classification' => $classificationId === null ? null : Classification::query()->find($classificationId)?->name,
            'entity' => $entityId === null ? null : Entity::query()->find($entityId)?->name,
            'distribution_place' => $placeId === null ? null : DistributionPlace::query()->find($placeId)?->name,
        ];
    }
}
