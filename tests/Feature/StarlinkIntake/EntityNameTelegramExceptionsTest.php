<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationMessageFactory;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletedRequest;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryMessage;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `telegram_show_entity_names` is an opt-in with exactly two destinations it
 * can never reach.
 *
 * ## The rule
 *
 * When a Classification turns the flag on, its Entity is named wherever
 * Telegram presents it to somebody the scope system has already authorised for
 * the account or the request — the lookup card, the operator card, the
 * supervisor's approval card, a requester's own confirmation.
 *
 * Two destinations are excluded outright, and the reason is the AUDIENCE:
 *
 *  - **the supplier's activation dispatch**, because the recipient is a third
 *    party outside the company. The owner opting in is a decision about their
 *    own staff seeing their own branch names, and it says nothing about a
 *    vendor;
 *  - **the completed-operations group**, because it is a broad operational
 *    topic rather than a message addressed to one authorised person. A name
 *    there reaches readers nobody checked.
 *
 * ## Why these tests exist as negatives
 *
 * The exceptions hold structurally: neither surface calls
 * `EntityTelegramNamePolicy` and neither resolves a branch. That is exactly why
 * they need pinning. A structural guarantee is one refactor away from being
 * lost — a shared formatter, a "just add the hierarchy line" convenience — and
 * the loss would be invisible, because the messages would still look correct to
 * anybody who was allowed to read them.
 *
 * Every test here runs with the flag ON. With it off they would pass against a
 * completely broken implementation.
 */
final class EntityNameTelegramExceptionsTest extends TestCase
{
    use RefreshDatabase;

    /** Distinctive enough that a substring match cannot be a coincidence. */
    private const ENTITY = 'فرع القنيطرة الكبير';

    private const CLASSIFICATION = 'شركة الشام المتحدة';

