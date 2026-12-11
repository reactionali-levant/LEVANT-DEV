<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class AdminIntakeOperationsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_admin_can_view_sla_operations_summary(): void
    {
        config()->set('starlink_intake.sla_hours.fault', 12);
        $this->freshAdmin();
        $operator = $this->operator('Operator', '700');

        $late = $this->submission(['reference' => 'LATE2345', 'owner_operator_id' => $operator->id]);
        $late->forceFill(['created_at' => now()->subHours(13), 'updated_at' => now()->subHours(13)])->save();

        $done = $this->submission(['reference' => 'DONE2345', 'owner_operator_id' => $operator->id, 'status' => 'done']);
        $done->forceFill(['created_at' => now()->subHours(5), 'updated_at' => now(), 'status_updated_at' => now()->subHour()])->save();

        $this->getJson('/api/platform/admin/intake/operations')
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('summary.overdue', 1)
            ->assertJsonPath('summary.resolved', 1)
            ->assertJsonPath('overdue.0.reference', 'LATE2345')
            ->assertJsonPath('pending_by_operator.0.operator_name', 'Operator')
            ->assertJsonPath('operator_stats.0.operator_name', 'Operator');
    }

    public function test_pending_by_operator_counts_assigned_parties_and_legacy_owner_but_excludes_unrelated(): void
    {
        $this->freshAdmin();
        $operator = $this->operator('Assigned', '700');
        $party = IntakeParty::create(['name' => 'جهة أ']);
        $this->assignOperators($party, $operator->id);
        $assigned = $this->submission(['reference' => 'ASGN2345', 'classification_id' => $this->classificationFor($party)]);
        $legacy = $this->submission(['reference' => 'LEGA2345', 'owner_operator_id' => $operator->id]);
        $unrelatedParty = IntakeParty::create(['name' => 'جهة ب']);
        $unrelated = $this->submission(['reference' => 'NOPE2345', 'classification_id' => $this->classificationFor($unrelatedParty)]);

        $row = $this->operatorRow($this->operations()['pending_by_operator'], $operator->id);

        $this->assertSame(2, $row['pending']);
        $this->assertNotNull($assigned->id);
        $this->assertNotNull($legacy->id);
        $this->assertNotNull($unrelated->id);
    }

    public function test_one_submission_counts_under_both_assigned_operators(): void
    {
        $this->freshAdmin();
        $first = $this->operator('First', '700');
        $second = $this->operator('Second', '701');
        $party = IntakeParty::create(['name' => 'مشتركة']);
        $this->assignOperators($party, [$first->id, $second->id]);
        $this->submission(['classification_id' => $this->classificationFor($party)]);

        $rows = $this->operations()['pending_by_operator'];

        $this->assertSame(1, $this->operatorRow($rows, $first->id)['pending']);
        $this->assertSame(1, $this->operatorRow($rows, $second->id)['pending']);
    }

    public function test_operator_stats_respect_assignment_and_deduplicate_legacy_owner_overlap(): void
    {
        config()->set('starlink_intake.sla_hours.fault', 12);
        $this->freshAdmin();
        $operator = $this->operator('Operator', '700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);

        $pending = $this->submission(['reference' => 'PEND2345', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $operator->id]);
        $pending->forceFill(['created_at' => now()->subHours(13)])->save();
        $resolved = $this->submission(['reference' => 'DONE2345', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $operator->id, 'status' => 'done']);
        $resolved->forceFill(['created_at' => now()->subHours(6), 'status_updated_at' => now()->subHours(2)])->save();

        $stats = $this->operatorRow($this->operations()['operator_stats'], $operator->id);

        $this->assertSame(1, $stats['pending']);
        $this->assertSame(1, $stats['overdue']);
        $this->assertSame(1, $stats['resolved']);
        $this->assertEquals(4.0, $stats['avg_resolution_hours']);
    }

    public function test_pending_by_party_returns_party_group_overdue_and_operator_count(): void
    {
        config()->set('starlink_intake.sla_hours.fault', 12);
        $this->freshAdmin();
        $group = IntakeGroup::create(['name' => 'مجموعة الشمال', 'telegram_chat_id' => '-1001']);
        $first = $this->operator('First', '700');
        $second = $this->operator('Second', '701');
        $party = IntakeParty::create(['name' => 'جهة الشمال', 'group_id' => $group->id]);
        $this->assignOperators($party, [$first->id, $second->id]);
        $late = $this->submission(['classification_id' => $this->classificationFor($party)]);
        $late->forceFill(['created_at' => now()->subHours(13)])->save();

        $row = $this->partyRow($this->operations()['pending_by_party'], $party->id);

        $this->assertSame('جهة الشمال', $row['classification_name']);
        $this->assertSame('مجموعة الشمال', $row['group_name']);
        $this->assertSame(1, $row['pending']);
        $this->assertSame(1, $row['overdue']);
        $this->assertSame(2, $row['assigned_operators_count']);
    }

    public function test_submission_without_party_appears_in_summary_and_legacy_owner_stats(): void
    {
        $this->freshAdmin();
        $operator = $this->operator('Legacy', '700');
        $this->submission(['classification_id' => null, 'owner_operator_id' => $operator->id]);

        $data = $this->operations();

        $this->assertSame(1, $data['summary']['pending']);
        $this->assertSame(1, $this->operatorRow($data['operator_stats'], $operator->id)['pending']);
        $this->assertSame(null, $data['pending_by_party'][0]['classification_id']);
        $this->assertSame(1, $data['pending_by_party'][0]['pending']);
    }

    public function test_operations_requires_admin(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/platform/admin/intake/operations')->assertStatus(403);
    }

    /** @return array<string,mixed> */
    private function operations(): array
    {
        return $this->getJson('/api/platform/admin/intake/operations')
            ->assertOk()
            ->json();
    }

    private function operator(string $name, string $telegramId): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create(['name' => $name])->id,
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function submission(array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create(array_merge([
            'reference' => 'REQ'.substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 5),
            'command' => 'fault',
            'identifier_type' => 'device',
            'identifier_value' => 'M500',
            'sender_telegram_id' => '500',
            'sender_label' => 'Partner',
            'status' => 'pending',
        ], $overrides));
    }

    /** @param array<int,array<string,mixed>> $rows @return array<string,mixed> */
    private function operatorRow(array $rows, int $operatorId): array
    {
        $matches = array_values(array_filter($rows, fn (array $row): bool => $row['operator_id'] === $operatorId));
        $this->assertNotEmpty($matches);

        return $matches[0];
    }

    /** @param array<int,array<string,mixed>> $rows @return array<string,mixed> */
    private function partyRow(array $rows, int $partyId): array
    {
        $matches = array_values(array_filter($rows, fn (array $row): bool => $row['classification_id'] === $partyId));
        $this->assertNotEmpty($matches);

        return $matches[0];
    }
}
