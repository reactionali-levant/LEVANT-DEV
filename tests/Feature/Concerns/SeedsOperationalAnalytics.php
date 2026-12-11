<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Rows for the operations dashboard, written with the exact timestamps a test
 * is about.
 *
 * Requests are built directly rather than filed through a bot, because every
 * assertion here is about WHEN a row says something happened — a completion on
 * the last second of a month, a request filed in August and finished in
 * September — and the filing flows stamp `now()`.
 */
trait SeedsOperationalAnalytics
{
    use EnrolsTwoFactor;

    private static int $analyticsSequence = 0;

    protected function classification(string $name): Classification
    {
        return Classification::create(['name' => $name]);
    }

    protected function entityIn(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان '.$name])->save();

        return $entity->fresh();
    }

    protected function account(string $number, ?Entity $entity, ?string $status, array $extra = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill(array_merge([
            'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard',
            'classification_id' => $entity?->classification_id,
            'entity_id' => $entity?->id,
            'service_status' => $status,
            'is_active' => true,
        ], $extra))->save();

        return $account->fresh();
    }

    /**
     * @param  array<string,mixed>  $attributes  any column, timestamps included
     */
    protected function request(string $command, Entity $entity, string $status, array $attributes = []): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill(array_merge([
            'reference' => 'AN'.str_pad((string) ++self::$analyticsSequence, 6, '0', STR_PAD_LEFT),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'device_type' => 'standard',
            'sender_telegram_id' => '',
            'status' => $status,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'created_at' => '2026-09-02 09:00:00',
            'updated_at' => '2026-09-02 09:00:00',
            'status_updated_at' => $status === IntakeSubmission::STATUS_PENDING ? null : '2026-09-05 10:00:00',
        ], $attributes))->save();

        return $submission->fresh();
    }

    protected function conversion(IntakeSubmission $submission, string $from, string $to, string $at, ?User $by = null): void
    {
        $revision = (int) IntakeSubmissionConversion::query()->where('submission_id', $submission->id)->max('revision') + 1;
        (new IntakeSubmissionConversion)->forceFill([
            'submission_id' => $submission->id,
            'revision' => $revision,
            'from_command' => $from,
            'to_command' => $to,
            'previous_approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'new_approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'reason' => 'التشخيص الفعلي',
            'converted_by_user_id' => $by?->id,
            'created_at' => $at,
        ])->save();
        $submission->forceFill(['command' => $to, 'command_revision' => $revision])->save();
    }

    protected function activationJob(Entity $entity, string $status, ?string $processedAt, array $extra = []): IntakeActivationJob
    {
        $submission = $this->request('new_activation', $entity, IntakeSubmission::STATUS_PENDING, [
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT'.str_pad((string) self::$analyticsSequence, 8, '0', STR_PAD_LEFT),
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
        ]);
        $party = IntakeParty::query()->firstOrCreate(['name' => 'طرف التفعيل']);

        $job = new IntakeActivationJob;
        $job->forceFill(array_merge([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'intake_party_id' => $party->id,
            'classification_name_snapshot' => 'snapshot',
            'device_type' => 'standard',
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value,
            'customer_name' => 'عميل',
            'entity' => 'فرع',
            'distribution_place' => 'مكان',
            'status' => $status,
            'processed_at' => $processedAt,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'created_at' => '2026-09-01 08:00:00',
        ], $extra))->save();

        return $job->fresh();
    }

    // ---- people ---------------------------------------------------------------------

    protected function admin(): User
    {
        return $this->person(User::ROLE_ADMIN);
    }

    protected function supervisorOf(Classification $classification): User
    {
        $user = $this->person(User::ROLE_CLASSIFICATION_SUPERVISOR);
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now()])->save();
        $row = IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف '.$user->id,
            'telegram_id' => (string) (880000 + $user->id),
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return $user->fresh();
    }

    /** @param list<Classification> $classifications */
    protected function operatorOf(array $classifications, ?User $user = null): User
    {
        $user ??= $this->person(User::ROLE_EMPLOYEE);
        $user->forceFill(['telegram_chat_id' => (string) (870000 + $user->id), 'telegram_linked_at' => now()])->save();
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => (string) (870000 + $user->id), 'is_active' => true]);
        $operator->assignedClassifications()->sync(array_map(fn (Classification $c): int => $c->id, $classifications));

        return $user->fresh();
    }

    /** @param list<Entity> $entities */
    protected function senderOf(array $entities): User
    {
        $user = $this->person(User::ROLE_SENDER);
        foreach ($entities as $entity) {
            (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now()])->save();
        }
        (new IntakeSender)->forceFill([
            'telegram_id' => (string) (860000 + $user->id),
            'label' => 'مرسل '.$user->id,
            'classification_id' => $entities[0]->classification_id,
            'entity_id' => $entities[0]->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user->fresh();
    }

    protected function billingUser(): User
    {
        $user = $this->person(User::ROLE_BILLING);
        $this->allow($user, PlatformPermissionService::ACTIVATIONS_PROCESS);

        return $user->fresh();
    }

    protected function financeUser(): User
    {
        return $this->person(User::ROLE_FINANCE);
    }

    protected function person(string $role): User
    {
        $user = User::factory()->create(['email' => $role.'-'.Str::lower(Str::random(8)).'@analytics.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    protected function allow(User $user, string $permission): void
    {
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id');
        DB::table('platform_user_permissions')->insertOrIgnore([
            'user_id' => $user->id, 'permission_id' => $id,
            'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function analyticsFor(User $user, ?string $period = null): TestResponse
    {
        $this->signInVerified($user);

        return $this->getJson('/api/platform/dashboard/analytics'.($period === null ? '' : '?period='.$period));
    }
}
