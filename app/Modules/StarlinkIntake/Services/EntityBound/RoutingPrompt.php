<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

/**
 * What the bot should say next, and nothing it must not say.
 *
 * The routing state machine returns one of these instead of a string, so the
 * confidentiality rule is enforced by the type rather than by every caller
 * remembering it. A distribution place name still has nowhere to go on this
 * object, and neither does a Classification name outside the one question
 * below — that is still the point: a formatter is where a name slips back in —
 * somebody adds `$entity->name` to a message "just for clarity" and nothing
 * objects.
 *
 * ## The two exceptions, and their shape
 *
 * An **Entity** may be labelled, when its own Classification has set
 * `telegram_show_entity_names`. The label rides on `EntityChoice` next to the
 * code rather than replacing it, so the identifier and the caption are
 * different fields of different meaning and nothing can mistake one for the
 * other. `codes()` still answers the question everything downstream asks —
 * which codes may be typed — and no place and no unauthorised entity can be
 * named through any of it.
 *
 * A **Classification** may be labelled on the Classification question an
 * Operator of several is asked, when it is one of their own
 * (`ClassificationChooserNamePolicy`, owner 2026-10-21). That label rides on
 * `ClassificationChoice` beside the id the button carries, on that one kind of
 * prompt only; the message text of every prompt still names nothing.
 */
