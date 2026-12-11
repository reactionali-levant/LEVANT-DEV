<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use Illuminate\Database\Eloquent\Builder;
use Tests\TestCase;

/**
 * The ACC search's escaping contract, asserted on the SQL that is emitted.
 *
 * ## Why this test exists at all
 *
 * The functional test for this behaviour runs on SQLite and passed while the
 * emitted clause was `ESCAPE '\'` — which MySQL rejects at prepare time with a
 * 1064, because a lone backslash inside a MySQL string literal escapes the
 * closing quote. Production ran nothing but errors on any ACC search; CI was
 * green. That is a check that cannot fail, and the whole reason CLAUDE.md § 3
 * names the family.
 *
 * The obvious repair is the mirror image of the bug. `ESCAPE '\\'` is what
 * MySQL wants and SQLite refuses outright — "ESCAPE expression must be a single
 * character", because SQLite does not process backslash escapes in string
 * literals, so it receives two characters. Verified on both engines before the
 * fix was written; there is no SQL LITERAL that means one backslash to both.
 *
 * So the escape character is not a literal at all: it is BOUND, like every
 * other value in the query. A bound parameter has no string-literal grammar for
 * a driver to disagree about, which removes the cause rather than picking a
 * side.
 *
 * This test asserts the shape of what is sent. The engine-level proof that the
 * shape is accepted and behaves lives in
 * `tests/Feature/MySql/MySqlProviderBillingSearchTest`, which runs against the
 * engine production uses; the SQLite behaviour stays covered by
 * `ProviderBillingLedgerTest::test_a_wildcard_in_the_search_term_is_matched_literally`.
 */
final class ProviderBillingLikeEscapeTest extends TestCase
{
    /**
     * No string literal carries the escape character.
     *
     * The regex is deliberately broad — ANY `ESCAPE '…'` literal fails, not
     * just the two spellings already known to be wrong. A third spelling would
     * be a third driver argument, and there is no version of that which is
     * correct on both engines.
     */
    public function test_the_escape_character_is_bound_and_never_a_sql_literal(): void
    {
        $sql = $this->searchSql('100%');

        $this->assertStringContainsString('escape ?', mb_strtolower($sql));
        $this->assertDoesNotMatchRegularExpression(
            "/escape\s*'/i",
            $sql,
            'the escape character must be bound, not written as a SQL string literal: '
            ."MySQL and SQLite cannot agree on what `'\\'` means",
        );
    }

    /** Exactly one character, because both engines require exactly one. */
    public function test_the_bound_escape_character_is_a_single_backslash(): void
    {
        $bindings = $this->searchBindings('100%');

        $this->assertContains('\\', $bindings);
        foreach ($bindings as $binding) {
            if ($binding === '\\') {
                $this->assertSame(1, strlen($binding));
            }
        }
    }

    /**
     * The term is bound too, and reaches the engine escaped rather than quoted.
     *
     * `%` and `_` arrive prefixed with the escape character; the surrounding
     * wildcards are the contains-search and are the only unescaped ones.
     */
    public function test_the_search_term_is_bound_and_escaped(): void
    {
        $this->assertContains('%100\\%%', $this->searchBindings('100%'));
        $this->assertContains('%a\\_b%', $this->searchBindings('a_b'));

        // A literal backslash in the term is escaped with itself.
        $this->assertContains('%a\\\\b%', $this->searchBindings('a\\b'));
    }

    /** No search term means no LIKE at all — nothing to escape, nothing emitted. */
    public function test_an_empty_term_emits_no_like_clause(): void
    {
        $sql = mb_strtolower($this->searchSql(''));

        $this->assertStringNotContainsString('like', $sql);
        $this->assertStringNotContainsString('escape', $sql);
    }

    /**
     * The control.
     *
     * Every assertion above passes vacuously if `searchSql()` silently returns
     * something that is not the ACC search. This pins that the query really is
     * the one under test.
     */
    public function test_the_query_under_test_is_the_acc_search(): void
    {
        $sql = mb_strtolower($this->searchSql('100%'));

        $this->assertStringContainsString('provider_billing_entries', $sql);
        $this->assertStringContainsString('acc_snapshot like ?', $sql);
        $this->assertStringContainsString('billing_month', $sql);
    }

    private function searchSql(string $acc): string
    {
        return $this->query($acc)->toSql();
    }

    /** @return list<mixed> */
    private function searchBindings(string $acc): array
    {
        return array_values($this->query($acc)->getBindings());
    }

    /** @return Builder<ProviderBillingEntry> */
    private function query(string $acc): Builder
    {
        return app(ProviderBillingLedger::class)->query(['month' => '2026-09', 'acc' => $acc]);
    }
}
