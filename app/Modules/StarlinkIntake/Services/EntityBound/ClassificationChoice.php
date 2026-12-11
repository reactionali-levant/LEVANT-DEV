<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

/**
 * One Classification offered to an Operator choosing which one a request is
 * for: an internal id to carry, and a caption to draw.
 *
 * ## The caption: the name, for their own Classifications only
 *
 * A Classification name reaches Telegram in exactly one place: this question,
 * for the Classifications the Operator is assigned to now (owner, 2026-10-21;
 * `ClassificationChooserNamePolicy`). They serve those Classifications and
 * see their names on the platform every day, and a name is what a person
 * chooses a Classification by.
 *
 * Anything else this question offers — the Classifications only
 * `starlink-intake.requests.submit-anywhere` reaches — is not theirs, so its
 * name stays off Telegram like every other Classification name. Such an
 * option is drawn by its branches instead, each exactly as the Entity question
 * would draw it (by name where its Classification opted into names, by public
 * code otherwise): nothing appears on that button that the branch question
 * behind it does not show anyway. A Classification has no public code to fall
 * back on — `classifications.code` is an optional administrative field
 * nobody designed to be read outside the platform.
 *
 * ## The id travels, the caption does not
 *
 * `callback_data` carries the Classification's id — a payload, never shown
 * and never trusted: the routing state machine accepts it only when it is one
 * of the Classifications the person may choose at that moment, so a forged or
 * stale id selects nothing. The caption is never read back, so a Classification
 * renamed between drawing and tapping cannot move a request.
 */
final readonly class ClassificationChoice
{
    /** What a tapped Classification button carries, followed by the id. */
    public const CALLBACK_PREFIX = 'nb:cls:';

    /**
     * Previous / Next on the Classification question. Carries a page number
     * and no Classification; the list is rebuilt from current authority. Not a
     * prefix of `CALLBACK_PREFIX`, nor it of this, so neither can be read as
     * the other.
     */
    public const PAGE_CALLBACK_PREFIX = 'nb:cpage:';

    /** How many branches a caption drawn by branches names before it counts the rest. */
    public const BRANCHES_SHOWN = 2;

    /**
     * @param  bool  $named  drawn by its own name — one of the Operator's own
     *                       Classifications — rather than by its branches
     */
    private function __construct(
        public int $id,
        public string $label,
        public bool $named,
    ) {}

    /**
     * One of the Operator's own Classifications, by its name — cut to the
     * same budget as a branch button, on the way out; the stored name is never
     * shortened. The caller passes only a name the policy allowed, never blank.
     */
    public static function named(int $id, string $name): self
    {
        $label = trim($name);
        if (mb_strlen($label) > EntityChoice::LABEL_LIMIT) {
            $label = mb_substr($label, 0, EntityChoice::LABEL_LIMIT - 1).'…';
        }

        return new self($id, $label, true);
    }

    /**
     * A Classification whose name may not be shown, drawn by its branches.
     *
     * @param  list<EntityChoice>  $branches  the Classification's branches as the
     *                                        Entity question would draw them, in
     *                                        that question's order
     */
    public static function byBranches(int $id, array $branches): self
    {
        $shown = array_map(
            static fn (EntityChoice $branch): string => $branch->label,
            array_slice($branches, 0, self::BRANCHES_SHOWN),
        );
        $rest = count($branches) - count($shown);
        $suffix = $rest > 0 ? ' +'.$rest : '';

        // The same budget as one branch button, and the count is never the
        // part that is cut: "+5" is what tells somebody the list goes on.
        $body = implode('، ', $shown);
        $room = EntityChoice::LABEL_LIMIT - mb_strlen($suffix);
        if (mb_strlen($body) > $room) {
            $body = mb_substr($body, 0, $room - 1).'…';
        }

        return new self($id, $body.$suffix, false);
    }

    /** The id a tapped button carries, or null for anything else. */
    public static function idFrom(string $raw): ?int
    {
        return preg_match('/^'.preg_quote(self::CALLBACK_PREFIX, '/').'([1-9][0-9]{0,18})$/', $raw, $m) === 1
            ? (int) $m[1]
            : null;
    }

    public function callbackData(): string
    {
        return self::CALLBACK_PREFIX.$this->id;
    }
}