final readonly class RoutingPrompt
{
    /** The conversation is finished and a destination was resolved. */
    public const KIND_RESOLVED = 'resolved';

    /**
     * Ask which Classification, before which Entity — an Operator serving
     * several (owner, 2026-10-21). Answered only by a button: a Classification
     * has no code to type, and its caption is never read back
     * (`ClassificationChoice`).
     */
    public const KIND_ASK_CLASSIFICATION = 'ask_classification';

    /** Ask which Entity, by code — or, inside an Operator's Classification, by name. */
    public const KIND_ASK_ENTITY = 'ask_entity';

    /**
     * What a typed name found, on an Entity question that answers one — empty
     * on the ordinary question. Each is still the Entity question: the person
     * is at the same step, and only a tap or an exact code or unique exact name
     * chooses (`EntityNameSearch`).
     *
     * SAME_NAME: several branches have exactly that name; they are offered to
     * choose from. CANDIDATES: the text is part of some names; a short list to
     * choose from, never a choice. CANDIDATES_CAPPED: the same, cut to one
     * page. NOT_FOUND: nothing in the chosen Classification matched; the whole
     * question again. A branch outside the chosen Classification or outside the
     * person's authority is NOT_FOUND exactly like a name nobody has.
     */
    public const SEARCH_SAME_NAME = 'same_name';

    public const SEARCH_CANDIDATES = 'candidates';

    public const SEARCH_CANDIDATES_CAPPED = 'candidates_capped';

    public const SEARCH_NOT_FOUND = 'not_found';

    /** Ask which Place inside the chosen Entity, by code. */
    public const KIND_ASK_PLACE = 'ask_place';

    /**
     * Stop. Nothing to choose from, or the actor may not file at all.
     *
     * Carries a generic message. It never says *which* check failed: the
     * difference between "your assignment was revoked" and "that branch was
     * deactivated" is information about the estate.
     */
    public const KIND_DENIED = 'denied';

    /**
     * The conversation cannot be continued — expired, replayed, or the actor's
     * assignments changed underneath it.
     *
     * Separate from DENIED on the supervising engineer's ruling, and it is the
     * right split: the person did nothing wrong and the useful thing to tell
     * them is to start again. A refusal that reads as an accusation for what is
     * usually a timeout trains people to ignore refusals.
     */
    public const KIND_RESTART = 'restart';

    /**
     * Why a DENIED prompt is denied — for the caller, never for the operator.
     *
     * Two things are true at once and both matter. The **operator** must not be
     * able to tell a code that does not exist from one that belongs to somebody
     * else, so every bad code produces one message. The **caller** must be able
     * to tell a bad code from an empty estate, because those want different
     * words: "check the code, or cancel" is useless advice to somebody who was
     * never asked for one, and it sends them hunting for a mistake they did not
     * make.
     *
     * A short enum, not a sentence, and it never reaches Telegram. There used
     * to be a second empty-estate reason, an Entity with no Place; it went with
     * the rule that made a Place mandatory (owner, 2026-10-20) — such an Entity
     * now resolves to a destination of its own.
     */
    public const REASON_UNKNOWN_CODE = 'unknown_code';

    public const REASON_NO_ENTITIES = 'no_entities';

    /**
     * @param  list<string>  $codes  public codes only — never names, never ids
     * @param  list<EntityChoice>  $choices  the same Entities, with the caption
     *                                       each one is drawn with. Empty for
     *                                       every prompt that is not the Entity
     *                                       question, including the Place one.
     * @param  list<ClassificationChoice>  $classifications  the Classification
     *                                                       question's options;
     *                                                       empty everywhere else
     * @param  bool  $refused  the Classification question asked again because
     *                         the answer was not one of its options
     * @param  bool  $searchable  the Entity question also answers a typed branch
     *                            name — inside an Operator's chosen Classification,
     *                            where its branches are drawn by name
     * @param  string  $search  what a typed name found (`SEARCH_*`), or empty
     * @param  bool  $placeStillAsked  a refusal at the Place question, which
     *                                 stays open: its «بدون جهة فرعية» answer is
     *                                 still on offer and is drawn again
     */
    private function __construct(
        public string $kind,
        public string $message,
        public array $codes = [],
        public ?RequestDestination $destination = null,
        public string $reason = '',
        public array $choices = [],
        public array $classifications = [],
        public bool $refused = false,
        public bool $searchable = false,
        public string $search = '',
        public bool $placeStillAsked = false,
    ) {}

    /**
     * Ask which Classification, offering these.
     *
     * Not terminal, even when `$refused`: an answer that is not one of the
     * buttons — typed text, a forged id, a Classification no longer held —
     * selects nothing and puts the same question back, so nobody falls through
     * to a branch list that spans Classifications.
     *
     * @param  list<ClassificationChoice>  $classifications
     */
    public static function askClassification(array $classifications, bool $refused = false): self
    {
        return new self(
            self::KIND_ASK_CLASSIFICATION,
            'اختر التصنيف الذي تريد تقديم الطلب عنه.',
            classifications: $classifications,
            refused: $refused,
        );
    }

    /**
     * Ask which Entity, offering these choices.
     *
     * Takes `EntityChoice` rather than plain codes because the caller is the
     * only thing that knows whether each Entity's Classification has opted into
     * being named. `codes` is derived here rather than passed in, so the list a
     * person may type and the list they are shown cannot disagree.
     *
     * `$searchable` says the question also takes a typed name; it never
     * changes which branches are offered.
     *
     * @param  list<EntityChoice>  $choices
     */
    public static function askEntity(array $choices, bool $searchable = false): self
    {
        return self::entityQuestion($choices, $searchable, '');
    }

    /**
     * The Entity question again, showing what a typed name found.
     *
     * `$choices` is the matches for SAME_NAME and the CANDIDATES kinds, and the
     * whole question for NOT_FOUND.
     *
     * @param  list<EntityChoice>  $choices
     */
    public static function searched(array $choices, string $search): self
    {
        return self::entityQuestion($choices, true, $search);
    }

    /** @param list<EntityChoice> $choices */
    private static function entityQuestion(array $choices, bool $searchable, string $search): self
    {
        return new self(
            self::KIND_ASK_ENTITY,
            'اختر رمز الجهة التي تريد تقديم الطلب عنها.',
            array_values(array_map(static fn (EntityChoice $choice): string => $choice->code, $choices)),
            choices: $choices,
            searchable: $searchable,
            search: $search,
        );
    }

    /** Whether this prompt is a short list of search results rather than the whole question. */
    public function isSearchResult(): bool
    {
        return in_array($this->search, [self::SEARCH_SAME_NAME, self::SEARCH_CANDIDATES, self::SEARCH_CANDIDATES_CAPPED], true);
    }

    /**
     * The Entities drawn by name, in order.
     *
     * A prompt is not all one thing. Somebody whose branches span two
     * Classifications — a holder of submit-anywhere who is not asked the
     * Classification first — is offered both in one question, and only one of
     * them may have opted its branches into being named — so the split is per
     * choice, and the caller renders each half the way its own Classification
     * asked for.
     *
     * @return list<EntityChoice>
     */
    public function namedChoices(): array
    {
        return array_values(array_filter(
            $this->choices,
            static fn (EntityChoice $choice): bool => $choice->named,
        ));
    }

    /**
     * The codes of the Entities drawn the way this flow always drew them.
     *
     * These belong to Classifications that did not opt in. They are listed in
     * the message body and typed, which is the behaviour "off" has always
     * meant — not a button that happens to be captioned with a code.
     *
     * @return list<string>
     */
    public function unnamedCodes(): array
    {
        return array_values(array_map(
            static fn (EntityChoice $choice): string => $choice->code,
            array_filter(
                $this->choices,
                static fn (EntityChoice $choice): bool => ! $choice->named,
            ),
        ));
    }

    /** Whether any Entity in this prompt belongs to a Classification that opted in. */
    public function hasNamedChoices(): bool
    {
        return $this->namedChoices() !== [];
    }

    /** @param list<string> $codes */
    public static function askPlace(array $codes): self
    {
        return new self(self::KIND_ASK_PLACE, 'اختر رمز موقع الطلب.', $codes);
    }

    public static function resolved(RequestDestination $destination): self
    {
        return new self(self::KIND_RESOLVED, '', [], $destination);
    }

    public static function noEntities(): self
    {
        return new self(self::KIND_DENIED, 'لا توجد جهات متاحة لتقديم الطلب حالياً.', reason: self::REASON_NO_ENTITIES);
    }

    /**
     * The one answer for every bad code.
     *
     * Unknown, malformed, out of scope, not linked to the chosen Entity, or
     * linked through a relationship that has been switched off — all of them,
     * identically. Any difference is an existence oracle: somebody holding a
     * code they should not have would learn from the wording that it belongs to
     * somebody.
     */
    public static function unknownCode(): self
    {
        return new self(self::KIND_DENIED, 'الرمز غير متاح.', reason: self::REASON_UNKNOWN_CODE);
    }

    /**
     * The same answer, given at the Place question — which it leaves open.
     *
     * Worded exactly as `unknownCode()`, for the same reason: a Place code that
     * is nobody's, another Entity's or switched off must read alike. What
     * differs is only that the question it refused is still being asked, and
     * a Place is optional (owner, 2026-10-20): «بدون جهة فرعية» is still a
     * valid answer, so its button is drawn again with the refusal. Redrawn
     * without it, the button vanished while typing the phrase still worked.
     * The refusal never answers the question itself — no Place is chosen for
     * the person; they still tap or type «بدون جهة فرعية» deliberately.
     */
    public static function unknownPlaceCode(): self
    {
        return new self(self::KIND_DENIED, 'الرمز غير متاح.', reason: self::REASON_UNKNOWN_CODE, placeStillAsked: true);
    }

    public static function restart(): self
    {
        return new self(self::KIND_RESTART, 'انتهت جلسة الطلب أو تعذّر متابعتها. ابدأ طلباً جديداً.');
    }

    public function isTerminal(): bool
    {
        return in_array($this->kind, [self::KIND_RESOLVED, self::KIND_DENIED, self::KIND_RESTART], true);
    }
}
