<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revocation reaches the WEB surface too, not only Telegram.
 *
 * «الطلبات المسندة إليّ» lets an operator close a request from the browser.
 * That path authorises through `SubmissionStatusService` and
 * `RequestCompletionService`, both of which end at
 * `IntakeAuthorizationService::operatorCanManage()` — so the revocation fix
 * covers it. This file is the proof, because "the service it happens to call
 * today" is not something a future edit is obliged to preserve.
 *
 * The controller ALSO narrows by `owner_operator_id` before the service runs.
 * That is a filter, not the authority: it answers "is this in your queue", and
 * the classification answers "may you still act in that branch". The tests
 * below revoke the second while leaving the first intact, which is exactly the
 * case the old code got wrong.
 */
final class OperatorWebRevocationTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private User $user;

    private IntakeOperator $operator;

    private Classification $alpha;

    private IntakeSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Classification::create(['name' => 'ألفا']);

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => '220100',
        ])->save();

        // Enrolled for real, because the request-centre routes sit behind
        // `2fa.verified` and a session marker alone does not satisfy it.
        $twoFactor = app(TwoFactorService::class);
        $payload = $twoFactor->beginSetup($this->user);
        $twoFactor->confirmSetup($this->user, $this->totpCodeFor($payload['secret']));
        $this->user = $this->user->fresh();

        $this->operator = IntakeOperator::create([
            'user_id' => $this->user->id, 'telegram_id' => '220100', 'is_active' => true,
        ]);
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $this->submission = new IntakeSubmission;
        $this->submission->forceFill([
            'reference' => 'REF-220100',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '999',
            'classification_id' => $this->alpha->id,
            'owner_operator_id' => $this->operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ])->save();
    }

    private function actAsOperator(): self
    {
        $this->actingAs($this->user);
        $this->withSession(['2fa_verified_at' => time()]);

        return $this;
    }

    private function url(): string
    {
        return '/api/platform/requests/'.$this->submission->id.'/assigned';
    }

    public function test_the_operator_can_close_a_request_in_a_classification_they_hold(): void
    {
        // The control. Without it, a blanket refusal below would read as the
        // rule working.
        $this->actAsOperator()
            ->postJson($this->url(), ['status' => IntakeSubmission::STATUS_NOT_DONE])
            ->assertOk();

        $this->assertSame(
            IntakeSubmission::STATUS_NOT_DONE,
            $this->submission->refresh()->status,
        );
    }

    public function test_revoking_the_classification_stops_the_operator_closing_it_from_the_web(): void
    {
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->actAsOperator()
            ->postJson($this->url(), ['status' => IntakeSubmission::STATUS_NOT_DONE])
            ->assertStatus(403);

        // The row is untouched: a refusal that half-applied would be worse than
        // one that let the whole thing through.
        $this->assertSame(
            IntakeSubmission::STATUS_PENDING,
            $this->submission->refresh()->status,
        );
    }

    public function test_revoking_the_classification_also_stops_a_note_only_edit(): void
    {
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->actAsOperator()
            ->postJson($this->url(), ['note' => 'ملاحظة بعد سحب الصلاحية'])
            ->assertStatus(403);

        $this->assertNull($this->submission->refresh()->note);
    }

    public function test_the_assigned_list_is_still_reachable_while_the_operator_row_stands(): void
    {
        // Reading one's own queue is not the same authority as acting in it.
        // Revoking a branch must not turn the page into an error screen — the
        // operator still has an operator record and other work.
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->actAsOperator()
            ->getJson('/api/platform/requests?view=assigned')
            ->assertOk();
    }
}
