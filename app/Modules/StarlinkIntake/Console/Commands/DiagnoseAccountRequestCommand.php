<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use Illuminate\Console\Command;

/**
 * Why one actor can or cannot file a request against one account.
 *
 * Read-only. It resolves, it reports, and it writes nothing — no rows, no audit
 * entry, no Telegram message. Safe to run against production.
 *
 * ## Why this exists
 *
 * A supervisor was refused on account `500`. The bot says one sentence for
 * every cause on purpose, so the number space cannot be walked, and that left
 * four candidates and no way to choose between them without opening a database
 * console and reconstructing the resolver's logic by hand — which is both slow
 * and a good way to reach a different answer than the code does.
 *
 * This asks the resolver itself, through the same
 * `RequestDestinationService::resolveExistingAccount()` the Telegram path uses,
 * so the answer cannot drift from the behaviour it is explaining.
 *
 * The actor is named the way production names them: a Telegram chat id, which
 * is what appears in the logs. `--user` is there for an actor with no linked
 * chat.
 */
final class DiagnoseAccountRequestCommand extends Command
{
    protected $signature = 'intake:diagnose-account-request
        {account : the exact account number, as the operator typed it}
        {--telegram= : the actor Telegram chat id}
        {--user= : the actor platform user id, when there is no linked chat}
        {--json : machine-readable output}';

    protected $description = 'Read-only: explain why an actor can or cannot file against an account.';

    public function handle(RequestDestinationService $destinations, RequestInitiatorResolver $initiators): int
    {
        $user = $this->actor($initiators);
        if ($user === null) {
            return self::FAILURE;
        }

        $account = (string) $this->argument('account');
        $resolution = $destinations->resolveExistingAccount($user, $account);

        if ($this->option('json')) {
            // Ids only, never names — the same rule the human output follows.
            $this->line((string) json_encode([
                'account' => $account,
                'actor_user_id' => $user->getKey(),
                'actor_role' => (string) $user->role,
                'authorized' => $resolution->isAuthorized(),
                'reason' => $resolution->reason,
                'place_note' => $resolution->placeNote,
                'destination' => $resolution->isAuthorized()
                    ? $resolution->target->destination->columns()
                    : null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line('');
        $this->line('  actor user id : '.$user->getKey());
        $this->line('  actor role    : '.(string) $user->role);
        $this->line('  account       : '.$account);
        $this->line('  reason        : '.$resolution->reason);
        $this->line('');

        if ($resolution->isAuthorized()) {
            $destination = $resolution->target->destination;
            $this->info('AUTHORIZED — an existing-account request would be accepted.');
            // Ids, not names. This output gets pasted into tickets and chats,
            // and hierarchy names do not belong in either.
            $this->line('  classification_id     : '.$destination->columns()['classification_id']);
            $this->line('  entity_id             : '.$destination->columns()['entity_id']);
            $this->line('  distribution_place_id : '.($destination->columns()['distribution_place_id'] ?? 'none'));
            if ($resolution->placeNote === ExistingAccountResolution::PLACE_NOT_SELECTABLE) {
                // Filed anyway — the Place is metadata — but the estate is
                // worth repairing, and this is where somebody will look.
                $this->warn("  note: the account's own place is not actively assigned to its entity (inactive place, or its entity_distribution_place_assignments row is inactive or absent). The request is filed against the entity with no place; the account row is unchanged.");
            }

            return self::SUCCESS;
        }

        $this->warn('REFUSED — '.$this->explain($resolution->reason));

        return self::SUCCESS;
    }

    /** What an operator should go and look at, per reason. */
    private function explain(string $reason): string
    {
        return match ($reason) {
            ExistingAccountResolution::NUMBER_BLANK => 'no account number was given.',
            ExistingAccountResolution::NOT_FOUND => 'no account carries this exact number. Matching is trim + uppercase + exact; leading zeros are significant.',
            ExistingAccountResolution::AMBIGUOUS => 'more than one account carries this number. The unique index on account_number is not holding.',
            ExistingAccountResolution::WITHOUT_DESTINATION => 'the account exists but has no classification or entity on its row (spare stock). It cannot be filed against until it is placed in an entity. A missing distribution place never causes this.',
            ExistingAccountResolution::HIERARCHY_ROW_MISSING => 'the account points at an entity row that no longer exists.',
            ExistingAccountResolution::CLASSIFICATION_INCONSISTENT => "the account's stored classification disagrees with its entity's classification.",
            ExistingAccountResolution::ACTOR_MAY_NOT_SUBMIT => 'this actor holds no submission authority — wrong role, disabled, or no active operator record.',
            ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE => "the account's entity is not one this actor may file for: no grant, a supervisor holding zero or several classifications, or an inactive entity/classification.",
            default => $reason,
        };
    }

    private function actor(RequestInitiatorResolver $initiators): ?User
    {
        $chat = (string) ($this->option('telegram') ?? '');
        $userId = (string) ($this->option('user') ?? '');

        if ($chat === '' && $userId === '') {
            $this->error('Give --telegram=<chat id> or --user=<id>.');

            return null;
        }

        if ($userId !== '') {
            $user = User::query()->find($userId);
            if ($user === null) {
                $this->error('No user with id '.$userId.'.');
            }

            return $user;
        }

        // Resolved through the initiator resolver rather than a raw lookup on
        // `telegram_chat_id`, so "the bot does not recognise this chat" is
        // reported here the same way the bot would decide it.
        $resolved = $initiators->fromTelegramChat($chat);
        if ($resolved['identity'] === null) {
            $this->error('This chat does not resolve to a request initiator: '.(string) $resolved['reason']);

            return null;
        }

        $this->line('  initiator type: '.$resolved['identity']->initiatorType);

        return $resolved['identity']->user;
    }
}
