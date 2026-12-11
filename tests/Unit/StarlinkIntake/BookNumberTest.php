<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * «رقم الكتاب»: three states, and a value that stays the text it was typed as.
 */
final class BookNumberTest extends TestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function references(): array
    {
        return [
            'slash, letter, dash' => ['0012/A-26', '0012/A-26'],
            'leading zeros' => ['00017', '00017'],
            'Arabic letter' => ['A/204-ب', 'A/204-ب'],
            'Arabic digits and letters' => ['٠٠١٢/أ-٢٦', '٠٠١٢/أ-٢٦'],
            'dots and spaces' => ['ب.م 12.3', 'ب.م 12.3'],
            'edges trimmed, inside kept' => ["  \u{200F}12 / 7\u{00A0} ", '12 / 7'],
            // Reference punctuation may come first; only substance is required.
            'starts with a hash' => ['#00127', '#00127'],
            'starts with a slash' => ['/204', '/204'],
            'starts with a parenthesis' => ['(12)-ب', '(12)-ب'],
            'BOM at the edges' => ["\u{FEFF}00017\u{200E}", '00017'],
        ];
    }

    #[DataProvider('references')]
    public function test_a_reference_is_kept_as_the_text_it_is(string $typed, string $stored): void
    {
        $book = BookNumber::provided($typed);

        $this->assertSame(BookNumber::PROVIDED, $book->status);
        $this->assertSame($stored, $book->value);
        $this->assertSame($stored, $book->display());
    }

    /** @return array<string,array{0:string}> */
    public static function refusals(): array
    {
        return [
            'empty' => [''],
            'spaces only' => ["   \u{200F}"],
            'too long' => [str_repeat('7', BookNumber::MAX_LENGTH + 1)],
            'a line break' => ["12\n34"],
            'a control character' => ["12\x0734"],
            'an equals sign is not reference punctuation' => ['=1+1'],
            'punctuation only' => ['/-#.'],
            'a tab inside' => ["12\t34"],
            'an emoji' => ['12😀'],
            'markup' => ['12<b>'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_what_is_not_a_reference_is_refused(string $typed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(BookNumber::ERR_INVALID);

        BookNumber::provided($typed);
    }

    public function test_the_longest_reference_the_column_holds_is_kept(): void
    {
        $this->assertSame(BookNumber::MAX_LENGTH, mb_strlen((string) BookNumber::provided(str_repeat('ب', BookNumber::MAX_LENGTH))->value));
    }

    public function test_the_no_letter_answer_is_its_own_state(): void
    {
        foreach ([BookNumber::NONE_LABEL, ' '.BookNumber::NONE_LABEL." \u{200F}"] as $typed) {
            $book = BookNumber::fromAnswer($typed);

            $this->assertSame(BookNumber::NONE, $book->status);
            $this->assertNull($book->value);
            $this->assertSame(BookNumber::NONE_LABEL, $book->display());
        }
        // The control: anything else is a reference.
        $this->assertSame(BookNumber::PROVIDED, BookNumber::fromAnswer('0012/A-26')->status);
    }

    public function test_not_asked_says_nothing(): void
    {
        $book = BookNumber::notAsked();

        $this->assertSame(['book_number_status' => 'not_asked', 'book_number' => null], $book->columns());
        $this->assertNull($book->display());
    }

    public function test_a_page_reads_the_words_and_nothing_where_nobody_was_asked(): void
    {
        $this->assertNull(BookNumber::notAsked()->projection());
        $this->assertSame(['status' => 'none', 'value' => null, 'display' => BookNumber::NONE_LABEL], BookNumber::none()->projection());
        $this->assertSame(['status' => 'provided', 'value' => '#00127', 'display' => '#00127'], BookNumber::provided('#00127')->projection());
    }

    public function test_only_a_new_activation_carries_one(): void
    {
        $columns = ['book_number_status' => BookNumber::PROVIDED, 'book_number' => '00017'];

        $activation = new IntakeSubmission(['command' => 'new_activation'] + $columns);
        $this->assertSame('00017', BookNumber::of($activation)->value);

        foreach (['fault', 'device_stop', 'plan_change'] as $command) {
            $this->assertSame(BookNumber::NOT_ASKED, BookNumber::of(new IntakeSubmission(['command' => $command] + $columns))->status, $command);
        }
    }

    public function test_stored_columns_come_back_only_when_they_keep_the_invariant(): void
    {
        $this->assertSame(BookNumber::NOT_ASKED, BookNumber::fromStored(null, null)->status, 'a row from before the column');
        $this->assertSame(BookNumber::NONE, BookNumber::fromStored('none', null)->status);
        $this->assertSame('00017', BookNumber::fromStored('provided', '00017')->value);

        foreach ([['not_asked', '12'], ['none', '12'], ['provided', ''], ['provided', null], ['maybe', null]] as [$status, $value]) {
            try {
                BookNumber::fromStored($status, $value);
                $this->fail("{$status} / ".var_export($value, true).' was accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(BookNumber::ERR_INVALID, $e->getMessage());
            }
        }
    }
}
