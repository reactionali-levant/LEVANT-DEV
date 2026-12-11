<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The instructions loaded into every Claude Code session stay small enough to
 * be read.
 *
 * Claude Code loads CLAUDE.md and every file under `.claude/rules/` at the
 * start of a session and warns once its instructions pass 150,000 characters.
 * They reached about 200,000: `.claude/rules/api-contract.md` alone had grown
 * to 145,000, an encyclopedia of every endpoint. The endpoint contracts moved
 * to `docs/contracts/`, which nothing loads on its own, and this keeps the set
 * from growing back.
 *
 * Every rule is counted, whatever its frontmatter says. These rules carry a
 * `globs:` key, and it does not scope them: the warning that motivated this
 * test counted all nine instruction files at startup — the eight here and the
 * owner's own `~/.claude/CLAUDE.md`. A rule scoped with Claude Code's `paths:`
 * key would load as soon as a matching file is read, which in this repository
 * is nearly every task, so it is counted too rather than trusted to stay out.
 *
 * Characters, not bytes: Arabic takes two bytes a character in UTF-8, and the
 * limit counts characters. They are counted as UTF-16 code units, the length
 * Claude Code measures — one per Unicode character, except that an emoji is
 * two.
 */
final class InstructionBudgetTest extends TestCase
{
    /**
     * Two thirds of Claude Code's 150,000. The rest is for what loads beside
     * these files and is not in the repository: the owner's own instructions
     * and every skill's description.
     */
    private const TOTAL_BUDGET = 100_000;

    /** A single file past this is an encyclopedia; its detail belongs in docs/. */
    private const FILE_BUDGET = 40_000;

    public function test_the_always_loaded_instructions_fit_the_total_budget(): void
    {
        $sizes = $this->sizes();

        $this->assertLessThanOrEqual(
            self::TOTAL_BUDGET,
            array_sum($sizes),
            $this->report($sizes, 'together they are over '.number_format(self::TOTAL_BUDGET).' characters'),
        );
    }

    public function test_no_always_loaded_instruction_file_is_over_its_budget(): void
    {
        $sizes = $this->sizes();
        $over = array_keys(array_filter($sizes, fn (int $size): bool => $size > self::FILE_BUDGET));

        $this->assertSame(
            [],
            $over,
            $this->report($sizes, implode(', ', $over).' over '.number_format(self::FILE_BUDGET).' characters'),
        );
    }

    public function test_no_always_loaded_instruction_file_imports_another(): void
    {
        // An `@path` import loads that file into every session as well, past
        // the count above — from the repository, the home directory or
        // anywhere else on the machine. Its target is neither resolved nor
        // counted: these files import nothing at all, and reference material
        // is linked instead.
        $imports = [];
        foreach (array_keys($this->sizes()) as $file) {
            foreach ($this->imports($this->read($file)) as $target) {
                $imports[] = "{$file} -> @{$target}";
            }
        }

        $this->assertSame([], $imports, "Always-loaded instructions import other files:\n  ".implode("\n  ", $imports));
    }

    public function test_the_count_sees_every_rule_and_counts_characters(): void
    {
        // Guards the guards: a walk that finds nothing, or a count in bytes,
        // passes or fails the budget for the wrong reason.
        $sizes = $this->sizes();
        $this->assertArrayHasKey('CLAUDE.md', $sizes);
        $this->assertArrayHasKey('.claude/rules/api-contract.md', $sizes);
        foreach (glob($this->root().'/.claude/rules/*.md') ?: [] as $rule) {
            $this->assertArrayHasKey('.claude/rules/'.basename($rule), $sizes);
        }

        $this->assertSame(3, $this->characters('عام'));
        $this->assertSame(2, $this->characters('📨'));
    }

