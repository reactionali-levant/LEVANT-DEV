<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Database\Support\BackfillIntakeSubmissionParties;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class IntakeSubmissionPartyBackfillTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_existing_submissions_are_backfilled_from_sender_party_when_possible(): void
    {
        $party = IntakeParty::create(['name' => 'جهة']);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'classification_id' => $this->classificationFor($party)]);

        $submission = IntakeSubmission::create([
            'command' => 'fault',
            'identifier_type' => 'device',
            'identifier_value' => 'M500',
            'sender_telegram_id' => '500',
            'party_id' => null,
        ]);

        (new BackfillIntakeSubmissionParties)();

        $this->assertSame($this->classificationFor($party), $submission->fresh()->classification_id);
    }

    public function test_existing_submissions_without_matching_sender_remain_unassigned(): void
    {
        $submission = IntakeSubmission::create([
            'command' => 'fault',
            'identifier_type' => 'device',
            'identifier_value' => 'M501',
            'sender_telegram_id' => '999',
            'party_id' => null,
        ]);

        (new BackfillIntakeSubmissionParties)();

        $this->assertNull($submission->fresh()->party_id);
    }
}
