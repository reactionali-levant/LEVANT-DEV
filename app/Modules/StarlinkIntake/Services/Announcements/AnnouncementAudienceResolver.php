<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Announcements;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Who an audience reaches right now, as the person sending may address it.
 *
 * ## Inside the sender's own reach
 *
 * The Classifications are the ones the sender's account scope covers
 * (`AccountScopeResolver`) — every one for somebody who sees everything. An
 * audience naming one outside that is refused, never narrowed: an
 * announcement is not a way to reach people the sender could not otherwise
 * address. A named user must, for a sender whose scope is limited, hold an
 * Intake identity inside it.
 *
 * ## One message per person
 *
 * The parts are unioned and deduplicated by chat: somebody who is a Sender and
 * named by hand gets one message. They are counted once, under the first part
 * that reached them (Senders, Supervisors, Operators, named users), so the
 * counts add up to the total.
 *
 * ## Reachable, or skipped
 *
 * A recipient is reachable on the chat its person holds now — the same rule
 * the bot answers by: a linked identity only while its user holds that chat,
 * a compatibility identity by its own. Anybody else in the audience — no chat
 * yet, or a row left on a chat its person no longer holds — is kept and
 * counted as skipped, so a send says how many it could not reach. A disabled
 * account is not in the audience at all.
 */
final class AnnouncementAudienceResolver
{
    public function __construct(private readonly AccountScopeResolver $scope) {}

    /** @throws InvalidArgumentException audience_outside_scope */
    public function resolve(User $actor, AnnouncementAudience $audience): ResolvedAnnouncementAudience
    {
        $permitted = $this->scope->assignableClassificationIds($actor);
        if ($audience->classificationIds !== null && $permitted !== null
            && array_diff($audience->classificationIds, $permitted) !== []) {
            throw new InvalidArgumentException('audience_outside_scope');
        }
        $classifications = $audience->classificationIds ?? $permitted;

        $reached = [];
        $skipped = [];
        $add = function (string $type, int $id, ?string $chat) use (&$reached, &$skipped): void {
            if ($chat === null) {
                $skipped["{$type}:{$id}"] ??= ['type' => $type, 'id' => $id, 'chat' => null];

                return;
            }
            $reached[$chat] ??= ['type' => $type, 'id' => $id, 'chat' => $chat];
        };

        if (in_array(AnnouncementAudience::SENDERS, $audience->kinds, true)) {
            foreach ($this->linkedRows(IntakeSender::query(), $classifications)->get() as $sender) {
                $add(IntakeAnnouncementDelivery::RECIPIENT_SENDER, (int) $sender->id, $this->rowChat($sender->telegram_id, $sender->user));
            }
        }
        if (in_array(AnnouncementAudience::SUPERVISORS, $audience->kinds, true)) {
            foreach ($this->linkedRows(IntakePartySupervisor::query(), $classifications)->get() as $supervisor) {
                $add(IntakeAnnouncementDelivery::RECIPIENT_SUPERVISOR, (int) $supervisor->id, $this->rowChat($supervisor->telegram_id, $supervisor->user));
            }
        }
        if (in_array(AnnouncementAudience::OPERATORS, $audience->kinds, true)) {
            foreach ($this->operators($classifications) as $operator) {
                $add(IntakeAnnouncementDelivery::RECIPIENT_OPERATOR, (int) $operator->id, $this->rowChat($operator->telegram_id, $operator->user));
            }
        }
        foreach ($this->namedUsers($audience->userIds, $permitted) as $user) {
            $add(IntakeAnnouncementDelivery::RECIPIENT_USER, (int) $user->id, self::validChat($user->telegram_chat_id) ? (string) $user->telegram_chat_id : null);
        }

        return new ResolvedAnnouncementAudience(array_values($reached), array_values($skipped));
    }

