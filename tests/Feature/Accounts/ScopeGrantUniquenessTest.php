<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A scope grant cannot be written twice.
 *
 * `user_scope_grant_unique` covers four columns and every row leaves two of
 * them NULL, so it has never prevented anything — SQL treats NULLs as distinct
 * inside a unique index. It did not matter while a second grant was rejected a
 * layer up as a duplicate assignment; a sender may now hold several Entities
 * legitimately, so that rejection is gone and real duplicates were free to
 * accumulate.
 *
 * The first fix deduplicated in the reader. The supervising engineer rejected
 * it, correctly: it hides the rows rather than preventing them, does nothing
 * about two concurrent writes, and leaves the assignment screen, the delete
 * path, the audit trail and the verifier all counting wrong.
 */
final class ScopeGrantUniquenessTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'جهة أ',
        ])->save();

        $this->user = User::factory()->create(['email' => 'scoped@example.test']);
        $this->user->forceFill(['role' => User::ROLE_SENDER])->save();
    }

    public function test_the_same_entity_grant_cannot_be_stored_twice(): void
    {
        $this->grant(['entity_id' => $this->entity->id]);

        $this->expectException(QueryException::class);
        $this->grant(['entity_id' => $this->entity->id]);
    }

    public function test_a_different_entity_is_a_different_grant(): void
    {
        $second = new Entity;
        $second->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'جهة ب',
        ])->save();

        $this->grant(['entity_id' => $this->entity->id]);
        $this->grant(['entity_id' => $second->id]);

        $this->assertSame(2, UserScopeGrant::where('user_id', $this->user->id)->count());
    }

    public function test_the_same_id_at_a_different_level_is_a_different_grant(): void
    {
        // Classification 1 and Entity 1 are different grants that happen to
        // share a number. A key of just the id would have collided them.
        $this->grant(['classification_id' => $this->classification->id]);
        $this->grant(['entity_id' => $this->entity->id]);

        $keys = UserScopeGrant::where('user_id', $this->user->id)->pluck('scope_key')->all();

        $this->assertEqualsCanonicalizing(
            ['c:'.$this->classification->id, 'e:'.$this->entity->id],
            $keys,
        );
    }

    public function test_two_users_may_hold_the_same_grant(): void
    {
        $other = User::factory()->create(['email' => 'other@example.test']);
        $other->forceFill(['role' => User::ROLE_SENDER])->save();

        $this->grant(['entity_id' => $this->entity->id]);
        $this->grant(['entity_id' => $this->entity->id], $other);

        $this->assertSame(2, UserScopeGrant::where('entity_id', $this->entity->id)->count());
    }

    public function test_the_key_is_maintained_by_the_model_not_the_caller(): void
    {
        // Nothing writes `scope_key` by hand, so a caller cannot store a wrong
        // one — which would slip past the index and reintroduce the duplicate
        // this exists to stop.
        $grant = $this->grant(['entity_id' => $this->entity->id]);

        $this->assertSame('e:'.$this->entity->id, $grant->fresh()->scope_key);

        // And it follows a change of level rather than going stale.
        $grant->forceFill([
            'entity_id' => null,
            'classification_id' => $this->classification->id,
        ])->save();

        $this->assertSame('c:'.$this->classification->id, $grant->fresh()->scope_key);
    }

    public function test_two_concurrent_writers_produce_one_grant(): void
    {
        /*
         * The case deduplicating in the reader could never have covered: both
         * connections check, both find nothing, both insert. Only the database
         * can decide this, which is the whole reason the constraint had to be
         * real rather than enforced in PHP.
         *
         * Simulated rather than threaded — two sequential inserts with no
         * pre-check is exactly the interleaving a race produces, and the second
         * must be refused by the index.
         */
        $attributes = [
            'user_id' => $this->user->id,
            'entity_id' => $this->entity->id,
            'scope_key' => 'e:'.$this->entity->id,
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('user_scope_grants')->insert($attributes);

        $refused = false;
        try {
            DB::table('user_scope_grants')->insert($attributes);
        } catch (QueryException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'the database accepted a duplicate scope grant');
        $this->assertSame(1, UserScopeGrant::where('user_id', $this->user->id)->count());
    }

    public function test_granting_the_same_scope_again_is_idempotent(): void
    {
        // What a caller should do instead of catching the constraint: ask for
        // the grant, get the existing one. The row keeps its original id and
        // `granted_at`, so anything referencing it still resolves and the
        // history reads as one act.
        $first = UserScopeGrant::query()->firstOrCreate(
            ['user_id' => $this->user->id, 'scope_key' => 'e:'.$this->entity->id],
            ['entity_id' => $this->entity->id, 'granted_at' => now()->subDay()],
        );

        $second = UserScopeGrant::query()->firstOrCreate(
            ['user_id' => $this->user->id, 'scope_key' => 'e:'.$this->entity->id],
            ['entity_id' => $this->entity->id, 'granted_at' => now()],
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, UserScopeGrant::where('user_id', $this->user->id)->count());
        $this->assertTrue(
            $first->granted_at->equalTo($second->fresh()->granted_at),
            'the second grant overwrote the original grant date',
        );
    }

    /** @param array<string,mixed> $target */
    private function grant(array $target, ?User $user = null): UserScopeGrant
    {
        $grant = new UserScopeGrant;
        $grant->forceFill($target + [
            'user_id' => ($user ?? $this->user)->id,
            'granted_at' => now(),
        ])->save();

        return $grant;
    }
}
