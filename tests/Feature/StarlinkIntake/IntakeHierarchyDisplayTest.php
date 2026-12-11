<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * What submissions and activation jobs report about their hierarchy.
 *
 * Two rules matter here: a linked record always shows the canonical name (so a
 * rename propagates), and an unlinked one still shows its historical text but
 * is flagged unresolved so the UI can badge it rather than pass it off as a
 * managed record.
 */
final class IntakeHierarchyDisplayTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_a_linked_submission_reports_canonical_names(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $submission = $this->submission([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            // Stale text from filing time — the links must win.
            'party_name_snapshot' => 'اسم قديم',
            'entity' => 'جهة قديمة',
            'distribution_place' => 'مكان قديم',
        ]);

        $snapshot = $submission->fresh()->hierarchySnapshot();

        $this->assertTrue($snapshot['resolved']);
        $this->assertSame('تصنيف الاختبار', $snapshot['classification']);
        $this->assertSame('جهة الاختبار', $snapshot['entity']);
        $this->assertSame('مكان الاختبار', $snapshot['distribution_place']);
    }

    public function test_renaming_a_record_updates_what_linked_records_display(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $submission = $this->submission([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);

        $entity->forceFill(['name' => 'الجهة بعد التسمية'])->save();

        $this->assertSame('الجهة بعد التسمية', $submission->fresh()->hierarchySnapshot()['entity']);
    }

    public function test_a_legacy_submission_still_shows_its_text_but_flagged_unresolved(): void
    {
        $submission = $this->submission([
            'party_name_snapshot' => 'تصنيف تاريخي',
            'entity' => 'جهة تاريخية',
            'distribution_place' => 'مكان تاريخي',
        ]);

        $snapshot = $submission->fresh()->hierarchySnapshot();

        $this->assertFalse($snapshot['resolved']);
        $this->assertSame('تصنيف تاريخي', $snapshot['classification']);
        $this->assertSame('جهة تاريخية', $snapshot['entity']);
        $this->assertSame('مكان تاريخي', $snapshot['distribution_place']);
    }

    public function test_a_partially_linked_record_is_not_presented_as_structured(): void
    {
        [$classification, $entity] = $this->hierarchy();
        $submission = $this->submission([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'entity' => 'جهة تاريخية',
            'party_name_snapshot' => 'تصنيف تاريخي',
            'distribution_place' => 'مكان تاريخي',
        ]);

        // Half a link is not the current structure; it falls back wholesale so
        // the row cannot read as half-canonical, half-historical.
        $snapshot = $submission->fresh()->hierarchySnapshot();

        $this->assertFalse($snapshot['resolved']);
        $this->assertSame('جهة تاريخية', $snapshot['entity']);
    }

    public function test_a_deleted_link_falls_back_to_the_historical_text(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $submission = $this->submission([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'party_name_snapshot' => 'تصنيف تاريخي',
            'entity' => 'جهة تاريخية',
            'distribution_place' => 'مكان تاريخي',
        ]);
        // A Place cannot be deleted while it still serves an Entity — the
        // relationship is RESTRICT — so removing it is now two steps, exactly
        // as it is for an administrator. The test still deletes the Place; it
        // just stops doing so out from under a live relationship.
        EntityDistributionPlaceAssignment::query()->where('distribution_place_id', $place->id)->delete();
        $place->delete();

        $snapshot = $submission->fresh()->hierarchySnapshot();

        $this->assertFalse($snapshot['resolved']);
        $this->assertSame('مكان تاريخي', $snapshot['distribution_place']);
    }

    public function test_an_activation_job_reports_the_same_shape(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $submission = $this->submission([]);
        $party = IntakeParty::create(['name' => 'جهة الاستقبال']);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'classification_id' => $this->classificationFor($party),
            'classification_name_snapshot' => 'تصنيف تاريخي',
            'device_type' => DeviceType::Mini->value,
            'package' => ActivationPackage::Unlimited->value,
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'customer_name' => 'أحمد',
            'entity' => 'جهة تاريخية',
            'distribution_place' => 'مكان تاريخي',
            'status' => ActivationStatus::WaitingForAccount,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);

        $snapshot = $job->fresh()->hierarchySnapshot();

        $this->assertTrue($snapshot['resolved']);
        $this->assertSame('مكان الاختبار', $snapshot['distribution_place']);
    }

    /** @param array<string,mixed> $attributes */
    private function submission(array $attributes): IntakeSubmission
    {
        return IntakeSubmission::create($attributes + [
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'أحمد علي',
            'device_type' => 'mini',
            'sender_telegram_id' => '700',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);
    }

    /** @return array{0:Classification,1:Entity,2:DistributionPlace} */
    private function hierarchy(): array
    {
        $classification = Classification::create(['name' => 'تصنيف الاختبار']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة الاختبار'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان الاختبار'])->save();

        return [$classification, $entity, $place];
    }
}
