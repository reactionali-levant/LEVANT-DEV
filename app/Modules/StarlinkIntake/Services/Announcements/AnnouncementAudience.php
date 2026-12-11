<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Announcements;

use InvalidArgumentException;

/**
 * Who an announcement is meant for: the saved definition, resolved afresh by
 * every send (`AnnouncementAudienceResolver`).
 *
 * The rule is the union of two parts, deduplicated by person:
 *
 *  - the identity kinds chosen (Senders, Classification Supervisors,
 *    Operators) inside the Classifications chosen — null meaning every
 *    Classification the person sending may address;
 *  - Platform Users named one by one, in addition.
 *
 * Announcements before audiences went to every active Sender; that is what a
 * missing definition still means (`legacyDefault()`).
 */
final readonly class AnnouncementAudience
{
    public const SENDERS = 'sender';

    public const SUPERVISORS = 'supervisor';

    public const OPERATORS = 'operator';

    public const KINDS = [self::SENDERS, self::SUPERVISORS, self::OPERATORS];

    /** Named people per audience: a list to choose from, not a directory. */
    public const MAX_USERS = 200;

    /**
     * @param  list<int>|null  $classificationIds  null: every Classification the sender may address
     * @param  list<string>  $kinds
     * @param  list<int>  $userIds
     */
    private function __construct(
        public ?array $classificationIds,
        public array $kinds,
        public array $userIds,
    ) {}

    /**
     * From what a client sent, or what was saved. Refuses anything it cannot
     * read rather than dropping it — an audience quietly narrower than the one
     * shown would send to fewer people than were promised.
     *
     * @throws InvalidArgumentException invalid_audience
     */
    public static function fromArray(mixed $raw): self
    {
        if (! is_array($raw)) {
            throw new InvalidArgumentException('invalid_audience');
        }

        $classifications = $raw['classification_ids'] ?? null;
        if ($classifications !== null) {
            $classifications = self::ids($classifications);
            if ($classifications === []) {
                throw new InvalidArgumentException('invalid_audience');
            }
        }

        $kinds = $raw['recipient_types'] ?? [];
        if (! is_array($kinds) || array_diff($kinds, self::KINDS) !== []) {
            throw new InvalidArgumentException('invalid_audience');
        }
        $kinds = array_values(array_intersect(self::KINDS, $kinds));

        $users = self::ids($raw['user_ids'] ?? []);
        if (count($users) > self::MAX_USERS || ($kinds === [] && $users === [])) {
            throw new InvalidArgumentException('invalid_audience');
        }

        return new self($classifications, $kinds, $users);
    }

    /** Every active Sender of every Classification the sender may address. */
    public static function legacyDefault(): self
    {
        return new self(null, [self::SENDERS], []);
    }

    /** @return array{classification_ids:list<int>|null, recipient_types:list<string>, user_ids:list<int>} */
    public function toArray(): array
    {
        return [
            'classification_ids' => $this->classificationIds,
            'recipient_types' => $this->kinds,
            'user_ids' => $this->userIds,
        ];
    }

    /** @return list<int> */
    private static function ids(mixed $raw): array
    {
        if (! is_array($raw)) {
            throw new InvalidArgumentException('invalid_audience');
        }

        $ids = [];
        foreach ($raw as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw new InvalidArgumentException('invalid_audience');
            }
            $ids[(int) $id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }
}
