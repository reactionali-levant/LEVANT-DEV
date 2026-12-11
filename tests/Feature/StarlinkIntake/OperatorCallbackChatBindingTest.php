<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An active Operator's buttons answer only the chat that is its user's NOW.
 *
 * Relinking a user's Telegram moved `users.telegram_chat_id` and left
 * `intake_operators.telegram_id` where it was, and every Operator callback
 * authorised on the latter alone, so an old phone went on completing,
 * converting and handing requests to the supplier. The first fix accepted a
 * user with NO chat as well, to spare Operators whose user was never linked —
 * which kept the old phone working after an explicit unlink, because the
 * Operator was outside `IntakeIdentityLinkGuard`.
 *
 * One invariant now, the one Senders and Supervisors keep too: an active
 * Operator row agrees with its user's chat. The callback requires it; relinking
 * or unlinking the user on any page moves the row with it (2026-10-16 — it
 * used to be refused, and production ended with a row deleted and re-added by
 * hand). And the row's chat is never a value of its own (2026-10-17): the
 * Operator page names only the user, the row copies the chat that user holds,
 * and no Operator endpoint takes a `telegram_id` — the Users page is the only
 * place a person's chat is written.
 */
final class OperatorCallbackChatBindingTest extends TestCase
{
    use EmailUsedFixtures;
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private const OPERATORS = '/api/platform/admin/intake/operators';

    public function test_the_operators_current_chat_finishes_a_request(): void
    {
        [, $request] = $this->operatorWithRequest();

        $this->finish('710', $request);

        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
    }