    public function test_the_import_check_reports_every_import_form_and_ignores_the_rest(): void
    {
        // The control for the import check. Only the first target is in the
        // repository; each is reported whether or not it exists.
        $markdown = <<<'MD'
            Read @docs/contracts/README.md before changing an endpoint.
            From home @~/.claude/large.md and from the root @/tmp/large.md
            With an escaped space @Design\ Docs/large.md and in parentheses (@docs/in-parentheses.md)
            Straight after code that `wraps
            onto a line`@docs/after-code.md unlike a path named in code `@docs/contracts/README.md`
            - in a list item, even inside code: `see @docs/in-list-code.md`
            Not imports: ahmadsyria1@shamstar.site, owner@example.com, the root alone @/
            ```
            @docs/project/DECISIONS.md
            ```
            ~~~
            @docs/project/OPERATIONS.md
            ~~~
            MD;

        $this->assertSame(
            [
                'docs/contracts/README.md',
                '~/.claude/large.md',
                '/tmp/large.md',
                'Design\ Docs/large.md',
                'docs/in-parentheses.md)',
                'docs/after-code.md',
                'docs/in-list-code.md',
            ],
            $this->imports($markdown),
        );
    }

    public function test_the_import_check_refuses_text_it_cannot_read(): void
    {
        // A pattern that fails finds nothing, which would read as no imports.
        $this->expectException(RuntimeException::class);

        $this->imports("\xC3 @docs/contracts/README.md");
    }

    /** @return array<string, int> characters per always-loaded file, keyed by repository path */
    private function sizes(): array
    {
        $files = ['CLAUDE.md'];
        if (is_file($this->root().'/.claude/CLAUDE.md')) {
            $files[] = '.claude/CLAUDE.md';
        }

        $rules = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root().'/.claude/rules', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($walk as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && strtolower($entry->getExtension()) === 'md') {
                $rules[] = substr($entry->getPathname(), strlen($this->root()) + 1);
            }
        }
        sort($rules);

        $sizes = [];
        foreach ([...$files, ...$rules] as $file) {
            $sizes[$file] = $this->characters($this->read($file));
        }

        return $sizes;
    }

    private function characters(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Every `@path` in the markdown that Claude Code would read as an import,
     * as written, whether or not the file exists on this machine.
     *
     * Claude Code (as of 2.1.296) reads a path after `@` — relative, under
     * `~/`, or absolute — up to the next space that is not escaped (`\ `),
     * where the `@` begins a run of markdown text: after whitespace, or
     * straight after markup such as `**` or a code span. Rather than find
     * those runs, this counts every `@` that does not follow a letter or a
     * digit. An email address stays out; `(@x.md)` is reported although
     * Claude Code would not load it.
     *
     * Fenced code blocks are dropped, as Claude Code skips them. Inline code
     * is not: Claude Code reads a list item's raw text, code included, so
     * `` `see @x.md` `` in a list item is an import. A span loses only an `@`
     * that opens it — `` `@x.md` ``, the way these files name a path without
     * importing it — and becomes spaces at its ends, since text straight
     * after a span starts a new run. A span may wrap onto the next line, as
     * in markdown, but not past a blank one.
     *
     * @return list<string>
     */
    private function imports(string $markdown): array
    {
        $fail = fn (): never => throw new RuntimeException('Cannot scan for imports: '.preg_last_error_msg());

        $text = preg_replace('/^ {0,3}(`{3,}|~{3,})[^`\n]*\n.*?^ {0,3}\1[`~]*[ \t]*$/ms', "\n", $markdown) ?? $fail();
        $text = preg_replace('/(?<![`\\\\])(`+)(?!`)@?((?:(?!\n[ \t]*\n).)+?)(?<!`)\1(?!`)/s', ' $2 ', $text) ?? $fail();
        if (preg_match_all('/(?<![\p{L}\p{N}])@((?:~\/|\/(?=\S)|[A-Za-z0-9._-])(?:[^\s\\\\]|\\\\ )*)/u', $text, $matches) === false) {
            $fail();
        }

        return $matches[1];
    }

    /** @param array<string, int> $sizes */
    private function report(array $sizes, string $problem): string
    {
        arsort($sizes);
        $lines = array_map(
            fn (string $file, int $size): string => sprintf('%9s  %s', number_format($size), $file),
            array_keys($sizes),
            $sizes,
        );

        return "The instructions Claude Code loads into every session have grown: {$problem}.\n"
            .implode("\n", $lines)."\n"
            .sprintf('%9s  total (budget %s; one file at most %s)', number_format(array_sum($sizes)), number_format(self::TOTAL_BUDGET), number_format(self::FILE_BUDGET))."\n"
            .'Move the detail into docs/ — an endpoint contract into docs/contracts/, how the system works into docs/project/ — and link it from the rule.';
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->root().'/'.$path);
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
