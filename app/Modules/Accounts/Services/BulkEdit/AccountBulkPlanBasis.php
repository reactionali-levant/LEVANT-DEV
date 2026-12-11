<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * What a bulk plan change was previewed on, and which operation it is.
 *
 * The one-row plan change is a compare-and-set: the warning it showed names
 * the plan fields it was drawn from, and the write is refused if they moved
 * (`AccountCommercialPlanChange::apply()`). A bulk change keeps that rule for
 * every row: the preview hands back a signed token naming the target plan, the
 * price it was shown at, and each selected row's plan fields as read; apply
 * passes each row's fields to the one-row writer, which refuses any that moved.
 *
 * The token also carries an operation id. The apply that lands records it
 * (`account_bulk_applications`), so a retry of the same preview after a lost
 * answer writes nothing — even if a later edit put a row's plan back the way
 * the preview read it, which a check of the fields alone would read as "not
 * applied yet" and undo (the same lesson as AccountBulkNotesBasis).
 *
 * Signed with the actor, the selection and the target; expires after a day.
 * It names only ids the reader already sees on the account.
 */
final class AccountBulkPlanBasis
{
    private const VERSION = 1;

    private const CONTEXT = 'plan';

    public function __construct(private AccountBulkSeal $seal) {}

    /** @param  Collection<int,StarlinkAccount>  $rows  every selected row, as the preview read it */
    public function issue(User $actor, Collection $rows, int $planId, int $priceId): string
    {
        $state = [];
        foreach ($rows->sortBy('id') as $row) {
            $fields = AccountCommercialPlanHistory::stateOf($row);
            $state[(string) $row->id] = [$fields['commercial_plan_id'], $fields['commercial_plan_price_id'], $fields['commercial_price_quote_id']];
        }

        return $this->seal->seal(self::CONTEXT, [
            'v' => self::VERSION,
            'o' => AccountBulkSeal::operationId(),
            'x' => now()->getTimestamp() + AccountBulkSeal::TTL_SECONDS,
            'u' => (int) $actor->id,
            'p' => $planId,
            'q' => $priceId,
            'r' => $state,
        ]);
    }

    /**
     * The operation, the price confirmed, and each row's plan fields as
     * previewed — once the token is proven this actor's live preview of this
     * selection and this plan.
     *
     * @param  list<int>  $ids
     * @return array{operation_id:string,price_id:int,rows:array<int,array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int}>}
     *
     * @throws InvalidArgumentException bulk_preview_invalid
     */
    public function verify(?string $token, User $actor, array $ids, int $planId): array
    {
        $data = $this->seal->open(self::CONTEXT, $token) ?? throw new InvalidArgumentException(AccountBulkNotesBasis::ERR_INVALID);
        $sorted = $ids;
        sort($sorted);
        $state = is_array($data['r'] ?? null) ? $data['r'] : [];
        $named = array_map('intval', array_keys($state));
        sort($named);
        if (($data['v'] ?? null) !== self::VERSION
            || ! is_string($data['o'] ?? null)
            || ! is_int($data['x'] ?? null) || $data['x'] < now()->getTimestamp()
            || ($data['u'] ?? null) !== (int) $actor->id
            || ($data['p'] ?? null) !== $planId
            || ! is_int($data['q'] ?? null)
            || $named !== $sorted) {
            throw new InvalidArgumentException(AccountBulkNotesBasis::ERR_INVALID);
        }

        $rows = [];
        foreach ($state as $id => $fields) {
            $fields = is_array($fields) ? array_values($fields) : [];
            $rows[(int) $id] = [
                'commercial_plan_id' => self::intOrNull($fields[0] ?? null),
                'commercial_plan_price_id' => self::intOrNull($fields[1] ?? null),
                'commercial_price_quote_id' => self::intOrNull($fields[2] ?? null),
            ];
        }

        return ['operation_id' => $data['o'], 'price_id' => $data['q'], 'rows' => $rows];
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
