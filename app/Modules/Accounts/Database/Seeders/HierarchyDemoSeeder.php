<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Database\Seeders;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Browser fixtures for the account hierarchy and its intake integration.
 *
 * Builds the awkward cases on purpose — an inactive entity, an inactive place,
 * grants at each of the three levels, an intake party linked to one
 * classification, and both a structured and a pre-hierarchy submission — so the
 * pages can be checked against something other than the happy path.
 *
 * Local only. It creates users with a known password and prints TOTP secrets,
 * which has no business running anywhere else.
 */
final class HierarchyDemoSeeder extends Seeder
{
    private const PASSWORD = 'CorrectHorse99';

    /** @var array<string,Entity> */
    private array $entities = [];

    /** @var array<string,DistributionPlace> */
    private array $places = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('HierarchyDemoSeeder is local-only: it seeds known credentials.');
        }

        [$shams, $furat] = $this->classifications();
        $this->intakeParty($shams);
        $this->users($shams, $furat);

        $this->command?->info('Demo hierarchy seeded. Password for every seeded user: '.self::PASSWORD);
    }

    /** @return array{0:Classification,1:Classification} */
    private function classifications(): array
    {
        $shams = Classification::create(['name' => 'شركة الشام']);
        $furat = Classification::create(['name' => 'شركة الفرات']);

        $muhammad = $this->entity($shams, 'المدير محمد');
        $ahmad = $this->entity($shams, 'المدير أحمد');
        $furatManager = $this->entity($furat, 'مدير الفرات');
        // Deactivated on purpose: it must vanish from every picker and from the
        // bot's list, while its existing accounts stay visible and readable.
        $retired = $this->entity($furat, 'جهة موقوفة', active: false);

        $zuhur = $this->place($muhammad, 'مدرسة الزهور');
        $nur = $this->place($muhammad, 'مدرسة النور');
        $amal = $this->place($ahmad, 'مدرسة الأمل');
        $center = $this->place($furatManager, 'مركز الفرات');
        $this->place($furatManager, 'نقطة موقوفة', active: false);
        $this->place($retired, 'مكان تابع لجهة موقوفة');

        foreach ([['500', $zuhur], ['501', $nur], ['502', $amal], ['M600', $center]] as [$number, $place]) {
            $this->account($number, $place);
        }

        // An imported row whose classification text never matched a record —
        // this is what the "unlinked values" panel is for.
        $pending = StarlinkAccount::createWithNumber(['account_number' => '900']);
        $pending->forceFill([
            'device_type' => 'standard',
            'origin' => 'inventory_import',
            'pending_classification_name' => 'جهة غير مسجلة',
            'pending_classification_hash' => hash('sha256', 'جهة غير مسجلة'),
        ])->save();

        $this->entities = ['shams' => $muhammad, 'ahmad' => $ahmad];
        $this->places = ['zuhur' => $zuhur, 'nur' => $nur];

        return [$shams, $furat];
    }

    private function intakeParty(Classification $shams): void
    {
        $party = IntakeParty::create(['name' => 'جهة استقبال الشام']);
        $party->forceFill(['classification_id' => $shams->id])->save();
        IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل الشام',
            'party_id' => $party->id, 'is_active' => true,
        ]);

        // A party with no classification link: its senders cannot start a new
        // structured request at all. Seeded so the refusal path is testable.
        $open = IntakeParty::create(['name' => 'جهة استقبال عامة']);
        IntakeSender::create([
            'telegram_id' => '700200', 'label' => 'مرسل عام',
            'party_id' => $open->id, 'is_active' => true,
        ]);

        $structured = IntakeSubmission::create([
            'command' => 'new_activation', 'identifier_type' => 'ut',
            'identifier_value' => 'ut00508d06-01c9851c-18cf9437',
            'holder_name' => 'أحمد علي', 'device_type' => 'mini',
            'sender_telegram_id' => '700100', 'sender_label' => 'مرسل الشام',
            'party_id' => $party->id, 'party_name_snapshot' => $party->name,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'priority' => 'normal',
            'classification_id' => $shams->id,
            'entity_id' => $this->entities['shams']->id,
            'distribution_place_id' => $this->places['zuhur']->id,
            'entity' => $this->entities['shams']->name,
            'distribution_place' => $this->places['zuhur']->name,
        ]);

        // Pre-hierarchy submission: text only, no links. The UI must badge it
        // as historical rather than pretend it points at records.
        IntakeSubmission::create([
            'command' => 'new_activation', 'identifier_type' => 'ut',
            'identifier_value' => 'ut00508d06-01c9851c-18cf9438',
            'holder_name' => 'سمير حسن', 'device_type' => 'standard',
            'sender_telegram_id' => '700200', 'sender_label' => 'مرسل عام',
            'party_id' => $open->id, 'party_name_snapshot' => 'تصنيف قديم',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'priority' => 'high',
            'entity' => 'جهة مكتوبة يدوياً',
            'distribution_place' => 'مكان مكتوب يدوياً',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $structured->id, 'attempt_number' => 1,
            'intake_party_id' => $party->id,
            'classification_name_snapshot' => $party->name,
            'device_type' => 'mini', 'package' => 'unlimited',
            'identifier_type' => 'ut', 'identifier_value' => $structured->identifier_value,
            'customer_name' => $structured->holder_name,
            'entity' => $this->entities['shams']->name,
            'distribution_place' => $this->places['zuhur']->name,
            'status' => 'waiting_for_account',
            'classification_id' => $shams->id,
            'entity_id' => $this->entities['shams']->id,
            'distribution_place_id' => $this->places['zuhur']->id,
        ]);
    }

    private function users(Classification $shams, Classification $furat): void
    {
        // One user per grant level, so inheritance can be seen rather than
        // assumed: classification -> everything below it, entity -> its places,
        // place -> that place alone.
        $byClassification = $this->user('classification@company.example');
        $byEntity = $this->user('entity@company.example');
        $byPlace = $this->user('place@company.example');
        $this->user('nogrant@company.example');

        $this->grant($byClassification, ['classification_id' => $shams->id]);
        $this->grant($byEntity, ['entity_id' => $this->entities['ahmad']->id]);
        $this->grant($byPlace, ['distribution_place_id' => $this->places['nur']->id]);

        $billing = $this->user('billing@company.example', 'billing');
        $this->grant($billing, ['classification_id' => $furat->id]);
    }

    private function user(string $email, string $role = 'employee'): User
    {
        $user = User::factory()->create([
            'email' => $email, 'role' => $role,
            'is_admin' => false, 'password' => self::PASSWORD,
        ]);
        $payload = app(TwoFactorService::class)->beginSetup($user);
        $this->command?->line("  {$email}  2FA secret: {$payload['secret']}");

        return $user->fresh();
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + [
            'user_id' => $user->id,
            'granted_at' => now(),
        ])->save();
    }

    private function entity(Classification $classification, string $name, bool $active = true): Entity
    {
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id, 'name' => $name, 'is_active' => $active,
        ])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name, bool $active = true): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name, 'is_active' => $active])->save();

        return $place;
    }

    private function account(string $number, DistributionPlace $place): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard',
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            'service_status' => 'فعال',
            'inventory_service_status' => 'غير فعال',
            'financial_status' => 'مسدد',
            'billing_account' => 'BILL-'.$number,
        ])->save();
    }
}
