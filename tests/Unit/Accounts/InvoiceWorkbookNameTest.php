<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\InvoiceWorkbookName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A classification name becoming a filename inside a ZIP somebody extracts.
 *
 * Operator-authored master data reaching the filesystem is the reason this has
 * its own tests. Three things must hold, and the third is the one that loses a
 * branch's money rather than merely looking untidy:
 *
 *  - traversal cannot escape the archive;
 *  - characters the filesystem or ZIP mishandles are gone;
 *  - two names that normalise alike NEVER overwrite each other.
 *
 * The Arabic is preserved deliberately. These files are opened by people who
 * read Arabic, and a transliterated `tasnif-abu-muhammad.xlsx` would be
 * unusable to exactly the audience the feature is for.
 */
final class InvoiceWorkbookNameTest extends TestCase
{
    // ---- the name survives ---------------------------------------------------

    public function test_an_ordinary_arabic_name_is_kept_as_it_is(): void
    {
        $this->assertSame('الشمال', InvoiceWorkbookName::of('الشمال')->value);
    }

    public function test_spaces_become_single_underscores(): void
    {
        // Readable in a shell and in a URL, and stable: a double space typed by
        // one operator must not produce a different file from a single one.
        $this->assertSame('جهة_الشمال_الكبرى', InvoiceWorkbookName::of('جهة  الشمال  الكبرى')->value);
    }

    // ---- traversal and hostile input -----------------------------------------

    /**
     * The security case: a name must not be able to name a path.
     *
     * @param  string  $name  what an operator could type into master data
     */
    #[DataProvider('hostileNames')]
    public function test_a_name_can_never_escape_the_archive(string $name): void
    {
        $value = InvoiceWorkbookName::of($name, 7)->value;

        $this->assertStringNotContainsString('/', $value);
        $this->assertStringNotContainsString('\\', $value);
        $this->assertStringNotContainsString('..', $value);
        $this->assertNotSame('', $value, 'a hostile name produced an empty filename');
        // Nothing that would make the extracted path differ from the listed one.
        $this->assertSame($value, rtrim($value, '. '));
    }

    /** @return array<string,array{0:string}> */
    public static function hostileNames(): array
    {
        return [
            'parent traversal' => ['../../etc/passwd'],
            'windows traversal' => ['..\\..\\windows\\system32'],
            'absolute path' => ['/etc/shadow'],
            'bare dots' => ['..'],
            'drive letter' => ['C:\\Users'],
            'null byte' => ["bad\x00name"],
            'newline' => ["one\ntwo"],
            'wildcards' => ['a*b?c"d<e>f|g'],
            'trailing dot' => ['branch.'],
            'trailing space' => ['branch '],
            'only punctuation' => ['...'],
            'empty' => [''],
        ];
    }

    public function test_a_windows_reserved_name_is_made_safe(): void
    {
        // CON.xlsx is not a file on Windows whatever you do to the extension.
        $this->assertSame('CON_', InvoiceWorkbookName::of('CON')->value);
        // The CHECK is case-insensitive; the operator's own casing is kept.
        // Uppercasing somebody's branch name to make it safe would be a second,
        // unrelated change to their data.
        $this->assertSame('prn_', InvoiceWorkbookName::of('prn')->value);
    }

    public function test_a_name_that_normalises_to_nothing_falls_back_to_its_id(): void
    {
        /*
         * It would be easier to drop the file. That is precisely wrong: the
         * rows are real money, and a classification whose name is punctuation
         * still has to appear somewhere a person can trace.
         */
        $this->assertSame('تصنيف-42', InvoiceWorkbookName::of('...', 42)->value);
        $this->assertSame('تصنيف-42', InvoiceWorkbookName::of('   ', 42)->value);
    }

    public function test_a_very_long_name_is_bounded(): void
    {
        // One Arabic letter is two bytes, so an unbounded name plus a suffix and
        // `.xlsx` can cross the 255-byte path component limit.
        $value = InvoiceWorkbookName::of(str_repeat('م', 300))->value;

        $this->assertLessThanOrEqual(80, mb_strlen($value));
        $this->assertNotSame('', $value);
    }

    // ---- collisions ----------------------------------------------------------

