<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The canonical project documentation exists, the two entry points lead to it,
 * and no Markdown link in the repository points at a file that is not there.
 *
 * The documentation was consolidated from about seventy files into
 * `docs/project/`. A guide nobody can reach, or a link into a deleted plan, is
 * how the old sprawl started: each one reads as authoritative to whoever finds
 * it. This checks structure only — whether the words are TRUE is the review's
 * job (CLAUDE.md § 6).
 */
final class ProjectDocumentationTest extends TestCase
{
    private const CANONICAL = [
        'docs/project/README.md',
        'docs/project/ARCHITECTURE.md',
        'docs/project/WORKFLOWS.md',
        'docs/project/OPERATIONS.md',
        'docs/project/DECISIONS.md',
    ];

    private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules', 'storage', 'public', 'bootstrap'];

    public function test_the_canonical_documents_exist(): void
    {
        foreach (self::CANONICAL as $path) {
            $this->assertFileExists($this->root().'/'.$path);
        }
    }

    public function test_the_root_readme_and_claude_md_lead_to_the_project_guide(): void
    {
        $this->assertStringContainsString('](docs/project/README.md)', $this->read('README.md'));
        $this->assertStringContainsString('docs/project/README.md', $this->read('CLAUDE.md'));
    }

    public function test_the_entry_points_lead_to_the_api_contracts(): void
    {
        // The endpoint contracts left the always-loaded rule for
        // docs/contracts/, which nothing loads on its own: a contract nobody
        // is sent to is a contract nobody reads before changing an endpoint.
        $this->assertStringContainsString('](docs/contracts/README.md)', $this->read('CLAUDE.md'));
        $this->assertStringContainsString('](../../docs/contracts/README.md)', $this->read('.claude/rules/api-contract.md'));
    }

    public function test_the_contract_map_leads_to_every_contract_document(): void
    {
        $documents = glob($this->root().'/docs/contracts/*.md') ?: [];
        // Guards the guard: an empty directory passes the loop below.
        $this->assertGreaterThan(1, count($documents));

        $unlisted = $this->unlisted(array_map('basename', $documents), $this->read('docs/contracts/README.md'));

        $this->assertSame([], $unlisted, "docs/contracts/README.md does not lead to:\n  ".implode("\n  ", $unlisted));
    }

    public function test_the_contract_map_check_reports_a_document_it_does_not_link(): void
    {
        // The control for the test above: named in prose is not linked.
        $this->assertSame(
            ['DASHBOARD.md'],
            $this->unlisted(['README.md', 'ERROR_CODES.md', 'DASHBOARD.md'], '[codes](ERROR_CODES.md), and DASHBOARD.md'),
        );
    }

    /**
     * @param  list<string>  $documents
     * @return list<string>
     */
    private function unlisted(array $documents, string $map): array
    {
        return array_values(array_filter(
            $documents,
            fn (string $name): bool => $name !== 'README.md' && ! str_contains($map, "]({$name})"),
        ));
    }

    public function test_every_relative_markdown_link_resolves(): void
    {
        $files = $this->markdownFiles();
        // Guards the guard: an empty walk passes every assertion below.
        $this->assertGreaterThanOrEqual(count(self::CANONICAL), count($files));

        $broken = [];
        foreach ($files as $file) {
            foreach ($this->brokenLinks($file, (string) file_get_contents($file)) as $target) {
                $broken[] = substr($file, strlen($this->root()) + 1).' -> '.$target;
            }
        }

        $this->assertSame([], $broken, "Markdown links to files that do not exist:\n  ".implode("\n  ", $broken));
    }

    public function test_the_link_check_reports_a_missing_target_and_ignores_the_rest(): void
    {
        // The control for the test above: a check that finds nothing must be
        // shown to find something.
        $markdown = <<<'MD'
            [kept](ARCHITECTURE.md) [gone](docs/handoff/START_HERE.md#top)
            [web](https://example.com) [anchor](#section) [mail](mailto:a@b.c)
            `[in code](missing-inline.md)`
            ```
            [in a fence](missing-fenced.md)
            ```
            MD;

        $this->assertSame(
            ['docs/handoff/START_HERE.md#top'],
            $this->brokenLinks($this->root().'/docs/project/README.md', $markdown),
        );
    }

    /** @return list<string> */
    private function brokenLinks(string $file, string $markdown): array
    {
        $text = (string) preg_replace('/```.*?```/s', '', $markdown);
        $text = (string) preg_replace('/`[^`\n]*`/', '', $text);
        preg_match_all('/\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $matches);

        $broken = [];
        foreach ($matches[1] as $target) {
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1 || str_starts_with($target, '#')) {
                continue;
            }
            $path = explode('#', $target, 2)[0];
            if ($path !== '' && ! file_exists(dirname($file).'/'.rawurldecode($path))) {
                $broken[] = $target;
            }
        }

        return $broken;
    }

    /** @return list<string> */
    private function markdownFiles(): array
    {
        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($this->root(), RecursiveDirectoryIterator::SKIP_DOTS),
            fn (SplFileInfo $entry): bool => ! ($entry->isDir() && in_array($entry->getFilename(), self::SKIPPED_DIRECTORIES, true)),
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($directories) as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && strtolower($entry->getExtension()) === 'md') {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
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
