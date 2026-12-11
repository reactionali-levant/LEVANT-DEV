<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeHierarchyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * How a Telegram sender's allowed hierarchy is decided, and how the wizard's
 * choices survive into the submission.
 *
 * Senders are not platform users, so their scope comes from their intake
 * party's optional classification link — the one place these two separate
 * concepts touch.
 */
final class IntakeHierarchyIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private Classification $shams;

    private Classification $furat;

    private Entity $shamsEntity;

    private DistributionPlace $shamsPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->furat = Classification::create(['name' => 'شركة الفرات']);

        $this->shamsEntity = new Entity;
        $this->shamsEntity->forceFill(['classification_id' => $this->shams->id, 'name' => 'المدير محمد'])->save();
        $this->shamsPlace = new DistributionPlace;
        $this->shamsPlace->forceFill(['entity_id' => $this->shamsEntity->id, 'name' => 'مدرسة الزهور'])->save();

        $furatEntity = new Entity;
        $furatEntity->forceFill(['classification_id' => $this->furat->id, 'name' => 'مدير الفرات'])->save();
    }

    public function test_a_sender_with_no_classification_is_granted_nothing(): void
    {
        // Deliberately no classification: the point is that absence grants
        // nothing, so the fixture must not resolve one.
        $sender = IntakeSender::create([
            'telegram_id' => '700', 'label' => 'مرسل', 'is_active' => true,
        ]);

        $options = $this->service()->classificationsFor($sender->fresh());

        // `null` is the absence of a decision, not a wildcard. Two active
        // classifications exist and the sender may use neither.
        $this->assertCount(0, $options);
    }

    public function test_a_sender_with_no_party_row_grants_nothing(): void
    {
        $this->assertCount(0, $this->service()->classificationsFor(null));
    }

    public function test_a_sender_with_no_classification_grants_nothing(): void
    {
        // Replaces the old "inactive party grants nothing". Party activity no
        // longer gates anything — a sender belongs to a classification, and the
        // way to stop a whole branch is to deactivate that classification
        // (covered by the next test). What must still fail closed is a sender
        // with no classification at all.
        $sender = IntakeSender::create([
            'telegram_id' => '702', 'label' => 'مرسل', 'is_active' => true,
        ]);

        $this->assertCount(0, $this->service()->classificationsFor($sender->fresh()));
    }

    public function test_a_deactivated_classification_grants_nothing(): void
    {
        $party = IntakeParty::create(['name' => 'جهة الشام']);
        $party->forceFill(['classification_id' => $this->shams->id])->save();
        $sender = IntakeSender::create([
            'telegram_id' => '703', 'label' => 'مرسل', 'classification_id' => $this->classificationFor($party), 'is_active' => true,
        ]);
        $this->shams->forceFill(['is_active' => false])->save();

        $this->assertCount(0, $this->service()->classificationsFor($sender->fresh(['party'])));
    }

    public function test_a_deactivated_classification_invalidates_an_otherwise_consistent_triple(): void
    {
        $this->assertTrue($this->service()->isConsistent(
            $this->shams->id, $this->shamsEntity->id, $this->shamsPlace->id,
        ));

        $this->shams->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->service()->isConsistent(
            $this->shams->id, $this->shamsEntity->id, $this->shamsPlace->id,
        ));
    }

    public function test_a_party_linked_to_a_classification_scopes_its_senders_to_it(): void
    {
        $party = IntakeParty::create(['name' => 'جهة الشام']);
        $party->forceFill(['classification_id' => $this->shams->id])->save();
        $sender = IntakeSender::create([
            'telegram_id' => '701', 'label' => 'مرسل', 'classification_id' => $this->classificationFor($party), 'is_active' => true,
        ]);

        $options = $this->service()->classificationsFor($sender->fresh(['party']));

        $this->assertCount(1, $options);
        $this->assertSame('شركة الشام', $options->first()->name);
    }

    public function test_inactive_records_are_never_offered(): void
    {
        $this->shamsEntity->forceFill(['is_active' => false])->save();

        $this->assertCount(0, $this->service()->entitiesFor($this->shams->id));
    }

    public function test_only_the_children_of_the_chosen_parent_are_offered(): void
    {
        $entities = $this->service()->entitiesFor($this->shams->id);

        $this->assertCount(1, $entities);
        $this->assertSame('المدير محمد', $entities->first()->name);
    }

    public function test_a_mismatched_triple_is_rejected(): void
    {
        $service = $this->service();

        $this->assertTrue($service->isConsistent(
            $this->shams->id, $this->shamsEntity->id, $this->shamsPlace->id,
        ));

        // Entity belongs to شركة الشام, not شركة الفرات.
        $this->assertFalse($service->isConsistent(
            $this->furat->id, $this->shamsEntity->id, $this->shamsPlace->id,
        ));
    }

    public function test_an_incomplete_triple_is_rejected(): void
    {
        $this->assertFalse($this->service()->isConsistent($this->shams->id, $this->shamsEntity->id, null));
    }

    public function test_a_deactivated_place_stops_being_consistent(): void
    {
        $this->shamsPlace->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->service()->isConsistent(
            $this->shams->id, $this->shamsEntity->id, $this->shamsPlace->id,
        ));
    }

    public function test_choices_resolve_by_number_and_by_name_but_never_by_guess(): void
    {
        $options = $this->service()->entitiesFor($this->shams->id);

        $this->assertSame($this->shamsEntity->id, $this->service()->resolveChoice($options, '1'));
        $this->assertSame($this->shamsEntity->id, $this->service()->resolveChoice($options, 'المدير محمد'));
        $this->assertNull($this->service()->resolveChoice($options, '9'));
        $this->assertNull($this->service()->resolveChoice($options, 'اسم غير موجود'));
    }

    public function test_long_lists_are_paginated_with_continuous_numbering(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $this->furat->id, 'name' => 'جهة رقم '.$i])->save();
        }
        $options = $this->service()->entitiesFor($this->furat->id);

        $first = $this->service()->page($options, 0);
        $second = $this->service()->page($options, 1);

        $this->assertCount(IntakeHierarchyService::PAGE_SIZE, $first['lines']);
        $this->assertTrue($first['has_more']);
        $this->assertStringStartsWith('1.', $first['lines'][0]);
        // Numbering continues across pages so a reply of "21" is unambiguous.
        $this->assertStringStartsWith('21.', $second['lines'][0]);
        $this->assertFalse($second['has_more']);
    }

    public function test_a_second_page_choice_resolves_against_its_offset(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $this->furat->id, 'name' => 'جهة رقم '.$i])->save();
        }
        $options = $this->service()->entitiesFor($this->furat->id);
        $expected = $options->values()->get(20);

        $this->assertSame($expected->id, $this->service()->resolveChoice($options, '1', 1));
    }

    public function test_canonical_names_are_returned_for_snapshots(): void
    {
        $names = $this->service()->names($this->shams->id, $this->shamsEntity->id, $this->shamsPlace->id);

        $this->assertSame('شركة الشام', $names['classification']);
        $this->assertSame('المدير محمد', $names['entity']);
        $this->assertSame('مدرسة الزهور', $names['distribution_place']);
    }

    private function service(): IntakeHierarchyService
    {
        return app(IntakeHierarchyService::class);
    }
}
