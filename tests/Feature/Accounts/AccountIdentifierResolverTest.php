<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountIdentifierResolution;
use App\Modules\Accounts\Services\AccountIdentifierResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Exact, scope-before-match resolution of a user-supplied device identifier.
 *
 * The resolver generalises the lookup bot's five-column exact match
 * (`AccountSearchService::EXACT_COLUMNS`) into one shared authority. Three
 * properties carry the security weight:
 *
 * - **The caller's base query is the scope.** Rows outside it participate in
 *   neither matching nor ambiguity — an in-scope identifier cannot be turned
 *   into a refusal by a foreign row that happens to share its spelling.
 * - **Exact matching only.** No substring, no fuzz, no guessing: a substring
 *   search over identifiers is an enumeration oracle.
 * - **Cross-column ambiguity fails closed.** Per-column duplicates are
 *   impossible (unique indexes), but one string can equal account A's
 *   `acc_number` and account B's `account_number`; that resolves nothing.
 */
final class AccountIdentifierResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): AccountIdentifierResolver
    {
        return $this->app->make(AccountIdentifierResolver::class);
    }

    /** @return array{0:int,1:int} two entity ids under one classification */
    private function twoEntities(): array
    {
        $classification = Classification::create(['name' => 'شركة الاختبار']);
        $ids = [];
        foreach (['فرع أ', 'فرع ب'] as $name) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();
            $ids[] = (int) $entity->id;
        }

        return [$ids[0], $ids[1]];
    }

    private function account(array $attributes): StarlinkAccount
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $attributes['account_number'], 'type' => 'legacy']);
        unset($attributes['account_number']);
        $account->forceFill($attributes + ['is_active' => true])->save();

        return $account->fresh();
    }

    // ---- one column at a time (T1–T5) ---------------------------------------

    public function test_resolves_by_account_number_standard_and_mini(): void
    {
        $standard = $this->account(['account_number' => '1300']);
        $mini = $this->account(['account_number' => 'M1514']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), '1300');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($standard->is($result->account));
        $this->assertSame('account_number', $result->matchedBy);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), 'm1514');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($mini->is($result->account));
        $this->assertSame('account_number', $result->matchedBy);
    }

    public function test_leading_zeros_are_identity(): void
    {
        $padded = $this->account(['account_number' => '000123']);
        $this->account(['account_number' => '123']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), '000123');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($padded->is($result->account));
    }

    public function test_resolves_by_serial_including_lowercase_and_bidi_paste(): void
    {
        $account = $this->account(['account_number' => '2000', 'serial_number' => 'M1HT00012345']);

        foreach (['M1HT00012345', 'm1ht00012345', "\u{200F} M1HT00012345 \u{200E}"] as $paste) {
            $result = $this->resolver()->resolve(StarlinkAccount::query(), $paste);
            $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome, "paste {$paste} did not match");
            $this->assertTrue($account->is($result->account));
            $this->assertSame('serial_number', $result->matchedBy);
        }
    }

    public function test_a_historic_serial_outside_the_grammar_still_matches_exactly(): void
    {
        // Rows predating the serial grammar exist; lookups have no shape veto.
        $account = $this->account(['account_number' => '2001', 'serial_number' => 'OLDSERIAL9']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), 'oldserial9');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($account->is($result->account));
        $this->assertSame('serial_number', $result->matchedBy);
    }

    public function test_resolves_by_ut_with_and_without_prefix(): void
    {
        $account = $this->account(['account_number' => '2002', 'ut_number' => 'ut1a2b3c4d-1a2b3c4d-1a2b3c4d']);

        foreach (['ut1a2b3c4d-1a2b3c4d-1a2b3c4d', 'UT1A2B3C4D-1A2B3C4D-1A2B3C4D', '1a2b3c4d-1a2b3c4d-1a2b3c4d'] as $paste) {
            $result = $this->resolver()->resolve(StarlinkAccount::query(), $paste);
            $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome, "paste {$paste} did not match");
            $this->assertTrue($account->is($result->account));
            $this->assertSame('ut_number', $result->matchedBy);
        }
    }

    public function test_a_bare_stored_ut_is_found_by_either_spelling(): void
    {
        // The same equivalence `DeviceIdentityResolver` uses (`UserTerminalId`):
        // a row written without the prefix is the same terminal, not a miss.
        $account = $this->account(['account_number' => '2012', 'ut_number' => '1a2b3c4d-1a2b3c4d-1a2b3c4e']);

        foreach (['ut1a2b3c4d-1a2b3c4d-1a2b3c4e', '1A2B3C4D-1A2B3C4D-1A2B3C4E'] as $paste) {
            $result = $this->resolver()->resolve(StarlinkAccount::query(), $paste);
            $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome, "paste {$paste} did not match");
            $this->assertTrue($account->is($result->account));
            $this->assertSame('ut_number', $result->matchedBy);
        }
    }

    public function test_resolves_by_kit_and_acc_exactly_case_insensitively(): void
    {
        $byKit = $this->account(['account_number' => '2003', 'kit_number' => 'KIT-XYZ_99']);
        $byAcc = $this->account(['account_number' => '2004', 'acc_number' => 'ACC123456789']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), 'kit-xyz_99');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($byKit->is($result->account));
        $this->assertSame('kit_number', $result->matchedBy);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), 'acc123456789');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($byAcc->is($result->account));
        $this->assertSame('acc_number', $result->matchedBy);
    }

    // ---- normalisation (T6) --------------------------------------------------

    public function test_invisible_characters_are_stripped_and_garbage_is_refused(): void
    {
        $account = $this->account(['account_number' => '1300']);

        // NBSP + zero-width + bidi marks around a paste from a phone.
        $result = $this->resolver()->resolve(StarlinkAccount::query(), "\u{00A0}\u{200B}1300\u{200F}\u{FEFF}");
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($account->is($result->account));

        // Internal whitespace is not an identifier.
        $this->assertSame(
            AccountIdentifierResolution::NOT_MATCHED,
            $this->resolver()->resolve(StarlinkAccount::query(), '13 00')->outcome,
        );
        // Absurd length is refused before any query.
        $this->assertSame(
            AccountIdentifierResolution::NOT_MATCHED,
            $this->resolver()->resolve(StarlinkAccount::query(), str_repeat('9', 65))->outcome,
        );
        $this->assertSame(
            AccountIdentifierResolution::NOT_MATCHED,
            $this->resolver()->resolve(StarlinkAccount::query(), '   ')->outcome,
        );
    }

    // ---- unknown / scope (T7–T8) ---------------------------------------------

    public function test_an_unknown_identifier_is_not_matched(): void
    {
        $this->account(['account_number' => '1300']);

        $this->assertSame(
            AccountIdentifierResolution::NOT_MATCHED,
            $this->resolver()->resolve(StarlinkAccount::query(), '999999')->outcome,
        );
    }

    public function test_rows_outside_the_base_query_do_not_match(): void
    {
        [$mine, $foreign] = $this->twoEntities();
        $inScope = $this->account(['account_number' => '3000', 'serial_number' => '4PBA00000001', 'entity_id' => $mine]);
        $this->account(['account_number' => '3001', 'serial_number' => '4PBA00000002', 'entity_id' => $foreign]);

        $base = fn () => StarlinkAccount::query()->where('entity_id', $mine);

        // The foreign serial is invisible — indistinguishable from unknown.
        $this->assertSame(
            AccountIdentifierResolution::NOT_MATCHED,
            $this->resolver()->resolve($base(), '4PBA00000002')->outcome,
        );

        // Control: the in-scope serial resolves.
        $result = $this->resolver()->resolve($base(), '4PBA00000001');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($inScope->is($result->account));
    }

    // ---- ambiguity (T9, and the scope-before-match invariant) -----------------

    public function test_a_cross_column_collision_inside_scope_fails_closed(): void
    {
        $this->account(['account_number' => '900']);
        $this->account(['account_number' => '4000', 'acc_number' => '900']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), '900');
        $this->assertSame(AccountIdentifierResolution::AMBIGUOUS, $result->outcome);
        $this->assertNull($result->account);
        $this->assertNull($result->matchedBy);
    }

    public function test_a_foreign_row_cannot_manufacture_ambiguity(): void
    {
        // In-scope A holds acc_number XYZ; foreign B's kit_number is the same
        // string. Scope-before-match: the actor's XYZ resolves to A.
        [$mine, $foreign] = $this->twoEntities();
        $inScope = $this->account(['account_number' => '5000', 'acc_number' => 'XYZ-COLLIDE', 'entity_id' => $mine]);
        $this->account(['account_number' => '5001', 'kit_number' => 'XYZ-COLLIDE', 'entity_id' => $foreign]);

        $result = $this->resolver()->resolve(StarlinkAccount::query()->where('entity_id', $mine), 'XYZ-COLLIDE');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($inScope->is($result->account));
        $this->assertSame('acc_number', $result->matchedBy);
    }

    public function test_one_account_matching_via_two_columns_is_not_ambiguous(): void
    {
        // Ambiguity is about DISTINCT accounts. One row wearing the same
        // string on two columns is one answer, reported by column priority.
        $account = $this->account(['account_number' => '901', 'acc_number' => '901']);

        $result = $this->resolver()->resolve(StarlinkAccount::query(), '901');
        $this->assertSame(AccountIdentifierResolution::MATCHED, $result->outcome);
        $this->assertTrue($account->is($result->account));
        $this->assertSame('account_number', $result->matchedBy);
    }
}
