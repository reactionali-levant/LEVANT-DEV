<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupSendResult;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * Shared fixtures for the lookup bot tests: a two-branch hierarchy, accounts in
 * each branch, and a capture double for outbound Telegram.
 *
 * No test in this namespace performs a real HTTP request to Telegram. The
 * client is replaced with a recorder in setUp, so a token is never needed and
 * cannot be used even if one were configured.
 */
abstract class LookupTestCase extends TestCase
{
    use WithdrawsGlobalAccountVisibility;

    protected CapturingLookupClient $telegram;

    protected Classification $shams;

    protected Classification $furat;

    protected Entity $muhammad;

    protected Entity $ahmad;

    protected Entity $furatManager;

    protected DistributionPlace $zuhur;

    protected DistributionPlace $nur;

    protected DistributionPlace $amal;

    protected DistributionPlace $center;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('telegram_account_lookup.enabled', true);
        config()->set('telegram_account_lookup.webhook_secret', 'test-secret-not-a-real-one');

        $this->telegram = new CapturingLookupClient;
        $this->app->instance(LookupTelegramClient::class, $this->telegram);

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->furat = Classification::create(['name' => 'شركة الفرات']);

        $this->muhammad = $this->entity($this->shams, 'المدير محمد');
        $this->ahmad = $this->entity($this->shams, 'المدير أحمد');
        $this->furatManager = $this->entity($this->furat, 'مدير الفرات');

        $this->zuhur = $this->place($this->muhammad, 'مدرسة الزهور');
        $this->nur = $this->place($this->muhammad, 'مدرسة النور');
        $this->amal = $this->place($this->ahmad, 'مدرسة الأمل');
        $this->center = $this->place($this->furatManager, 'مركز الفرات');
    }

    /**
     * A user linked to a Telegram chat and holding the two permissions the bot
     * requires. Roles: `employee` gets lookup.use + accounts.view by seed.
     */
    protected function linkedUser(string $chatId, string $email = 'emp@example.test', string $role = User::ROLE_EMPLOYEE): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill(['telegram_chat_id' => $chatId, 'telegram_linked_at' => now()])->save();

        return $user->fresh();
    }

    /** @param array<string,int> $target exactly one of classification_id|entity_id|distribution_place_id */
    protected function grant(User $user, array $target): void
    {
        // An explicit grant means this user is scope-limited; employees are
        // globally visible by role now, so the role permission goes first.
        $this->withdrawGlobalAccountVisibility($user);

        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    /** @param array<string,mixed> $attributes */
    protected function account(string $number, ?DistributionPlace $place, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        // $attributes first: PHP's `+` keeps the LEFT operand's keys, so the
        // caller's overrides must sit on that side or the defaults win.
        $account->forceFill($attributes + [
            'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard',
            'classification_id' => $place?->entity->classification_id,
            'entity_id' => $place?->entity_id,
            'distribution_place_id' => $place?->id,
            'service_status' => 'فعال',
            'inventory_service_status' => 'غير فعال',
            'financial_status' => 'مسدد',
            'billing_account' => 'BILL-'.$number,
            'ameen_code' => 'لا',
        ])->save();

        return $account->fresh();
    }

    /** A fake Telegram update carrying a text message. */
    protected function update(string $chatId, string $text, ?string $updateId = null): array
    {
        return [
            'update_id' => $updateId ?? (string) random_int(1000, 999999),
            'message' => [
                'message_id' => random_int(1, 9999),
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'text' => $text,
            ],
        ];
    }

    protected function entity(Classification $classification, string $name, bool $active = true): Entity
    {
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id, 'name' => $name, 'is_active' => $active,
        ])->save();

        return $entity;
    }

    protected function place(Entity $entity, string $name, bool $active = true): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name, 'is_active' => $active])->save();

        return $place;
    }
}

/**
 * Records what the bot would send. Never touches the network.
 */
final class CapturingLookupClient extends LookupTelegramClient
{
    /** @var list<array{chat_id:string,text:string}> */
    public array $sent = [];

    public ?LookupSendResult $nextResult = null;

    public function __construct() {}

    public function sendMessage(int|string $chatId, string $text): LookupSendResult
    {
        $this->sent[] = ['chat_id' => (string) $chatId, 'text' => $text];

        $result = $this->nextResult ?? LookupSendResult::success(1);
        $this->nextResult = null;

        return $result;
    }

    public function lastText(): string
    {
        return $this->sent === [] ? '' : (string) end($this->sent)['text'];
    }

    public function count(): int
    {
        return count($this->sent);
    }
}
