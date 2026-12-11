<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

/**
 * One Entity offered to somebody choosing a destination: what identifies it,
 * and what they are shown.
 *
 * The two are separate types of thing and this object exists to keep them from
 * being confused. `code` is the six-character public code — the identifier the
 * server resolves, the value a tapped button carries back, and the only field
 * anything is allowed to route or authorise on. `label` is text drawn on a
 * screen and never read back by anything.
 *
 * ## Why a label exists at all
 *
 * `RoutingPrompt`'s original design had nowhere to put one, deliberately: "a
 * formatter is where a name slips back in: somebody adds `$entity->name` to a
 * message just for clarity and nothing objects. Here there is nothing to add it
 * to." That reasoning still holds for every message the bot composes.
 *
 * What changed is that a Classification may now opt its own branches into being
 * named — `classifications.telegram_show_entity_names` — because for some
 * branches a code costs more in misrouted requests than a name costs in
 * exposure. The exception is bounded by construction rather than by discipline:
 * it exists only on this object, only for Entities, only where somebody is
 * being asked to choose one, and only for the Entities that person is already
 * authorised for.
 *
 * ## The label is not an identifier
 *
 * A name can be edited between the moment a button is drawn and the moment it
 * is tapped. Nothing reads `label` back, so a rename cannot move a request: the
 * callback carries `code`, the server resolves that, and the stale label is
 * simply text that was true when it was drawn.
 */
final readonly class EntityChoice
{
    /**
     * How long a label may be before it is cut.
     *
     * Telegram accepts a long button caption and then draws it in a way nobody
     * can read on a phone. Entity names are allowed 160 characters; a branch
     * that uses them all becomes a button that pushes the others off the
     * screen. The cut is deterministic and it happens here, on the way out —
     * the stored name is never shortened.
     */
    public const LABEL_LIMIT = 48;

    /**
     * The prefix a tapped Entity button carries back.
     *
     * `nb:` for "named branch". A prefix of its own rather than reusing `na:`,
     * so the dispatcher can tell a routing answer from a new-activation field
     * without inspecting what follows it.
     *
     * Here rather than on the trait that renders the keyboard, because a trait
     * constant cannot be read through the trait's own name — and because the
     * prefix and the code it carries are one contract, which is what this
     * object is.
     */
    public const CALLBACK_PREFIX = 'nb:entity:';

    /**
     * How many Entities are drawn on one page of the keyboard.
     *
     * Not a Telegram limit — theirs is far higher. This is the point past which
     * a keyboard stops being a choice and becomes a scroll, so the list pages
     * rather than growing. It never falls back to codes: a Classification that
     * asked for names asked for them at every size.
     */
    public const PAGE_SIZE = 8;

    /**
     * The prefix a Previous / Next button carries back.
     *
     * Followed by a page number and nothing else. It names no Entity, so it
     * cannot carry one that has since left the actor's scope — the page is
     * rebuilt from their current grants when they tap it.
     */
    public const PAGE_CALLBACK_PREFIX = 'nb:page:';

    /**
     * The counter between the arrows.
     *
     * Telegram requires `callback_data` on every button, and this one is a
     * label. Answering it by doing nothing is safer than leaving it to fall
     * through to a handler that was written for something else.
     */
    public const PAGE_NOOP = 'nb:page:noop';

    /**
     * «بدون جهة فرعية» — the answer to the Place question that names none.
     *
     * A Distribution Place is optional metadata (owner, 2026-10-20). A branch
     * with several Places still asks which one, and this is the explicit way to
     * say "none of them": the request is then filed against the branch with no
     * Place. It carries no identifier, so it can neither name a Place nor move
     * the Entity already chosen — the routing state machine accepts it only at
     * the Place question, and re-authorises the Entity before resolving.
     *
     * `nb:place:` rather than a code: a public code is six characters of
     * `[A-HJ-NP-Z2-9]` and this contains colons, so the two cannot collide.
     */
    public const NO_PLACE_CALLBACK = 'nb:place:none';

    /** What the «no Place» button reads, and what typing it means. */
    public const NO_PLACE_LABEL = 'بدون جهة فرعية';

    /**
     * «كل الجهات» — under a short list of search results, back to the whole
     * branch question. It carries the first page (`PAGE_CALLBACK_PREFIX`) and no
     * branch, so the list is rebuilt from current authority like any page.
     */
    public const ALL_BRANCHES_LABEL = 'كل الجهات';

    /**
     * @param  bool  $named  whether this branch's Classification opted into
     *                       names. Carried explicitly rather than inferred from
     *                       `label !== $code`, because those are two different
     *                       facts that happen to coincide: a branch whose
     *                       Classification opted in and whose name is unusable
     *                       is drawn with its code and is still a branch that
     *                       gets a button. Inferring it put that branch back in
     *                       the typed list, inside a Classification whose other
     *                       branches were buttons.
     */
    private function __construct(
        public string $code,
        public string $label,
        public bool $named,
    ) {}

    /** The current behaviour: the code is both the identifier and the label. */
    public static function byCode(string $code): self
    {
        return new self($code, $code, false);
    }

    /**
     * Named, for a Classification that has opted in.
     *
     * Falls back to the code when the name is unusable — empty, or whitespace
     * once trimmed. A button with no caption is not a thing a person can
     * choose, and inventing one from an id would put an internal number on a
     * screen. The code is what this flow has always shown, so it is the
     * fallback that needs no explanation.
     */
    public static function named(string $code, ?string $name): self
    {
        $label = trim((string) $name);
        if ($label === '') {
            // Still `named`: the Classification opted in, so this branch keeps
            // its button and the caption falls back to the one thing that is
            // always safe to draw. Demoting it to the typed list would make one
            // branch behave unlike its siblings for a reason nobody can see.
            return new self($code, $code, true);
        }

        if (mb_strlen($label) > self::LABEL_LIMIT) {
            // The ellipsis is one character of the budget, so the result is
            // never longer than the limit.
            $label = mb_substr($label, 0, self::LABEL_LIMIT - 1).'…';
        }

        return new self($code, $label, true);
    }

    /**
     * The same branch, its caption followed by its public code.
     *
     * For a branch whose caption another branch on the same screen shares —
     * two branches with one name, or two long names cut to one prefix. Two
     * identical buttons are not a choice anybody can make, and the code is
     * the one thing that always tells them apart and may always be shown. The
     * name is cut further rather than the code.
     */
    public function withCode(): self
    {
        if (! $this->named || $this->label === $this->code) {
            return $this;
        }

        $suffix = ' · '.$this->code;
        $room = self::LABEL_LIMIT - mb_strlen($suffix);
        $name = mb_strlen($this->label) > $room ? mb_substr($this->label, 0, $room - 1).'…' : $this->label;

        return new self($this->code, $name.$suffix, true);
    }
}
