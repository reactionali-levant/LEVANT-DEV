<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class IntakeAuthorizationServiceTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_admin_operator_can_manage_any_submission(): void
    {
        $admin = $this->operator('700', admin: true);
        $submission = $this->submission();

        $this->assertTrue($this->service()->operatorCanManage($admin, $submission));
    }

    public function test_operator_assigned_to_submission_party_can_manage(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        $submission = $this->submission(['classification_id' => $this->classificationFor($party)]);

        $this->assertTrue($this->service()->operatorCanManage($operator, $submission));
    }

    public function test_second_operator_assigned_to_same_party_can_manage(): void
    {
        $first = $this->operator('700');
        $second = $this->operator('701');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, [$first->id, $second->id]);
        $submission = $this->submission(['classification_id' => $this->classificationFor($party), 'owner_operator_id' => $first->id]);

        $this->assertTrue($this->service()->operatorCanManage($second, $submission));
    }

    public function test_unrelated_operator_cannot_manage(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $submission = $this->submission(['classification_id' => $this->classificationFor($party)]);

        $this->assertFalse($this->service()->operatorCanManage($operator, $submission));
    }

    public function test_legacy_owner_operator_can_manage_old_submission(): void
    {
        $operator = $this->operator('700');
        $submission = $this->submission(['party_id' => null, 'owner_operator_id' => $operator->id]);

        $this->assertTrue($this->service()->operatorCanManage($operator, $submission));
    }

    public function test_submission_with_null_party_id_falls_back_to_owner_only(): void
    {
        $operator = $this->operator('700');
        $other = $this->operator('701');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        $submission = $this->submission(['party_id' => null, 'owner_operator_id' => $other->id]);

        $this->assertFalse($this->service()->operatorCanManage($operator, $submission));
    }

    public function test_inactive_assigned_operator_cannot_manage(): void
    {
        $operator = $this->operator('700', active: false);
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        $submission = $this->submission(['classification_id' => $this->classificationFor($party)]);

        $this->assertFalse($this->service()->operatorCanManage($operator, $submission));
    }

    public function test_sender_current_party_assignment_does_not_override_submission_snapshot(): void
    {
        $operator = $this->operator('700');
        $snapshotParty = IntakeParty::create(['name' => 'القديمة']);
        $currentParty = IntakeParty::create(['name' => 'الحالية']);
        $this->assignOperators($currentParty, $operator->id);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($currentParty)]);
        $submission = $this->submission(['classification_id' => $this->classificationFor($snapshotParty), 'sender_telegram_id' => '500']);

        $this->assertFalse($this->service()->operatorCanManage($operator, $submission));
    }

    private function service(): IntakeAuthorizationService
    {
        return app(IntakeAuthorizationService::class);
    }

    private function operator(string $telegramId, bool $admin = false, bool $active = true): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create(['is_admin' => $admin])->id,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function submission(array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create(array_merge([
            'reference' => 'AUTH2345',
            'command' => 'fault',
            'identifier_type' => 'device',
            'identifier_value' => 'M500',
            'sender_telegram_id' => '500',
            'status' => 'pending',
        ], $overrides));
    }
}
