<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * What an appended note was previewed on, and which operation it is.
 *
 * Every other bulk edit sets a target, and a second apply of it finds the rows
 * already there. An append is the one that adds: when the server committed it
 * and the answer was lost, the operator's natural retry of the same preview
 * appended the line again, on every selected row. Deduplicating by text is not
 * the answer — the same line written twice on purpose is a real note.
 *
 * So the preview hands back a signed token carrying two things:
 *
 * - An operation id (random, 128 bits). The apply that lands records it
 *   (`account_bulk_note_appends`, unique) in its own transaction; a retry of
 *   the same token finds it and writes nothing — whatever the notes hold by
 *   then. A first version compared the notes alone and took "already
 *   appended" from their shape: a later edit that put the notes back as the
 *   preview read them made the retry look new, and it appended the line
 *   again, undoing that edit. The identity is what answers "was this done".
 * - For each selected row, a keyed hash of the notes it read (never the
 *   note). A first apply goes ahead only when every row is still exactly
 *   that; otherwise it is refused by row (`notes_changed_since_preview`) and
 *   previewed again.
 *
 * Both are signed with the actor, the selection and the exact text, and the
 * token expires after a day (`TTL_SECONDS`), so its record need not outlive
 * two (AccountBulkNoteAppend). An intentional repeat is a new preview: a new
 * operation, reading the notes with the line in them.
 */
final class AccountBulkNotesBasis
{
    public const AS_PREVIEWED = 'as_previewed';

    public const CHANGED = 'changed';

    public const ERR_INVALID = 'bulk_preview_invalid';

    /** How long a preview can be applied (or retried) — the seal's. */
    public const TTL_SECONDS = AccountBulkSeal::TTL_SECONDS;

    private const VERSION = 2;

    private const CONTEXT = 'notes-append';

    public function __construct(private AccountBulkSeal $seal) {}

    /** @param  Collection<int,StarlinkAccount>  $rows  every selected row, as the preview read it */
    public function issue(User $actor, Collection $rows, AccountBulkOperation $operation): string
    {
        $basis = [];
        foreach ($rows->sortBy('id') as $row) {
            $basis[(string) $row->id] = $this->basis((int) $row->id, (string) ($row->notes ?? ''));
        }

        return $this->seal->seal(self::CONTEXT, [
            'v' => self::VERSION,
            'o' => AccountBulkSeal::operationId(),
            'x' => now()->getTimestamp() + self::TTL_SECONDS,
            'u' => (int) $actor->id,
            't' => hash('sha256', (string) $operation->value),
            'r' => $basis,
        ]);
    }

    /**
     * The operation and its per-row basis, once the token is proven this
     * actor's live preview of exactly this selection and text.
     *
     * @param  list<int>  $ids
     * @return array{operation_id:string,rows:array<int,string>}
     *
     * @throws InvalidArgumentException bulk_preview_invalid
     */
    public function verify(?string $token, User $actor, array $ids, AccountBulkOperation $operation): array
    {
        $data = $this->seal->open(self::CONTEXT, $token) ?? throw new InvalidArgumentException(self::ERR_INVALID);
        $sorted = $ids;
        sort($sorted);
        $basis = is_array($data['r'] ?? null) ? $data['r'] : [];
        $named = array_map('intval', array_keys($basis));
        sort($named);
        if (($data['v'] ?? null) !== self::VERSION
            || ! is_string($data['o'] ?? null)
            || ! is_int($data['x'] ?? null) || $data['x'] < now()->getTimestamp()
            || ($data['u'] ?? null) !== (int) $actor->id
            || ! is_string($data['t'] ?? null)
            || ! hash_equals($data['t'], hash('sha256', (string) $operation->value))
            || $named !== $sorted) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        $rows = [];
        foreach ($basis as $id => $hash) {
            $rows[(int) $id] = (string) $hash;
        }

        return ['operation_id' => $data['o'], 'rows' => $rows];
    }

    /** Whether this row's notes are still what the preview read. */
    public function stateOf(StarlinkAccount $row, string $basis): string
    {
        return hash_equals($basis, $this->basis((int) $row->id, (string) ($row->notes ?? '')))
            ? self::AS_PREVIEWED
            : self::CHANGED;
    }

    /**
     * Keyed, so the token is no oracle for guessing a note; over the kept
     * text, because that is all an append keeps of the notes before it.
     */
    private function basis(int $id, string $notes): string
    {
        return $this->seal->digest('notes-basis', $id.'|'.rtrim($notes));
    }
}
