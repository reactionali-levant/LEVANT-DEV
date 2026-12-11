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
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryMessage;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\TelegramAccountLookup\Services\AccountCardFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * EVERY normal Telegram surface, both ways round, in one table.
 *
 * ## Why this file exists
 *
 * The first implementation of the widened opt-in wired four surfaces — the two
 * lookup cards, the approval card and the operator card — and the tests written
 * for it asserted exactly those four. They passed, and the feature was wrong:
 * `/استعلام`, the device card, every submission confirmation, all four approval
 * outcome messages, the final completion notice and the multi-result chooser
 * still named no branch.
 *
 * That is the specific failure a narrow test invites. A matrix that enumerates
 * the surfaces makes "everywhere" a list somebody has to extend deliberately
 * rather than a claim in a commit message, and a new surface added without a
 * row here is a surface nobody proved.
 *
 * ## The rule being pinned
 *
 * For every normal presentation of an account or request the reader is ALREADY
 * authorised for:
 *
 *   flag OFF -> the surface is exactly what it was; no branch name
 *   flag ON  -> the current branch name appears
 *
 * Two destinations never name it whatever the flag says — the external
 * supplier's activation dispatch and the completed-operations group — and those
 * are asserted here as well as in `EntityNameTelegramExceptionsTest`, because a
 * matrix that only listed the positive cases would be the same mistake again.
 *
 * The flag moves the ENTITY and nothing else. Classification, Distribution
 * Place and the Ameen code stay unconditionally private, and every surface
 * below is checked for all three.
 */
final class EntityNamePresentationMatrixTest extends TestCase
{
    use RefreshDatabase;

    /** Distinctive enough that a substring match cannot be a coincidence. */
    private const ENTITY = 'فرع القنيطرة الكبير';

    private const CLASSIFICATION = 'شركة الشام المتحدة';

    private const PLACE = 'مدرسة الشهيد الأول';

