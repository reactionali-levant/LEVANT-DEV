<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Assigning an Operator's Classifications from the Operator's own page.
 *
 * The pivot has always been many-to-many, but the only way to write it was from
 * the other end: open تصنيف A, attach the operator, open تصنيف B, attach them
 * again. Assigning somebody to five branches meant five pages and five saves,
 * and there was nowhere at all to see the whole set an operator holds — the one
 * question an administrator actually asks about an operator.
 *
 * This is the operator-side view of the same pivot. Not a second assignment
 * system: `PUT` replaces the set in one transaction, and the classification
 * page's attach/detach keeps working on the same rows.
 *
 * Sender and Classification Supervisor are deliberately untouched. Their
 * business rule is one classification, and the fact that a pivot exists is not
 * a reason to give it to them.
 */
final class AdminOperatorClassificationAssignmentTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private User $admin;

    private IntakeOperator $operator;

    private Classification $alpha;

    private Classification $beta;

    private Classification $gamma;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->freshAdmin();

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $this->beta = Classification::create(['name' => 'بيتا']);
        $this->gamma = Classification::create(['name' => 'غاما']);

        $operatorUser = User::factory()->create();
        $operatorUser->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '660100'])->save();
        $this->operator = IntakeOperator::create([
            'user_id' => $operatorUser->id,
            'telegram_id' => '660100',
            'is_active' => true,
        ]);
    }

    private function actingAsFreshAdmin(): self
    {
        $this->actingAs($this->admin);
        $this->withSession(['2fa_verified_at' => time()]);

        return $this;
    }

    private function assignedIds(): array
    {
        return DB::table('intake_operator_party')
            ->where('intake_operator_id', $this->operator->id)
            ->whereNotNull('classification_id')
            ->orderBy('classification_id')
            ->pluck('classification_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function url(?int $operatorId = null): string
    {
        return '/api/platform/admin/intake/operators/'.($operatorId ?? $this->operator->id).'/classifications';
    }

    // -----------------------------------------------------------------------
    // The feature
    // -----------------------------------------------------------------------

    public function test_several_classifications_are_assigned_in_one_save(): void
    {
        $response = $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->alpha->id, $this->beta->id],
        ]);

        $response->assertOk();
        $this->assertSame([$this->alpha->id, $this->beta->id], $this->assignedIds());
    }

    public function test_the_response_reports_the_operators_whole_current_set(): void
    {
        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id, $this->alpha->id],
        ])->assertOk()
            ->assertJsonPath('operator.classifications.0.id', $this->alpha->id)
            ->assertJsonPath('operator.classifications.0.name', 'ألفا')
            ->assertJsonPath('operator.classifications.1.id', $this->beta->id);
    }

    public function test_the_index_carries_each_operators_classifications(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->gamma->id]);

        $this->actingAsFreshAdmin()
            ->getJson('/api/platform/admin/intake/operators')
            ->assertOk()
            ->assertJsonPath('operators.0.classifications.0.id', $this->alpha->id)
            ->assertJsonPath('operators.0.classifications.1.id', $this->gamma->id);
    }

    public function test_the_index_offers_only_active_classifications_to_assign(): void
    {
        $this->gamma->forceFill(['is_active' => false])->save();

        $response = $this->actingAsFreshAdmin()
            ->getJson('/api/platform/admin/intake/operators')
            ->assertOk();

        $offered = array_column($response->json('available_classifications'), 'id');

        // Sorted by name, so assert membership rather than position.
        $this->assertEqualsCanonicalizing([$this->alpha->id, $this->beta->id], $offered);
        $this->assertNotContains($this->gamma->id, $offered);
    }

    public function test_replacing_the_set_revokes_what_is_no_longer_named(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id, $this->gamma->id],
        ])->assertOk();

        $this->assertSame([$this->beta->id, $this->gamma->id], $this->assignedIds());
    }

    public function test_an_empty_set_revokes_everything(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->actingAsFreshAdmin()->putJson($this->url(), ['classification_ids' => []])->assertOk();

        $this->assertSame([], $this->assignedIds());
    }

    public function test_re_sending_the_same_set_is_a_no_op_and_keeps_the_original_rows(): void
    {
        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->alpha->id, $this->beta->id],
        ])->assertOk();
        $before = DB::table('intake_operator_party')
            ->where('intake_operator_id', $this->operator->id)
            ->orderBy('classification_id')->pluck('id')->all();

        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id, $this->alpha->id],
        ])->assertOk();

        $after = DB::table('intake_operator_party')
            ->where('intake_operator_id', $this->operator->id)
            ->orderBy('classification_id')->pluck('id')->all();

        // An unchanged assignment must not churn its row: the pivot's id and
        // timestamps are the record of when somebody was actually given a
        // branch, and a full delete-and-reinsert would rewrite that on every
        // unrelated save.
        $this->assertSame($before, $after);
    }

    public function test_duplicates_in_the_payload_collapse_to_one_assignment(): void
    {
        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->alpha->id, $this->alpha->id, $this->beta->id],
        ])->assertOk();

        $this->assertSame([$this->alpha->id, $this->beta->id], $this->assignedIds());
        $this->assertSame(2, DB::table('intake_operator_party')
            ->where('intake_operator_id', $this->operator->id)->count());
    }

    // -----------------------------------------------------------------------
    // Refusals
    // -----------------------------------------------------------------------

    public function test_an_unknown_classification_is_refused_and_nothing_is_written(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id, 999999],
        ])->assertStatus(404)->assertJsonPath('code', 'classification_not_found');

        // The whole set is one act: a refused member must not leave the
        // accepted ones half-applied.
        $this->assertSame([$this->alpha->id], $this->assignedIds());
    }

    public function test_an_inactive_classification_is_refused(): void
    {
        $this->beta->forceFill(['is_active' => false])->save();

        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id],
        ])->assertStatus(404)->assertJsonPath('code', 'classification_not_found');

        $this->assertSame([], $this->assignedIds());
    }

    public function test_an_unknown_operator_is_refused(): void
    {
        $this->actingAsFreshAdmin()->putJson($this->url(999999), [
            'classification_ids' => [$this->alpha->id],
        ])->assertStatus(404)->assertJsonPath('code', 'intake_operator_not_found');
    }

    public function test_a_malformed_payload_is_refused(): void
    {
        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => 'ألفا',
        ])->assertStatus(422);

        $this->actingAsFreshAdmin()->putJson($this->url(), [])->assertStatus(422);
    }

    // -----------------------------------------------------------------------
    // Who may do this
    // -----------------------------------------------------------------------

    public function test_a_non_admin_may_not_assign_classifications(): void
    {
        $this->freshEmployee('operator-admin-probe@example.test');

        $this->putJson($this->url(), [
            'classification_ids' => [$this->alpha->id],
        ])->assertForbidden();

        $this->assertSame([], $this->assignedIds());
    }

    public function test_a_stale_two_factor_session_may_not_assign_classifications(): void
    {
        // The write mints and revokes hierarchy authority, which is exactly what
        // `2fa.fresh:15` is for.
        $this->actingAs($this->admin);
        $this->withSession(['2fa_verified_at' => time() - (16 * 60)]);

        $this->putJson($this->url(), [
            'classification_ids' => [$this->alpha->id],
        ])->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');

        $this->assertSame([], $this->assignedIds());
    }

    public function test_an_anonymous_caller_may_not_assign_classifications(): void
    {
        // setUp() authenticates a fresh admin, so the session has to be torn
        // down explicitly — otherwise this test would assert nothing about
        // anonymous callers and would pass because it is still signed in.
        auth()->logout();
        $this->flushSession();

        $this->putJson($this->url(), ['classification_ids' => [$this->alpha->id]])
            ->assertStatus(401);
    }

    // -----------------------------------------------------------------------
    // Audit
    // -----------------------------------------------------------------------

    public function test_the_change_is_audited_with_what_was_granted_and_revoked(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->actingAsFreshAdmin()->putJson($this->url(), [
            'classification_ids' => [$this->beta->id, $this->gamma->id],
        ])->assertOk();

        $event = DB::table('audit_events')
            ->where('action', 'intake.operator.classifications.synced')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($event);
        $metadata = json_decode((string) $event->metadata, true);
        $this->assertSame([$this->gamma->id], $metadata['attached']);
        $this->assertSame([$this->alpha->id], $metadata['detached']);
    }
}
