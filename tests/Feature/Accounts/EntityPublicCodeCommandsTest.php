<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The two commands a deploy needs for Entity public codes.
 *
 * The migration that added `entities.public_code` shipped without them: the
 * column arrives nullable, the model fills it for rows created afterwards, and
 * every Entity that predates the migration — on production, all of them — has
 * none. A sender covering two branches would then be asked which one and shown
 * a list with nothing in it, silently, with no error anywhere.
 *
 * So the verify command is the deployment gate, and these tests are about it
 * failing when it should.
 */
final class EntityPublicCodeCommandsTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_the_verifier_fails_while_an_active_entity_has_no_code(): void
    {
        $this->entity('فرع الشمال');
        $this->clearCodes();

        $this->artisan('entities:verify-public-codes')->assertExitCode(1);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        // The whole reason the backfill is a command and not part of the
        // migration: it is reviewable before it writes.
        $this->entity('فرع الشمال');
        $this->clearCodes();

        $this->artisan('entities:backfill-public-codes')->assertExitCode(0);

        $this->assertNull(Entity::query()->value('public_code'));
        $this->artisan('entities:verify-public-codes')->assertExitCode(1);
    }

    public function test_apply_assigns_codes_and_the_verifier_then_passes(): void
    {
        $this->entity('فرع الشمال');
        $this->entity('فرع الجنوب');
        $this->clearCodes();

        $this->artisan('entities:backfill-public-codes --apply')->assertExitCode(0);

        foreach (Entity::query()->pluck('public_code') as $code) {
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', (string) $code);
        }
        $this->artisan('entities:verify-public-codes')->assertExitCode(0);
    }

    public function test_a_second_apply_changes_nothing(): void
    {
        // A deploy that runs it twice — or two deploys — must not re-issue a
        // code somebody has already written down.
        $this->entity('فرع الشمال');
        $this->clearCodes();
        $this->artisan('entities:backfill-public-codes --apply')->assertExitCode(0);
        $first = Entity::query()->value('public_code');

        $this->artisan('entities:backfill-public-codes --apply')->assertExitCode(0);

        $this->assertSame($first, Entity::query()->value('public_code'));
    }

    public function test_an_inactive_entity_without_a_code_does_not_fail_the_gate(): void
    {
        // Nothing offers it, so nothing can name it. Forcing codes onto
        // archived rows would be busywork with no reader.
        $active = $this->entity('فرع الشمال');
        $archived = $this->entity('فرع قديم');
        $this->clearCodes();
        $this->artisan('entities:backfill-public-codes --apply')->assertExitCode(0);

        DB::table('entities')->where('id', $archived->id)
            ->update(['public_code' => null, 'is_active' => false]);

        $this->artisan('entities:verify-public-codes')->assertExitCode(0);
        $this->assertNotNull(Entity::query()->find($active->id)->public_code);
    }

    public function test_a_malformed_code_fails_the_gate_and_is_not_overwritten(): void
    {
        /*
         * A conflict somebody has to look at. Repairing it silently would
         * destroy the evidence of how a row came to hold a code the resolver
         * cannot read — and the backfill reporting success would leave the
         * operator believing the estate was healthy.
         */
        $entity = $this->entity('فرع الشمال');
        DB::table('entities')->where('id', $entity->id)->update(['public_code' => 'lower1']);

        $this->artisan('entities:verify-public-codes')->assertExitCode(1);
        $this->artisan('entities:backfill-public-codes --apply')->assertExitCode(0);

        $this->assertSame('lower1', Entity::query()->find($entity->id)->public_code);
    }

    public function test_a_code_two_entities_share_resolves_to_neither(): void
    {
        /*
         * Forbidden by the unique index, and refused anyway.
         *
         * The estate-wide readiness gate used to stop every code-routed request
         * while any duplicate existed. It is scoped to the branch a request
         * names now, so the rule against choosing one of two branches for
         * somebody lives in the lookup — the same shape as
         * `DistributionPlacePublicCodeService::resolve()`.
         */
        $first = $this->entity('فرع الشمال');
        $second = $this->entity('فرع الجنوب');
        $code = (string) Entity::query()->whereKey($first->id)->value('public_code');

        // The control first: one holder, and it resolves.
        $this->assertSame($first->id, app(EntityPublicCodeService::class)->resolve($code)?->id);

        DB::statement('DROP INDEX IF EXISTS entities_public_code_unique');
        DB::table('entities')->where('id', $second->id)->update(['public_code' => $code]);

        $this->assertNull(app(EntityPublicCodeService::class)->resolve($code), 'an ambiguous code chose a branch');
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    /**
     * Pre-migration state.
     *
     * A model hook gives every newly created Entity a code, so the rows the
     * backfill exists for are the ones that predate it — and clearing the
     * column is the only way for a test to have any.
     */
    private function clearCodes(): void
    {
        DB::table('entities')->update(['public_code' => null]);
    }
}