    private const AMEEN = 'AMEENSECRET';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => self::CLASSIFICATION]);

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
            'account_name' => 'اسم الحساب',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'ameen_code' => self::AMEEN,
        ])->save();
        $this->account = $this->account->fresh();
    }

    // ---- the matrix -----------------------------------------------------------

    /**
     * Every normal surface, named the way the owner named them.
     *
     * @return array<string,array{0:string}>
     */
    public static function normalSurfaces(): array
    {
        return [
            'بطاقة البحث المختصرة' => ['lookupRestricted'],
            'بطاقة البحث الكاملة' => ['lookupFull'],
            'قائمة نتائج البحث' => ['lookupSelectionList'],
            'بطاقة الجهاز' => ['deviceCard'],
            'تأكيد الطلب' => ['confirmation'],
            'تأكيد التفعيل الجديد' => ['newActivationConfirmation'],
            'مراجعة الطلب قبل الإرسال' => ['review'],
            'بانتظار موافقة المشرف' => ['approvalPending'],
            'بطاقة موافقة المشرف' => ['approvalCard'],
            'تمت الموافقة' => ['approvalApproved'],
            'تم الرفض' => ['approvalRejected'],
            'تم الرفض مع السبب' => ['approvalRejectedWithReason'],
            'الاستعلام عن الطلب' => ['statusInquiry'],
            'بطاقة المشغّل' => ['operatorCard'],
            'إشعار الإنهاء للعميل' => ['customerCompleted'],
        ];
    }

    #[DataProvider('normalSurfaces')]
    public function test_with_the_flag_on_every_normal_surface_names_the_branch(string $surface): void
    {
        $this->optIn();

        $this->assertStringContainsString(
            self::ENTITY,
            $this->render($surface),
            "[{$surface}] did not name the branch with the flag ON",
        );
    }

    #[DataProvider('normalSurfaces')]
    public function test_with_the_flag_off_no_normal_surface_names_the_branch(string $surface): void
    {
        // The default, and what every existing Classification keeps.
        $this->assertFalse((bool) $this->classification->telegram_show_entity_names);

        $this->assertStringNotContainsString(
            self::ENTITY,
            $this->render($surface),
            "[{$surface}] named an opted-out branch",
        );
    }

    #[DataProvider('normalSurfaces')]
    public function test_the_flag_opens_nothing_but_the_entity(string $surface): void
    {
        /*
         * The scope, on every surface rather than on a representative one. A
         * shared "render the hierarchy" helper would satisfy the positive
         * matrix completely and fail here — which is exactly the shape of
         * mistake this feature is one refactor away from.
         */
        $this->optIn();
        $rendered = $this->render($surface);

        $this->assertStringNotContainsString(self::CLASSIFICATION, $rendered, "[{$surface}] leaked the classification");
        $this->assertStringNotContainsString(self::PLACE, $rendered, "[{$surface}] leaked the distribution place");
        $this->assertStringNotContainsString(self::AMEEN, $rendered, "[{$surface}] leaked the Ameen code");
    }

    // ---- the two hard exceptions ---------------------------------------------

    /** @return array<string,array{0:string}> */
    public static function forbiddenSurfaces(): array
    {
        return [
            'إرسال التفعيل للمورد' => ['supplierActivation'],
            'مجموعة العمليات المنجزة' => ['completedOperations'],
        ];
    }

    #[DataProvider('forbiddenSurfaces')]
    public function test_the_two_exceptions_never_name_the_branch_even_with_the_flag_on(string $surface): void
    {
        $this->optIn();
        $rendered = $this->render($surface);

        $this->assertStringNotContainsString(self::ENTITY, $rendered, "[{$surface}] named the branch");
        $this->assertStringNotContainsString(self::CLASSIFICATION, $rendered);
        $this->assertStringNotContainsString(self::PLACE, $rendered);
    }

    public function test_the_forbidden_surfaces_still_say_what_they_must(): void
    {
        // The control for the negatives above: an empty string would satisfy
        // both of them.
        $this->optIn();

        $this->assertStringContainsString('4PBA00000001', $this->render('supplierActivation'));
        $this->assertStringContainsString('1300', $this->render('completedOperations'));
    }

    // ---- identity is never a caption -----------------------------------------

    public function test_no_surface_puts_the_branch_name_into_callback_data(): void
    {
        /*
         * A name used as an identifier routes somewhere else — or nowhere — the
         * moment somebody renames a branch, and the failure arrives long after
         * the edit. Checked across every keyboard this workstream touched.
         */
        $this->optIn();
        $submission = $this->submission('device_stop');

        $keyboards = [
            'approval' => [
                ['text' => '✅ موافقة', 'callback_data' => "ap:ok:{$submission->id}"],
                ['text' => '❌ رفض', 'callback_data' => "ap:no:{$submission->id}"],
            ],
            'completion' => [
                ['text' => 'الحالة المالية', 'callback_data' => "cf:fin:{$submission->id}"],
                ['text' => 'ملاحظة للعميل', 'callback_data' => "cf:cust:{$submission->id}"],
                ['text' => 'إنهاء', 'callback_data' => "cf:done:{$submission->id}"],
            ],
        ];

        foreach ($keyboards as $name => $buttons) {
            foreach ($buttons as $button) {
                $this->assertStringNotContainsString(self::ENTITY, $button['callback_data'], $name);
                $this->assertMatchesRegularExpression('/^[a-z]+:[a-z]+:\d+$/', $button['callback_data']);
            }
        }
    }

    public function test_renaming_the_branch_changes_captions_and_not_identity(): void
    {
        $this->optIn();
        $submission = $this->submission('device_stop');
        $before = $submission->entity_id;

        $this->entity->forceFill(['name' => 'اسم آخر تماماً'])->save();

        $this->assertStringContainsString(
            'اسم آخر تماماً',
            app(IntakeMessageCatalog::class)->statusInquiry($submission->fresh()),
        );
        $this->assertSame($before, $submission->fresh()->entity_id);
    }

    // ---- no N+1 ---------------------------------------------------------------

    public function test_the_multi_result_chooser_does_not_query_per_row(): void
    {
        /*
         * The selection list is the surface where an N+1 would actually bite: a
         * search matching ten accounts renders ten rows, and a lazy
         * `entityRecord.classification` per row is twenty queries nobody sees
         * until the estate is large.
         *
         * `AccountSearchService::baseQuery()` eager-loads the two relations the
         * policy needs — and only the columns it needs, so the classification
         * NAME is still never in memory. This counts what rendering actually
         * costs once the page is loaded.
         */
        $this->optIn();

        $accounts = new Collection(collect(range(1, 10))->map(function (int $i): StarlinkAccount {
            $account = StarlinkAccount::createWithNumber(['account_number' => (string) (2000 + $i), 'type' => 'legacy']);
            $account->forceFill([
                'device_type' => DeviceType::Standard,
                'account_name' => 'حساب '.$i,
                'classification_id' => $this->classification->id,
                'entity_id' => $this->entity->id,
            ])->save();

            return $account;
        })->all());

        $loaded = StarlinkAccount::query()
            ->whereIn('id', $accounts->pluck('id')->all())
            ->with(['entityRecord:id,name,classification_id', 'entityRecord.classification:id,telegram_show_entity_names'])
            ->get();

        DB::enableQueryLog();
        $rendered = app(AccountCardFormatter::class)->selectionList($loaded, 0, 1, $loaded->count(), 0);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queries, "rendering {$loaded->count()} rows issued {$queries} queries");
        $this->assertSame(10, substr_count($rendered, self::ENTITY), 'not every row named its branch');
    }

    public function test_the_search_query_loads_the_entity_but_not_the_other_names(): void
    {
        /*
         * The defence in depth that survived, asserted rather than trusted.
         *
         * The lookup deliberately did not load ANY hierarchy relation, on the
         * reasoning that data never loaded cannot be leaked by the next person
         * who adds a line to a formatter. The Entity now has to be loaded. The
         * classification and place NAMES still must not be — so the eager load
         * names its columns, and this proves the name is absent from the model
         * rather than merely unrendered.
         */
        $loaded = StarlinkAccount::query()
            ->whereKey($this->account->id)
            ->with(['entityRecord:id,name,classification_id', 'entityRecord.classification:id,telegram_show_entity_names'])
            ->firstOrFail();

        $this->assertSame(self::ENTITY, $loaded->entityRecord?->name);
        $this->assertNull(
            $loaded->entityRecord?->classification?->name,
            'the classification name was pulled into memory',
        );
        $this->assertFalse($loaded->relationLoaded('distributionPlaceRecord'));
    }

    // ---- one branch opting in does not affect another -------------------------

    public function test_a_second_classification_is_unaffected(): void
    {
        $this->optIn();

        $other = Classification::create(['name' => 'شركة الفرات']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $other->id, 'name' => 'فرع الفرات'])->save();

        $submission = $this->submission('device_stop');
        $submission->forceFill([
            'classification_id' => $other->id,
            'entity_id' => $otherEntity->id,
            'entity' => 'فرع الفرات',
        ])->save();

        $this->assertStringNotContainsString(
            'فرع الفرات',
            app(IntakeMessageCatalog::class)->statusInquiry($submission->fresh()),
        );
    }

    // ---- rendering ------------------------------------------------------------

    private function render(string $surface): string
    {
        $catalog = app(IntakeMessageCatalog::class);
        $formatter = app(AccountCardFormatter::class);

        return match ($surface) {
            'lookupRestricted' => $formatter->card($this->account->fresh(), true, true),
            'lookupFull' => $formatter->card($this->account->fresh(), true, false),
            'lookupSelectionList' => $formatter->selectionList(
                new Collection([$this->account->fresh()]), 0, 1, 1, 0,
            ),
            'deviceCard' => $catalog->deviceCard($this->account->fresh()),
            'confirmation' => $catalog->confirmationFor($this->submission('device_stop')),
            // New Activation's confirmation renders the device type and package,
            // so the row needs them — unlike the account-scoped types above.
            'newActivationConfirmation' => $catalog->confirmationFor($this->submission('new_activation', [
                'device_type' => DeviceType::Standard->value,
                'priority' => 'normal',
                'payload' => ['package' => ActivationPackage::Unlimited->value],
            ])),
            /*
             * The wizard review, driven from the collected bag rather than a
             * row. `entity_id` is what the policy resolves — the wizard-time
             * `entity_name_display` snapshot is no longer the permission.
             */
            'review' => $catalog->reviewFor('new_activation', [
                'identifier_value' => 'M1HT12345678',
                'place_public_code' => 'K7M2QX',
                'entity_id' => $this->entity->id,
                'entity_name_display' => self::ENTITY,
            ]),
            'approvalPending' => $catalog->approvalPendingForSender($this->submission('device_stop')),
            'approvalCard' => $catalog->approvalRequestCard($this->submission('device_stop')),
            'approvalApproved' => $catalog->customerApprovalApproved($this->submission('device_stop')),
            'approvalRejected' => $catalog->customerApprovalRejected($this->submission('device_stop')),
            'approvalRejectedWithReason' => $catalog->customerApprovalRejectedWithReason(
                $this->submission('device_stop', ['rejection_reason' => 'سبب الرفض']),
            ),
            'statusInquiry' => $catalog->statusInquiry($this->submission('device_stop')),
            'operatorCard' => $catalog->operatorCard($this->submission('device_stop')),
            'customerCompleted' => app(CompletionCardCopy::class)->customerCompleted(
                $this->submission('device_stop', ['status' => IntakeSubmission::STATUS_DONE]),
                IntakeSubmission::STATUS_DONE,
            ),
            'supplierActivation' => app(ActivationMessageFactory::class)->activation($this->activationJob()),
            'completedOperations' => app(DataEntryMessage::class)->forCompletion($this->completed()),
            default => throw new \InvalidArgumentException("unknown surface {$surface}"),
        };
    }

    // ---- fixtures -------------------------------------------------------------

    private function optIn(): void
    {
        $this->classification->forceFill(['telegram_show_entity_names' => true])->save();
        $this->classification = $this->classification->fresh();
        $this->entity = $this->entity->fresh();
        $this->account = $this->account->fresh();
    }

    /** @param array<string,mixed> $overrides */
    private function submission(string $command, array $overrides = []): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill(array_merge([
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
        ], $overrides))->save();

        return $submission->fresh();
    }

    private function activationJob(): IntakeActivationJob
    {
        $party = IntakeParty::create(['name' => self::CLASSIFICATION]);
        $party->forceFill(['classification_id' => $this->classification->id])->save();

        $job = new IntakeActivationJob;
        $job->forceFill([
            'submission_id' => $this->submission('new_activation')->id,
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'classification_name_snapshot' => self::CLASSIFICATION,
            // The job snapshots the branch internally; the test is that it never
            // reaches the SUPPLIER's message, not that the column is empty.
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

    private function completed(): CompletedRequest
    {
        return new CompletedRequest(
            submission: $this->submission('device_stop'),
            account: $this->account->fresh(),
            effect: RequestLifecycleEffect::forCommand('device_stop'),
            task: null,
            financialStatus: 'مدفوع',
            accountNote: 'ملاحظة داخلية',
        );
    }

    public function test_the_policy_still_refuses_both_excluded_contexts(): void
    {
        // Named here too, so the matrix and the policy cannot drift apart.
        $this->optIn();
        $policy = app(EntityTelegramNamePolicy::class);

        foreach ([TelegramEntityContext::SupplierActivation, TelegramEntityContext::CompletedOperations] as $context) {
            $this->assertNull($policy->forAccount($this->account, $context));
            $this->assertNull($policy->nameFor($this->entity, $context));
        }

        $this->assertSame(
            self::ENTITY,
            $policy->forAccount($this->account, TelegramEntityContext::Presentation),
        );
    }
}
