<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Approval;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * Every Supervisor approval button, and the request revision it was drawn at.
 *
 * ```
 * ap:ok:{id}:{rev}                approve
 * ap:no:{id}:{rev}                reject
 * apkg:select:{id}:{pkg}:{rev}    approve New Activation with a package
 * ```
 *
 * The revision is the request's `command_revision` when the card was drawn —
 * the same number the Operator's `st:` and `cv:` buttons carry, and it moves
 * exactly when the command does. A card drawn for a stop must not approve the
 * temporary stop an Operator converted it into; comparing the number under the
 * row lock is what refuses it, and nothing about Telegram — whether an old card
 * was edited, deleted or still sits in the chat — takes part in the decision.
 *
 * A button from before this release carries no revision and is read as 0, the
 * convention the Operator buttons established. Revision 0 is the request as it
 * was filed, and `command_revision` only ever grows, so a revisionless card is
 * honoured exactly while the request has never been converted — the one state
 * in which the card cannot describe a different command — and refused as
 * stale from the first conversion on.
 *
 * The parse is strict: a revision that is not digits is a malformed button, not
 * revision 0, so a hand-edited payload cannot pick the legacy reading.
 */
final class ApprovalCallback
{
    public const APPROVE = 'ok';

    public const REJECT = 'no';

    public static function approve(IntakeSubmission $submission): string
    {
        return 'ap:'.self::APPROVE.':'.$submission->getKey().':'.(int) $submission->command_revision;
    }

    public static function reject(IntakeSubmission $submission): string
    {
        return 'ap:'.self::REJECT.':'.$submission->getKey().':'.(int) $submission->command_revision;
    }

    /**
     * The card's two buttons, drawn for the request's CURRENT revision. The
     * same callbacks either way; the words say what is being decided.
     *
     * @return list<list<array{text:string,callback_data:string}>>
     */
    public static function keyboard(IntakeSubmission $submission): array
    {
        $conversion = $submission->pendingConversion() !== null;

        return [[
            ['text' => $conversion ? '✅ الموافقة على التحويل' : '✅ موافقة', 'callback_data' => self::approve($submission)],
            ['text' => $conversion ? '❌ رفض التحويل' : '❌ رفض', 'callback_data' => self::reject($submission)],
        ]];
    }

    public static function package(int $submissionId, string $package, int $revision): string
    {
        return "apkg:select:{$submissionId}:{$package}:{$revision}";
    }

    /** @return array{action:string,submission_id:int,revision:int}|null */
    public static function parseDecision(string $data): ?array
    {
        $parts = explode(':', $data);
        if (! in_array(count($parts), [3, 4], true)
            || $parts[0] !== 'ap'
            || ! in_array($parts[1], [self::APPROVE, self::REJECT], true)
            || ! self::isNumber($parts[2])) {
            return null;
        }

        $revision = self::revision($parts, 3);
        if ($revision === null) {
            return null;
        }

        return ['action' => $parts[1], 'submission_id' => (int) $parts[2], 'revision' => $revision];
    }

    /** @return array{submission_id:int,package:string,revision:int}|null */
    public static function parsePackage(string $data): ?array
    {
        $parts = explode(':', $data);
        if (! in_array(count($parts), [4, 5], true)
            || $parts[0] !== 'apkg'
            || $parts[1] !== 'select'
            || ! self::isNumber($parts[2])
            || $parts[3] === '') {
            return null;
        }

        $revision = self::revision($parts, 4);
        if ($revision === null) {
            return null;
        }

        return ['submission_id' => (int) $parts[2], 'package' => $parts[3], 'revision' => $revision];
    }

    /**
     * Absent is revision 0; present must be a number.
     *
     * @param  list<string>  $parts
     */
    private static function revision(array $parts, int $index): ?int
    {
        if (! array_key_exists($index, $parts)) {
            return 0;
        }

        return self::isNumber($parts[$index]) ? (int) $parts[$index] : null;
    }

    private static function isNumber(string $value): bool
    {
        return preg_match('/^\d{1,9}$/', $value) === 1;
    }
}