    /**
     * Was: refused, so the phone change went through the Operator page — and
     * in production a relinked user's Operator row kept the old phone until
     * it was deleted and re-added. The row moves with its user now
     * (2026-10-16): relinked, only the new phone finishes; unlinked, neither.
     */
    public function test_relinking_the_user_moves_an_active_operator_with_it(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $links = app(TelegramLinkService::class);
        $admin = User::factory()->create(['is_admin' => true]);

        $links->link($admin, $operator->user, '711');
        $this->assertSame('711', $operator->fresh()->telegram_id);
        $this->assertTrue((bool) $operator->fresh()->is_active, 'the Operator was taken off the rota');

        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old phone finished it');
        $this->finish('711', $request);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status, 'control: the new phone works');
    }

    public function test_unlinking_the_user_leaves_no_phone_answering_as_the_operator(): void
    {
        [$operator, $request] = $this->operatorWithRequest();

        app(TelegramLinkService::class)->unlink(User::factory()->create(['is_admin' => true]), $operator->user);

        $this->assertSame('pending:'.$operator->user_id, $operator->fresh()->telegram_id);
        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old phone finished it');
    }

    /**
     * Was: off the rota, relink the user, rebind the row here, back on. The
     * rebind is gone with the Operator's own chat (2026-10-17): the phone
     * change is the relink, and the Operator page only shows where it landed.
     */
    public function test_after_a_phone_change_the_old_chat_fails_and_the_new_one_works(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $this->freshAdmin();

        app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $operator->user, '711');
        $this->getJson(self::OPERATORS)->assertOk()
            ->assertJsonPath('operators.0.telegram_id', '711')
            ->assertJsonPath('operators.0.telegram_state', 'linked')
            ->assertJsonPath('operators.0.is_active', true);

        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old phone finished it');
        $this->assertSame([], $this->telegram->renderedTexts(self::SENDER), 'the requester was told of a completion');

        $this->finish('711', $request);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status, 'control: the new phone works');
    }

    /** @return array<string,array{0:?string}> */
    public static function chatsTheUserMovedTo(): array
    {
        return ['relinked' => ['711'], 'unlinked' => [null]];
    }

    /**
     * Was: relinked or unlinked while off the rota, the row kept the old chat
     * and reactivation was refused as `telegram_conflict`. The row follows its
     * user now, so reactivation agrees — and the old phone still finishes
     * nothing: the row answers to the user's new chat, or to none at all.
     */
    #[DataProvider('chatsTheUserMovedTo')]
    public function test_a_row_reactivated_after_its_user_moved_answers_only_where_the_user_is(?string $newChat): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $this->freshAdmin();

        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
        $links = app(TelegramLinkService::class);
        $admin = User::factory()->create(['is_admin' => true]);
        $newChat === null ? $links->unlink($admin, $operator->user) : $links->link($admin, $operator->user, $newChat);

        // Agrees either way — unlinked, row and user both hold no chat — so it
        // goes back on the rota; it is reachable only where its user is.
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => true])->assertOk();
        $this->assertSame($newChat ?? 'pending:'.$operator->user_id, $operator->fresh()->telegram_id);

        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old phone finished it');
    }

    /**
     * Rows written before the guard covered Operators: active, and their user
     * on another chat or none. The callback refuses both.
     */
    #[DataProvider('chatsTheUserMovedTo')]
    public function test_a_historically_drifted_operator_is_refused(?string $userChat): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $operator->user->forceFill(['telegram_chat_id' => $userChat])->save();

        $this->finish('710', $request);

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old chat finished it');
    }

    /** The repair for a never-linked user: link it to the row's chat, which the guard allows. */
    public function test_linking_the_user_to_the_rows_chat_restores_a_never_linked_operator(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $operator->user->forceFill(['telegram_chat_id' => null])->save();

        app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $operator->user, '710');
        $this->finish('710', $request);

        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
    }

    /**
     * Was: created only when the typed `telegram_id` was the user's own chat,
     * `telegram_conflict` otherwise. Nothing is typed now: the row copies the
     * user's chat, a user with none is refused by name, and a typed chat —
     * even the right one — is refused rather than ignored.
     */
    public function test_an_operator_is_created_on_the_chat_its_user_holds_and_never_a_typed_one(): void
    {
        $this->freshAdmin();
        $unlinked = User::factory()->create();
        $linked = User::factory()->create(['telegram_chat_id' => '712']);

        $this->postJson(self::OPERATORS, ['user_id' => $unlinked->id])
            ->assertStatus(409)
            ->assertJsonPath('code', 'intake_operator_user_unlinked');
        foreach (['712', '713'] as $typed) {
            $this->postJson(self::OPERATORS, ['user_id' => $linked->id, 'telegram_id' => $typed])
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error')
                ->assertJsonValidationErrors('telegram_id');
        }
        $this->assertSame(0, IntakeOperator::query()->count());
        $this->assertNull($unlinked->fresh()->telegram_chat_id, 'creating an Operator linked the user');

        // The control: only the user named, and the row is on that user's chat.
        $this->postJson(self::OPERATORS, ['user_id' => $linked->id])
            ->assertCreated()
            ->assertJsonPath('operator.telegram_id', '712');
        $this->assertSame('712', IntakeOperator::query()->sole()->telegram_id);
    }

    /** A chat a compatibility identity still answers to is not a second identity for that phone. */
    public function test_an_operator_is_not_created_on_a_chat_another_identity_answers_to(): void
    {
        $this->freshAdmin();
        IntakeSender::create(['telegram_id' => '715', 'label' => 'compat', 'is_active' => true]);
        $user = User::factory()->create(['telegram_chat_id' => '715']);

        $this->postJson(self::OPERATORS, ['user_id' => $user->id])
            ->assertStatus(409)
            ->assertJsonPath('code', 'intake_chat_in_use');
        $this->assertSame(0, IntakeOperator::query()->count());
    }

    /** No Operator endpoint writes a chat: PATCH refuses one by name and moves nothing. */
    public function test_no_operator_endpoint_rebinds_the_chat(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $this->freshAdmin();

        foreach ([['telegram_id' => '719'], ['telegram_id' => '719', 'is_active' => true], ['telegram_id' => '710']] as $body) {
            $this->patchJson(self::OPERATORS."/{$operator->id}", $body)
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error')
                ->assertJsonValidationErrors('telegram_id');
        }

        $this->assertSame('710', $operator->fresh()->telegram_id);
        $this->finish('719', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the typed chat answered as the Operator');
    }

    /** Unlinked, then linked again: the row follows back onto the new chat, and only that one answers. */
    public function test_relinking_after_an_unlink_restores_the_operator_on_the_new_chat(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $links = app(TelegramLinkService::class);
        $admin = User::factory()->create(['is_admin' => true]);

        $links->unlink($admin, $operator->user);
        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'an unlinked Operator answered');

        $links->link($admin, $operator->user->fresh(), '716');
        $this->assertSame('716', $operator->fresh()->telegram_id);
        $this->assertTrue((bool) $operator->fresh()->is_active);

        $this->finish('710', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'the old phone answered after the relink');
        $this->finish('716', $request);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status, 'control: the relinked phone works');
    }

    public function test_another_users_chat_cannot_take_over_an_operator(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $intruder = User::factory()->create(['telegram_chat_id' => '720']);
        $this->freshAdmin();

        // Neither Operator endpoint takes a chat at all.
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['telegram_id' => '720'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telegram_id');
        $this->postJson(self::OPERATORS, ['user_id' => $intruder->id, 'telegram_id' => '710'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telegram_id');
        try {
            app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $intruder, '710');
            $this->fail('another user took the Operator\'s chat');
        } catch (InvalidArgumentException $refused) {
            $this->assertSame(TelegramLinkService::ERR_DUPLICATE, $refused->getMessage());
        }

        $this->assertSame('710', $operator->fresh()->telegram_id);
        $this->finish('720', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    /**
     * A row that drifted before the rows followed their user does not go back
     * on the rota as it is; relinking the user — the one repair — moves the
     * row, and then it does.
     */
    public function test_a_drifted_row_goes_back_on_the_rota_only_after_its_user_is_relinked(): void
    {
        [$operator, $request] = $this->operatorWithRequest();
        $this->freshAdmin();
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
        $operator->user->forceFill(['telegram_chat_id' => '717'])->save();   // drifted, as rows from before were

        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', 'telegram_conflict');
        $this->assertFalse((bool) $operator->fresh()->is_active);

        app(TelegramLinkService::class)->link(User::factory()->create(['is_admin' => true]), $operator->user->fresh(), '717');
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => true])->assertOk();
        $this->assertSame('717', $operator->fresh()->telegram_id);

        // Switching the Operator off released the request (2026-10-22): back
        // on the rota they claim it like anybody else, and only then work it.
        $this->assertNull($request->fresh()->owner_operator_id);
        $this->finish('717', $request);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'an unclaimed request was worked');
        $this->press('717', "cl:{$request->id}");
        $this->assertSame((int) $operator->id, (int) $request->fresh()->owner_operator_id);
        $this->finish('717', $request);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
    }

    /** A change that changes nothing about the chat stays allowed on a row that already disagrees. */
    public function test_an_unrelated_edit_of_a_drifted_row_is_not_refused(): void
    {
        [$operator] = $this->operatorWithRequest();
        $operator->user->forceFill(['telegram_chat_id' => null])->save();
        $this->freshAdmin();

        // Its relay switch was the unrelated edit; relay is not an Operator
        // setting any more (2026-10-16), so taking it off the rota is.
        $this->patchJson(self::OPERATORS."/{$operator->id}", ['is_active' => false])->assertOk();
    }

    /** @return array{0:IntakeOperator,1:IntakeSubmission} */
    private function operatorWithRequest(): array
    {
        $operator = $this->operator('710', [$this->company]);

        $request = IntakeSubmission::create([
            'reference' => 'REQOB001', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '272',
            'holder_name' => 'Ahmad', 'device_type' => 'standard', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $this->company->id, 'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'not_required',
            'owner_operator_id' => $operator->id,
        ]);

        return [$operator->fresh(), $request];
    }

    private function finish(string $chat, IntakeSubmission $request): void
    {
        $this->press($chat, "st:done:{$request->id}:0");
        $this->press($chat, "cf:done:{$request->id}");
    }

    private function press(string $chat, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb'.random_int(1000, 99999),
            'from' => ['id' => (int) $chat],
            'message' => ['message_id' => 555, 'chat' => ['id' => (int) $chat]],
            'data' => $data,
        ]]);
    }
}
