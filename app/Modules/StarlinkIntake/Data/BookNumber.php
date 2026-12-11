<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\NewActivationCommand;
use InvalidArgumentException;

/**
 * «رقم الكتاب» on a New Activation, as one of three states.
 *
 *     not_asked  nobody asked: the Classification does not ask it, the request
 *                type has none, or the request predates it
 *     none       asked, and the requester chose «لا يوجد كتاب»
 *     provided   asked, and answered with a reference
 *
 * A single nullable string could not tell "nobody asked" from "there is no
 * letter", so the state is explicit and the value exists only when provided.
 * The columns hold the same invariant as CHECK constraints on MySQL.
 *
 * ## The value is TEXT
 *
 * A reference like `00017`, `0012/A-26` or `A/204-ب` is not a number: it is
 * kept exactly as typed — leading zeros, Arabic or Latin letters, Arabic or
 * ASCII digits, and the punctuation a letter's reference carries, which may
 * come first (`#00127`) — and only the invisible edges a phone's copy-paste
 * drags along are trimmed. It must hold at least one letter or digit: a value
 * of punctuation alone references nothing.
 *
 * Safety for wherever it is shown is that surface's job, not this one's: a
 * spreadsheet neutralises a leading `=` when it writes the cell, and Telegram
 * and the SPA render text, never markup. The stored value is never rewritten
 * to suit one of them.
 */
final readonly class BookNumber
{
    public const NOT_ASKED = 'not_asked';

    public const NONE = 'none';

    public const PROVIDED = 'provided';

    /** @var list<string> */
    public const STATUSES = [self::NOT_ASKED, self::NONE, self::PROVIDED];

    /** What the requester taps, or types, for "there is no letter". */
    public const NONE_LABEL = 'لا يوجد كتاب';

    /** The column's width. A reference longer than this is not a reference. */
    public const MAX_LENGTH = 64;

    public const ERR_INVALID = 'invalid_book_number';

    /** Whitespace plus the no-break space, directional marks and BOM a paste carries. */
    private const SURROUNDING = '/^[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+$/u';

    /**
     * Letters and digits of any script, spaces, and reference punctuation:
     * `- / . _ ( ) # : , +`, the Arabic comma and the two long dashes. Nothing
     * else — no line break, no control character, no markup.
     */
    private const SHAPE = '/^[\p{L}\p{M}\p{N} \-\/._()#:,+\x{060C}\x{2013}\x{2014}]+$/u';

    /** At least one letter or digit, anywhere. */
    private const SUBSTANCE = '/[\p{L}\p{N}]/u';

    private function __construct(
        public string $status,
        public ?string $value,
    ) {}

    public static function notAsked(): self
    {
        return new self(self::NOT_ASKED, null);
    }

    public static function none(): self
    {
        return new self(self::NONE, null);
    }

    /** @throws InvalidArgumentException ERR_INVALID */
    public static function provided(string $raw): self
    {
        $value = (string) preg_replace(self::SURROUNDING, '', $raw);

        if ($value === ''
            || mb_strlen($value) > self::MAX_LENGTH
            || preg_match(self::SHAPE, $value) !== 1
            || preg_match(self::SUBSTANCE, $value) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        return new self(self::PROVIDED, $value);
    }

    /**
     * The answer to the wizard's question: the «لا يوجد كتاب» button or its
     * words typed, or a reference.
     *
     * @throws InvalidArgumentException ERR_INVALID
     */
    public static function fromAnswer(string $raw): self
    {
        $trimmed = (string) preg_replace(self::SURROUNDING, '', $raw);

        return $trimmed === self::NONE_LABEL ? self::none() : self::provided($raw);
    }

    /**
     * Back from stored columns or collected answers, held to the invariant.
     * Nothing stored at all is `not_asked` — every row from before the column.
     *
     * @throws InvalidArgumentException ERR_INVALID
     */
    public static function fromStored(?string $status, ?string $value): self
    {
        return match ($status ?? self::NOT_ASKED) {
            self::NOT_ASKED => $value === null ? self::notAsked() : throw new InvalidArgumentException(self::ERR_INVALID),
            self::NONE => $value === null ? self::none() : throw new InvalidArgumentException(self::ERR_INVALID),
            self::PROVIDED => self::provided((string) $value),
            default => throw new InvalidArgumentException(self::ERR_INVALID),
        };
    }

    /**
     * What a request carries, read from the request itself.
     *
     * `intake_submissions` is the one place this lives. An activation job, a
     * Telegram card and every page read it from the submission — never from
     * the account, which knows nothing of it, and never from a copy.
     *
     * Only a New Activation is asked. A request an Operator converted to
     * another type keeps its columns but shows nothing: the type it is now
     * has no such question, and a line under it would describe a request it
     * no longer is.
     *
     * @throws InvalidArgumentException ERR_INVALID on a row that breaks the
     *                                  invariant (MySQL's CHECKs refuse one)
     */
    public static function of(IntakeSubmission $submission): self
    {
        if ($submission->command !== NewActivationCommand::KEY) {
            return self::notAsked();
        }

        return self::fromStored($submission->book_number_status, $submission->book_number);
    }

    /** @return array{book_number_status:string,book_number:?string} */
    public function columns(): array
    {
        return ['book_number_status' => $this->status, 'book_number' => $this->value];
    }

    /** What a person reads, or null when nobody was asked. */
    public function display(): ?string
    {
        return match ($this->status) {
            self::PROVIDED => $this->value,
            self::NONE => self::NONE_LABEL,
            default => null,
        };
    }

    /**
     * For a page: null when nobody was asked — the page then draws no line at
     * all, never a dash that would read as an unanswered question — and
     * otherwise the state, the value and the words to show. The page prints
     * `display`; it does not decide what a state reads as.
     *
     * @return array{status:string,value:?string,display:string}|null
     */
    public function projection(): ?array
    {
        $display = $this->display();

        return $display === null ? null : ['status' => $this->status, 'value' => $this->value, 'display' => $display];
    }
}