    private const PLACE = 'مدرسة الشهيد الأول';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        // ON for every test in this file. The exceptions are only meaningful
        // against a Classification that opted in.
        $this->classification = Classification::create(['name' => self::CLASSIFICATION]);
        $this->classification->forceFill(['telegram_show_entity_names' => true])->save();

        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => self::ENTITY,
        ])->save();

        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => self::PLACE])->save();

        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();

        $this->account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->save();
        $this->account = $this->account->fresh();
    }

    // ---- exception 1: the supplier ------------------------------------------

    public function test_the_supplier_activation_dispatch_carries_no_entity_name(): void
    {
        $message = app(ActivationMessageFactory::class)->activation($this->activationJob());

        $this->assertStringNotContainsString(self::ENTITY, $message, 'the supplier was told the branch');
    }

    public function test_the_supplier_activation_dispatch_carries_no_classification_or_place_either(): void
    {
        // The unconditional rule, beside the conditional one. Relaxing the
        // Entity must not be mistaken for relaxing the hierarchy.
        $message = app(ActivationMessageFactory::class)->activation($this->activationJob());

        $this->assertStringNotContainsString(self::CLASSIFICATION, $message);
        $this->assertStringNotContainsString(self::PLACE, $message);
    }

    // ---- exception 2: the completed-operations group ------------------------

    /** @return array<string,array{0:string}> */
    public static function completedOperations(): array
    {
        return [
            'إيقاف' => [RequestLifecycleEffect::OPERATION_STOP],
            'إيقاف مؤقت' => [RequestLifecycleEffect::OPERATION_TEMPORARY_STOP],
            'إعادة تفعيل' => [RequestLifecycleEffect::OPERATION_REACTIVATION],
        ];
    }

    #[DataProvider('completedOperations')]
    public function test_the_completed_operations_message_carries_no_entity_name(string $command): void
    {
        $message = app(DataEntryMessage::class)->forCompletion($this->completed($command));

        $this->assertStringNotContainsString(self::ENTITY, $message, 'the operations group was told the branch');
    }

    #[DataProvider('completedOperations')]
    public function test_the_completed_operations_message_carries_no_classification_or_place(string $command): void
    {
        $message = app(DataEntryMessage::class)->forCompletion($this->completed($command));

        $this->assertStringNotContainsString(self::CLASSIFICATION, $message);
        $this->assertStringNotContainsString(self::PLACE, $message);
    }

    public function test_the_completed_operations_message_still_says_what_it_must(): void
    {
        /*
         * The control. Every assertion above is a `assertStringNotContains`, and
         * a formatter returning an empty string would satisfy all of them — so
         * this pins that the message still carries the two things Data Entry
         * actually needs.
         */
        $message = app(DataEntryMessage::class)->forCompletion(
            $this->completed(RequestLifecycleEffect::OPERATION_STOP),
        );

        $this->assertStringContainsString('1300', $message, 'the account number left the message');
        $this->assertStringContainsString('إيقاف الجهاز', $message, 'the operation left the message');
    }

    // ---- the policy itself ---------------------------------------------------

    public function test_the_policy_refuses_both_excluded_destinations_outright(): void
    {
        /*
         * Asserted at the policy rather than only through the two surfaces,
         * because a THIRD surface writing to either destination later must
         * inherit the refusal without anybody remembering this file.
         */
        $policy = app(EntityTelegramNamePolicy::class);

        foreach ([TelegramEntityContext::SupplierActivation, TelegramEntityContext::CompletedOperations] as $context) {
            $this->assertFalse($context->honoursClassificationSetting());
            $this->assertFalse($policy->allows($this->classification, $context));
            $this->assertNull($policy->nameFor($this->entity, $context));
            $this->assertNull($policy->nameFrom($this->classification, self::ENTITY, $context));
        }
    }

    public function test_the_policy_allows_an_ordinary_telegram_surface(): void
    {
        // The control for the test above: a policy that refused everything
        // would satisfy it completely.
        $policy = app(EntityTelegramNamePolicy::class);

        $this->assertTrue($policy->allows($this->classification, TelegramEntityContext::Presentation));
        $this->assertSame(self::ENTITY, $policy->nameFor($this->entity, TelegramEntityContext::Presentation));
    }

    public function test_the_policy_reads_the_current_setting_and_not_a_snapshot(): void
    {
        /*
         * Turning the flag OFF must stop showing names immediately, including
         * on a request filed while it was on. The snapshot supplies the string
         * and never the permission — a stored `entity_name_display` read as an
         * authorisation would have made the setting retroactively unrevokable.
         */
        $policy = app(EntityTelegramNamePolicy::class);

        $this->assertSame(
            self::ENTITY,
            $policy->nameFrom($this->classification, self::ENTITY, TelegramEntityContext::Presentation),
        );

        $this->classification->forceFill(['telegram_show_entity_names' => false])->save();

        $this->assertNull(
            $policy->nameFrom($this->classification->fresh(), self::ENTITY, TelegramEntityContext::Presentation),
            'a historical snapshot outlived the setting that permitted it',
        );
    }

    public function test_the_policy_has_no_way_to_answer_for_a_classification_or_a_place(): void
    {
        /*
         * The scope of the opt-in, checked structurally. The flag affects the
         * Entity and nothing else, and the defect to catch is a future
         * parameter — a `$level`, a `$field` — that would let a caller ask the
         * same object about a Classification name. There is no such method, and
         * this fails if one appears.
         */
        $methods = array_map(
            fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(EntityTelegramNamePolicy::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        sort($methods);

        /*
         * `forAccount` joined the list when the opt-in was extended to every
         * normal surface: the lookup cards, the selection list and the device
         * card all need the same account -> branch resolution, and three copies
         * of it is three chances to differ.
         *
         * The POINT of the assertion is unchanged and is why it is a whitelist
         * rather than a count: every name here answers about an ENTITY. Nothing
         * answers about a Classification or a Distribution Place, and a method
         * that did would have to be added to this line to pass.
         */
        $this->assertSame(['allows', 'forAccount', 'nameFor', 'nameFrom'], $methods);

        foreach ($methods as $method) {
            $this->assertStringNotContainsStringIgnoringCase('classification', $method);
            $this->assertStringNotContainsStringIgnoringCase('place', $method);
        }
    }

    // ---- fixtures -------------------------------------------------------------

    private function activationJob(): IntakeActivationJob
    {
        $submission = $this->submission('new_activation');

        $party = IntakeParty::create(['name' => self::CLASSIFICATION]);
        $party->forceFill(['classification_id' => $this->classification->id])->save();

        $job = new IntakeActivationJob;
        $job->forceFill([
            'submission_id' => $submission->id,
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'classification_name_snapshot' => self::CLASSIFICATION,
            // The job snapshots the branch on purpose — the activation workflow
            // needs it internally. The test is that it never reaches the
            // SUPPLIER's message, not that the column is empty.
            'entity' => self::ENTITY,
            'distribution_place' => self::PLACE,
            'customer_name' => 'عميل',
            'attempt_number' => 1,
            'identifier_type' => 'serial_number',
            'identifier_value' => '4PBA00000001',
            'package' => ActivationPackage::Unlimited,
            'device_type' => DeviceType::Standard->value,
            'status' => ActivationStatus::Pending,
            'starlink_account_id' => $this->account->id,
        ])->save();

        return $job->fresh();
    }

    private function completed(string $command): CompletedRequest
    {
        return new CompletedRequest(
            submission: $this->submission($command),
            account: $this->account,
            effect: RequestLifecycleEffect::forCommand($command),
            task: null,
            financialStatus: 'مدفوع',
            accountNote: 'ملاحظة داخلية للمحاسبة',
        );
    }

    private function submission(string $command): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => strtoupper(substr(md5($command.microtime()), 0, 8)),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '900100',
            'sender_label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'entity' => self::ENTITY,
            'distribution_place' => self::PLACE,
            'party_name_snapshot' => self::CLASSIFICATION,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ])->save();

        return $submission->fresh();
    }

    /** Available to the sibling display test file through the container. */
    private function catalog(): IntakeMessageCatalog
    {
        return app(IntakeMessageCatalog::class);
    }
}
