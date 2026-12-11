<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use InvalidArgumentException;

/**
 * A branch typed by name, matched against a set somebody else already decided.
 *
 * Pure: it is handed the Entities to search — authorised, narrowed to the
 * chosen Classification and limited to the ones whose names may be shown —
 * and never reads the database. It cannot widen anything because it has
 * nothing to widen from; it only says which of those the typed text names.
 *
 * ## Safety over convenience
 *
 * Only an EXACT name resolves a request, and only when it is unique. Exact
 * means equal in the estate's own canonical form (`NormalizedName`: composed,
 * trimmed, inner whitespace collapsed) with case folded — nothing looser: a
 * near-miss that resolved would file a request against a branch the person did
 * not name.
 *
 * Inside one Classification the estate already refuses two branches with one
 * canonical name (`entities_parent_name_unique`), so an exact match is
 * normally unique by construction. Folded case, or a collation that compares
 * differently from PHP, can still make two read the same here — and then
 * they are offered side by side, never chosen between.
 *
 * Everything else is a list to choose from, never a choice. A partial name is matched
 * more loosely — Arabic letter forms that people type interchangeably (أ إ آ ا,
 * ة ه, ى ي) and diacritics are folded — because a candidate is only ever
 * offered; even a single partial match waits for a tap.
 */
final readonly class EntityNameSearch
{
    /** One branch has exactly this name: the request may be filed against it. */
    public const EXACT = 'exact';

    /** Several branches have exactly this name: the person must pick one. */
    public const SAME_NAME = 'same_name';

    /** The text is part of some names: candidates, never a choice. */
    public const PARTIAL = 'partial';

    public const NONE = 'none';

    /**
     * The shortest text searched for inside names. One letter matches most of
     * any list and narrows nothing.
     */
    public const MIN_PARTIAL_LENGTH = 2;

    /**
     * @param  list<Entity>  $entities  the matches, in the order they were given
     */
    private function __construct(
        public string $kind,
        public array $entities,
    ) {}

    /**
     * @param  iterable<Entity>  $entities  already authorised and narrowed; only
     *                                      ones whose names may be shown
     */
    public static function in(iterable $entities, string $typed): self
    {
        $exactNeedle = self::normalize($typed);
        if ($exactNeedle === '') {
            return new self(self::NONE, []);
        }
        $looseNeedle = self::fold($exactNeedle);
        $searchesInside = mb_strlen($looseNeedle) >= self::MIN_PARTIAL_LENGTH;

        $exact = [];
        $partial = [];
        foreach ($entities as $entity) {
            $name = self::normalize((string) $entity->name);
            if ($name === '') {
                continue;
            }
            if ($name === $exactNeedle) {
                $exact[] = $entity;
            } elseif ($searchesInside && str_contains(self::fold($name), $looseNeedle)) {
                $partial[] = $entity;
            }
        }

        return match (true) {
            count($exact) === 1 => new self(self::EXACT, $exact),
            $exact !== [] => new self(self::SAME_NAME, $exact),
            $partial !== [] => new self(self::PARTIAL, $partial),
            default => new self(self::NONE, []),
        };
    }

    /** The branch the typed name resolves to — only an exact, unique match. */
    public function resolved(): ?Entity
    {
        return $this->kind === self::EXACT ? $this->entities[0] : null;
    }

    /**
     * The canonical name with case folded, or empty for text that cannot be a
     * name at all — blank, malformed, or longer than any name may be — which
     * matches nothing.
     */
    public static function normalize(string $text): string
    {
        try {
            $name = NormalizedName::from($text);
        } catch (InvalidArgumentException) {
            return '';
        }

        return $name === null ? '' : mb_strtolower($name->normalized);
    }

    /** The looser form a partial name is compared in. Never used to resolve. */
    private static function fold(string $normalized): string
    {
        $withoutMarks = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $normalized);

        return strtr($withoutMarks, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    }
}