    /**
     * The case that silently loses a branch's invoice.
     *
     * Two classifications named `الشمال` and `الشمال/` normalise alike. Writing
     * both to one filename leaves the ZIP with the right number of files and one
     * branch's money missing, and nothing in the process says so.
     */
    public function test_two_names_that_normalise_alike_get_distinct_files(): void
    {
        $names = InvoiceWorkbookName::forClassifications([
            1 => 'الشمال',
            2 => 'الشمال/',
            3 => 'الجنوب',
        ]);

        $this->assertCount(3, array_unique($names), 'two classifications shared one filename');
        $this->assertSame('الشمال-1', $names[1]);
        $this->assertSame('الشمال-2', $names[2]);
    }

    public function test_a_name_with_no_collision_keeps_a_clean_filename(): void
    {
        /*
         * The control. Suffixing every file would also satisfy the assertion
         * above while making the ordinary case — which is every file — unreadable
         * to the person opening the ZIP.
         */
        $names = InvoiceWorkbookName::forClassifications([1 => 'الشمال', 2 => 'الجنوب']);

        $this->assertSame('الشمال', $names[1]);
        $this->assertSame('الجنوب', $names[2]);
    }

    public function test_the_collision_suffix_is_deterministic(): void
    {
        // Same input, same output, whatever order the map arrives in: the ZIP
        // for a regenerated revision must not shuffle its filenames.
        $first = InvoiceWorkbookName::forClassifications([1 => 'الشمال', 2 => 'الشمال']);
        $second = InvoiceWorkbookName::forClassifications([2 => 'الشمال', 1 => 'الشمال']);

        $this->assertSame($first[1], $second[1]);
        $this->assertSame($first[2], $second[2]);
    }

    public function test_the_unclassified_bucket_is_reserved(): void
    {
        $this->assertSame('غير_مصنف', InvoiceWorkbookName::unclassified()->value);
        $this->assertSame('غير_مصنف', InvoiceWorkbookName::UNCLASSIFIED);
    }

    public function test_the_free_bucket_is_reserved(): void
    {
        // One file for every free row in the period, whatever its
        // classification — never one free file per branch.
        $this->assertSame('مجاني', InvoiceWorkbookName::free()->value);
        $this->assertSame('مجاني', InvoiceWorkbookName::FREE);
    }

    /**
     * A classification may not take a bucket's filename.
     *
     * The same failure `forClassifications()` already resolves between two
     * classifications, arriving from the other direction: `مجاني.xlsx` and
     * `غير_مصنف.xlsx` are this archive's own files, so a branch that normalises
     * onto one of them would be written into it. That is a whole classification's
     * invoice silently merged into the free list — with the file count still
     * looking correct, which is what makes it the expensive kind of bug.
     *
     * A bucket name is simply a name that was taken first, so it counts as
     * taken.
     *
     * @return array<string,array{0:string}>
     */
    public static function reservedNames(): array
    {
        return [
            'the free bucket' => ['مجاني'],
            'the unclassified bucket' => ['غير مصنف'],
        ];
    }

    #[DataProvider('reservedNames')]
    public function test_a_classification_named_after_a_bucket_is_pushed_off_it(string $name): void
    {
        $names = InvoiceWorkbookName::forClassifications([7 => $name]);

        $this->assertNotSame(InvoiceWorkbookName::FREE, $names[7]);
        $this->assertNotSame(InvoiceWorkbookName::UNCLASSIFIED, $names[7]);
        // The id suffix is how every other collision is resolved here, so the
        // file is still traceable to its classification.
        $this->assertStringEndsWith('-7', $names[7]);
    }

    public function test_a_classification_merely_resembling_a_bucket_keeps_its_clean_name(): void
    {
        /*
         * The control. A rule written as "contains مجاني" or "starts with" would
         * satisfy the test above and would suffix real branches for no reason —
         * the ordinary case is every file, and it must stay readable.
         */
        $names = InvoiceWorkbookName::forClassifications([
            1 => 'مجاني جزئي',
            2 => 'غير مصنف سابقاً',
            3 => 'الشمال',
        ]);

        $this->assertSame('مجاني_جزئي', $names[1]);
        $this->assertSame('غير_مصنف_سابقاً', $names[2]);
        $this->assertSame('الشمال', $names[3]);
    }
}
