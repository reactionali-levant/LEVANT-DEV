<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revoking a Classification revokes the work inside it.
 *
 * `intake_submissions.owner_operator_id` records who a request was routed to.
 * It is a routing fact, and it used to be accepted as an authorisation fact as
 * well: `operatorCanManage()` returned true for any submission naming the
 * operator, whether or not they still held the submission's Classification.
 *
 * That is a stale child row surviving its parent's revocation. An operator
 * removed from تصنيف A kept full control of every A request already sitting
 * in their queue — approve, reject, close — and the admin who removed them had
 * no way to see it, because the pivot row they deleted was genuinely gone.
 *
 * The distinction this file pins down is the one that makes the fix safe: a
 * REVOKED assignment ends authority, a DEACTIVATED classification does not.
 * Deactivating a branch must not strand its in-flight requests with nobody able
 * to close them.
 */
final class OperatorClassificationRevocationTest extends TestCase
{
    use RefreshDatabase;

    private IntakeAuthorizationService $authorization;

    private User $user;

    private IntakeOperator $operator;

    private Classification $alpha;

    private Classification $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authorization = app(IntakeAuthorizationService::class);

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $this->beta = Classification::create(['name' => 'بيتا']);

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => '770100',
            'telegram_linked_at' => now(),
        ])->save();

        $this->operator = IntakeOperator::create([
            'user_id' => $this->user->id,
            'telegram_id' => '770100',
            'is_active' => true,
        ]);
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
    }

    private function submission(?Classification $classification, ?IntakeOperator $owner): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'REF-'.random_int(100000, 999999),
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '111',
            'classification_id' => $classification?->id,
            'owner_operator_id' => $owner?->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ])->save();

        return $submission;
    }

    // -----------------------------------------------------------------------
    // The control: nothing about this change refuses legitimate work
    // -----------------------------------------------------------------------

    public function test_an_operator_holding_the_classification_may_manage_its_submission(): void
    {
        $submission = $this->submission($this->alpha, $this->operator);

        $this->assertTrue($this->authorization->operatorCanManage($this->operator, $submission));
    }

    public function test_an_operator_holding_the_classification_may_manage_a_submission_routed_to_somebody_else(): void
    {
        // Assignment, not ownership, is the authority: two operators covering
        // one branch have always been able to cover for each other.
        $submission = $this->submission($this->alpha, null);

        $this->assertTrue($this->authorization->operatorCanManage($this->operator, $submission));
    }

    public function test_the_second_classification_is_unaffected_by_the_first_being_revoked(): void
    {
        $inBeta = $this->submission($this->beta, $this->operator);

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertTrue($this->authorization->operatorCanManage($this->operator, $inBeta));
    }

    // -----------------------------------------------------------------------
    // The leak
    // -----------------------------------------------------------------------

    public function test_revoking_the_classification_ends_management_of_its_submissions(): void
    {
        $submission = $this->submission($this->alpha, $this->operator);
        $this->assertTrue($this->authorization->operatorCanManage($this->operator, $submission));

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $this->assertFalse(
            $this->authorization->operatorCanManage($this->operator->refresh(), $submission),
            'owner_operator_id must not survive the revocation of the submission\'s classification.',
        );
    }

    public function test_a_submission_in_a_classification_never_held_is_refused(): void
    {
        $gamma = Classification::create(['name' => 'غاما']);
        $submission = $this->submission($gamma, $this->operator);

        $this->assertFalse($this->authorization->operatorCanManage($this->operator, $submission));
    }

    // -----------------------------------------------------------------------
    // What the fix must NOT break
    // -----------------------------------------------------------------------

    public function test_a_deactivated_classification_still_lets_its_assigned_operator_finish_the_work(): void
    {
        $submission = $this->submission($this->alpha, $this->operator);

        $this->alpha->forceFill(['is_active' => false])->save();

        $this->assertTrue(
            $this->authorization->operatorCanManage($this->operator, $submission),
            'Retiring a branch must not strand its in-flight requests with nobody able to close them.',
        );
    }

    public function test_an_unclassified_submission_still_falls_back_to_its_owner(): void
    {
        // A historical row from before routing existed has no classification to
        // check against. The owner column is the only handle it has, and
        // refusing it would make those rows unmanageable by anybody but an
        // admin.
        $submission = $this->submission(null, $this->operator);

        $this->assertTrue($this->authorization->operatorCanManage($this->operator, $submission));
    }

    public function test_an_unclassified_submission_owned_by_somebody_else_is_still_refused(): void
    {
        $otherUser = User::factory()->create();
        $otherUser->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '770200'])->save();
        $other = IntakeOperator::create([
            'user_id' => $otherUser->id, 'telegram_id' => '770200', 'is_active' => true,
        ]);

        $submission = $this->submission(null, $other);

        $this->assertFalse($this->authorization->operatorCanManage($this->operator, $submission));
    }

    public function test_a_disabled_user_manages_nothing_even_while_the_assignment_stands(): void
    {
        $submission = $this->submission($this->alpha, $this->operator);
        $this->user->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse($this->authorization->operatorCanManage($this->operator->refresh(), $submission));
    }

    public function test_a_deactivated_operator_row_manages_nothing(): void
    {
        $submission = $this->submission($this->alpha, $this->operator);
        $this->operator->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->authorization->operatorCanManage($this->operator, $submission));
    }
}