    /**
     * Active Sender or Supervisor rows of these Classifications whose account,
     * if they have one, is not disabled.
     *
     * @template TModel of IntakeSender|IntakePartySupervisor
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>|null  $classifications
     * @return Builder<TModel>
     */
    private function linkedRows(Builder $query, ?array $classifications): Builder
    {
        return $query->with('user')
            ->where('is_active', true)
            ->when($classifications !== null, fn (Builder $q) => $q->whereIn('classification_id', $classifications))
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhereHas('user', fn (Builder $u) => $u->whereNull('disabled_at')))
            ->orderBy('id');
    }

    /**
     * Active Operators serving any of these Classifications (any at all when
     * the sender sees everything), whose account is not disabled.
     *
     * @param  list<int>|null  $classifications
     * @return iterable<IntakeOperator>
     */
    private function operators(?array $classifications): iterable
    {
        return IntakeOperator::query()->with('user')
            ->where('is_active', true)
            ->whereHas('user', fn (Builder $u) => $u->whereNull('disabled_at'))
            ->whereHas('assignedClassifications', fn (Builder $c) => $c
                ->when($classifications !== null, fn (Builder $q) => $q->whereIn('classifications.id', $classifications)))
            ->orderBy('id')
            ->get();
    }

    /**
     * The named people — live accounts only — each, for a sender whose scope
     * is limited, holding an Intake identity inside it.
     *
     * @param  list<int>  $ids
     * @param  list<int>|null  $permitted
     * @return iterable<User>
     *
     * @throws InvalidArgumentException audience_outside_scope
     */
    private function namedUsers(array $ids, ?array $permitted): iterable
    {
        if ($ids === []) {
            return [];
        }
        if ($permitted !== null) {
            $inside = self::holdingAnIdentityInside(User::query()->whereIn('id', $ids), $permitted)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if (array_diff($ids, $inside) !== []) {
                throw new InvalidArgumentException('audience_outside_scope');
            }
        }

        return User::query()->notDeleted()->whereIn('id', $ids)->whereNull('disabled_at')->orderBy('id')->get();
    }

    /**
     * People this sender could name: live accounts with a linked chat whose
     * name or e-mail holds `$search` — for a limited scope, only those holding
     * an Intake identity inside it, by the same rule `resolve()` refuses
     * anybody else with. At most `$limit`, and how many match.
     *
     * @return array{users: list<array{id:int,name:string,email:string}>, total: int}
     */
    public function nameablePeople(User $actor, string $search, int $limit): array
    {
        $permitted = $this->scope->assignableClassificationIds($actor);
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';
        $query = User::query()->notDeleted()
            ->whereNull('disabled_at')
            ->whereNotNull('telegram_chat_id')
            ->where(fn (Builder $q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]));
        if ($permitted !== null) {
            $query = self::holdingAnIdentityInside($query, $permitted);
        }

        return [
            'users' => (clone $query)->orderBy('name')->limit($limit)->get(['id', 'name', 'email'])
                ->map(static fn (User $u): array => ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email])
                ->values()->all(),
            'total' => $query->count(),
        ];
    }

    /**
     * The Classifications this sender may address, for the builder to offer.
     *
     * @return list<array{id:int,name:string,is_active:bool}>
     */
    public function offeredClassifications(User $actor): array
    {
        $permitted = $this->scope->assignableClassificationIds($actor);

        return Classification::query()
            ->when($permitted !== null, fn (Builder $q) => $q->whereIn('id', $permitted))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->map(static fn (Classification $c): array => ['id' => (int) $c->id, 'name' => (string) $c->name, 'is_active' => (bool) $c->is_active])
            ->values()->all();
    }

    /**
     * Users holding a Sender, Supervisor or Operator identity in one of these
     * Classifications — the one rule for "inside a limited scope".
     *
     * @param  Builder<User>  $users
     * @param  list<int>  $permitted
     * @return Builder<User>
     */
    private static function holdingAnIdentityInside(Builder $users, array $permitted): Builder
    {
        return $users->where(fn (Builder $inside) => $inside
            ->whereIn('id', IntakeSender::query()->select('user_id')->whereNotNull('user_id')->whereIn('classification_id', $permitted))
            ->orWhereIn('id', IntakePartySupervisor::query()->select('user_id')->whereNotNull('user_id')->whereIn('classification_id', $permitted))
            ->orWhereIn('id', IntakeOperator::query()->select('user_id')
                ->whereHas('assignedClassifications', fn (Builder $c) => $c->whereIn('classifications.id', $permitted))));
    }

    /**
     * The chat this identity row is reachable on now, or null: its own chat,
     * and — for a row linked to an account — only while the account holds it.
     * (An Operator always has an account; `operators()` asks for one.)
     */
    private function rowChat(?string $rowChat, ?User $user): ?string
    {
        if (! self::validChat($rowChat)) {
            return null;
        }
        if ($user === null) {
            return (string) $rowChat;
        }

        return (string) $user->telegram_chat_id === (string) $rowChat ? (string) $rowChat : null;
    }

    private static function validChat(?string $chat): bool
    {
        return $chat !== null && preg_match('/^\d{1,32}$/', $chat) === 1;
    }
}
