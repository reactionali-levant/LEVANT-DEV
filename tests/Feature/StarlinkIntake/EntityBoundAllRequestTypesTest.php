<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\RequestDestinationMode;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class EntityBoundAllRequestTypesTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private User $sender;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private StarlinkAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        $this->fakeIntakeTelegram();

        $this->classification = Classification::create(['name' => 'التصنيف الأول']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'الجهة الأولى',
        ])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'المكان الأول'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $this->sender = User::factory()->create();
        $this->sender->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => '700100',
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->sender->id,
            'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $this->sender->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'telegram_id' => '700100',
            'label' => 'مرسل الاختبار',
            'is_active' => true,
        ])->save();

        $this->account = (new StarlinkAccount)->forceFill(['account_number' => '1300', 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'service_status' => 'suspended',
            'is_active' => true,
            // A plan `plan_change` can name; filing it changes none of it.
            'financial_value_amount' => '65.00',
        ])->save();
    }

    public static function existingTypes(): array
    {
        return [
            ['fault'],
            ['password_change'],
            ['device_stop'],
            ['device_temporary_stop'],
            ['stopped_device_reactivation'],
            ['plan_change'],
        ];
    }

    public function test_the_registry_is_the_canonical_destination_policy(): void
    {
        $registry = app(CommandRegistry::class);
        $this->assertSame(RequestDestinationMode::NewDestination, $registry->destinationModeFor('new_activation'));
        foreach (self::existingTypes() as [$type]) {
            $this->assertSame(RequestDestinationMode::ExistingAccount, $registry->destinationModeFor($type));
            $this->assertTrue($registry->isAccountScoped($type));
            $this->assertFalse($registry->requiresDestinationRouting($type));
        }
    }

    #[DataProvider('existingTypes')]
    public function test_every_existing_account_type_uses_the_accounts_exact_hierarchy(string $type): void
    {
        $before = $this->account->only(['service_status', 'is_active', 'classification_id', 'entity_id', 'distribution_place_id']);
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->sender)['identity'];

        $result = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            $type,
            $this->answers($type, '1300'),
            'FORGED',
            999999,
            SenderRequestSubmissionService::SOURCE_WEB,
            entityId: 999999,
        );

        $this->assertNull($result['error']);
        $submission = $result['submission'];
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertSame($this->place->id, $submission->distribution_place_id);
        $this->assertSame('account_number', $submission->identifier_type);
        $this->assertSame($before, $this->account->fresh()->only(array_keys($before)));
    }

    /**
     * «رقم الكتاب» belongs to New Activation alone.
     *
     * Even with the Classification asking it and the answers carrying one,
     * every other request type is stored `not_asked` — the question has no
     * place in a stop, a fault, a reactivation or a plan change.
     */
    #[DataProvider('existingTypes')]
    public function test_no_other_request_type_carries_a_book_number(string $type): void
    {
        $this->classification->forceFill(['new_activation_book_number_enabled' => true])->save();
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->sender)['identity'];

        $result = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            $type,
            $this->answers($type, '1300') + ['book_number_status' => 'provided', 'book_number' => '0012/A-26'],
            '',
            null,
            SenderRequestSubmissionService::SOURCE_WEB,
        );

        $this->assertNull($result['error']);
        $this->assertSame('not_asked', $result['submission']->book_number_status);
        $this->assertNull($result['submission']->book_number);
    }

    public function test_shared_place_preserves_the_entity_stored_on_the_account(): void
    {
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة مشتركة'])->save();
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $other->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->sender->id,
            'scope_key' => 'e:'.$other->id,
            'entity_id' => $other->id,
            'granted_at' => now(),
        ])->save();

        $submission = $this->submit('fault', '1300');
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertNotSame($other->id, $submission->entity_id);
    }

    public function test_partial_and_unknown_account_numbers_share_the_safe_failure(): void
    {
        /*
         * The rule is unchanged and the constant is not.
         *
         * This asserted `ERR_PLACE_UNAVAILABLE`, which the account path used to
         * borrow from the routed path. Sharing one code let the Telegram
         * confirm handler answer an account refusal with "check the
         * six-character code on the «جهتي» page" — a flow `/fault` is never in.
         * The account family now returns `ERR_ACCOUNT_UNAVAILABLE` so the
         * caller can word the refusal in the terms the request was made in.
         *
         * What this test is actually about survives untouched: a partial match
         * and an unknown number must be **indistinguishable**, or the number
         * space can be walked from one valid account. That is asserted on the
         * next line and matters more than the constant's name.
         */
        $partial = $this->submitResult('fault', '300');
        $unknown = $this->submitResult('fault', '9999');
        $this->assertSame(SenderRequestSubmissionService::ERR_ACCOUNT_UNAVAILABLE, $partial['error']);
        $this->assertSame($partial['error'], $unknown['error']);
        $this->assertDatabaseCount('intake_submissions', 0);
    }

    public function test_an_out_of_scope_account_is_indistinguishable_from_unknown(): void
    {
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة خارجية'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'مكان خارجي'])->save();
        $account = (new StarlinkAccount)->forceFill(['account_number' => '1400', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $foreignEntity->id,
            'distribution_place_id' => $foreignPlace->id,
            'is_active' => true,
        ])->save();

        $this->assertSame(
            $this->submitResult('fault', '9999')['error'],
            $this->submitResult('fault', '1400')['error'],
        );
    }

    public function test_web_rejects_independent_destination_fields_for_existing_accounts(): void
    {
        $this->actingAs($this->sender);
        $twoFactor = app(TwoFactorService::class);
        $setup = $twoFactor->beginSetup($this->sender);
        $twoFactor->confirmSetup($this->sender, $this->totpCodeFor($setup['secret']));
        $this->withSession(['2fa_verified_at' => time()]);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault',
            'identifier_value' => '1300',
            'priority' => 'normal',
            'problem' => 'لا يوجد اتصال',
            'public_code' => $this->place->fresh()->public_code,
            'entity_id' => $this->entity->id,
        ])->assertUnprocessable();
    }

    /** @return array<string,mixed> */
    private function answers(string $type, string $number): array
    {
        return [
            'identifier_type' => 'account_number',
            'identifier_value' => $number,
            'device_type' => 'standard',
            'priority' => 'normal',
            'payload' => $type === 'fault' ? ['problem' => 'لا يوجد اتصال'] : [],
        ];
    }

    private function submit(string $type, string $number): IntakeSubmission
    {
        return $this->submitResult($type, $number)['submission'];
    }

    /** @return array{submission:?IntakeSubmission,error:?string} */
    private function submitResult(string $type, string $number): array
    {
        $identity = app(RequestInitiatorResolver::class)->fromUser($this->sender)['identity'];

        return app(SenderRequestSubmissionService::class)->submit(
            $identity,
            $type,
            $this->answers($type, $number),
            null,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
        );
    }
}
