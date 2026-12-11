<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;

/**
 * Every button the customer wizard draws, and the revision it was drawn at.
 *
 * ## Why a registry at all
 *
 * Routing a tapped button used to be a hand-written list of prefixes inside
 * `IntakeBotService`, and the list was the only thing between a tap and its
 * handler. A prefix missing from it does not error: the callback falls through
 * to the operator handler, which does not recognise it either, and the tap does
 * nothing. That is exactly how the note step shipped broken — `nt:` was never
 * added, the step was entered correctly, the button was inert, and it read like
 * a broken state machine for two days.
 *
 * So the families live here, next to the code that stamps and parses them, and
 * `CustomerCallbackRoutingTest` walks the keyboards the bot actually builds and
 * fails if one of them names a family this file does not know.
 *
 * ## The two kinds of family
 *
 * `ENTRY` buttons start something. They read no conversation — tapping «طلب
 * جديد» does what typing the command does — so they are valid whenever they are
 * found, including on a menu drawn before this release.
 *
 * `CONVERSATION` buttons act on a conversation that already exists, and every
 * one of them is a chance to act on a screen that has since moved on. They
 * carry a revision and are refused without one.
 *
 * ## The revision
 *
 * Appended as `~<base36>`, chosen because no existing callback payload contains
 * a tilde — public codes are `[A-HJ-NP-Z2-9]{6}`, the rest are ASCII words and
 * colons — so the split is unambiguous and the parse can be strict. Base36
 * keeps the worst case at 7 characters for the full unsigned range, which puts
 * the longest customer callback at 34 bytes against Telegram's limit of 64.
 *
 * What the number means is "which keyboard is currently valid", not "which step
 * is current". They are not the same question: two pages of the same Entity list
 * are one step and two different sets of valid buttons, and a revision that only
 * moved on step transitions would leave page 1's buttons live underneath page 2.
 * It is allocated by the render, so it moves whenever the screen does.
 */
final class CustomerCallback
{
    /**
     * Buttons that start a flow rather than continue one.
     *
     * `dv:list:` is the device-list pager and belongs here rather than among
     * the conversation families, which is a decision rather than a shortcut.
     *
     * A revision proves which SCREEN a button came from, and it exists because
     * a stale conversation button can act on a wizard that has moved on — an
     * old Confirm files a second request. The device pager reads: it starts no
     * conversation, continues none, and changes nothing. Tapping an old page
     * button is a request to see that page, and the honest answer is that page.
     *
     * What makes that safe is not the revision but the re-authorisation: every
     * tap resolves the chat, resolves the platform user and re-runs the scope
     * query, so a stale button from somebody since revoked returns an empty
     * list. The button carries a page NUMBER and nothing that could be used as
     * authority.
     */
    public const ENTRY_FAMILIES = ['menu:', 'dv:list:'];

    /**
     * Buttons that act on the conversation that drew them.
     *
     * `nb:` covers the Entity buttons, the pager and the Place question's
     * «بدون جهة فرعية»; they belong to the routing questions and share a fate —
     * and so do an Operator's Classification buttons and their pager.
     */
    public const CONVERSATION_FAMILIES = [
        'rv:',
        'dup:',
        'na:',
        'rq:',
        'nt:',
        EntityChoice::CALLBACK_PREFIX,
        EntityChoice::PAGE_CALLBACK_PREFIX,
        EntityChoice::NO_PLACE_CALLBACK,
        ClassificationChoice::CALLBACK_PREFIX,
        ClassificationChoice::PAGE_CALLBACK_PREFIX,
        // The plan chooser's buttons and its pager (the inert counter starts
        // with the page prefix, so it is covered too). Conversation family: a
        // plan button acts on the screen that drew it, and a stale one — from a
        // list the sender has since left — must be refused, not resolved against
        // whatever list is current now.
        CommercialPlanChoice::CALLBACK_PREFIX,
        CommercialPlanChoice::PAGE_CALLBACK_PREFIX,
    ];

    /** The separator between a payload and its revision. */
    public const REVISION_SEPARATOR = '~';

    /** Telegram's hard limit on `callback_data`. */
    public const MAX_BYTES = 64;

    /** Is this a button the customer wizard is responsible for? */
    public static function isCustomer(string $bare): bool
    {
        foreach ([...self::ENTRY_FAMILIES, ...self::CONVERSATION_FAMILIES] as $prefix) {
            if (str_starts_with($bare, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Must this button prove which screen it came from?
     *
     * Entry buttons do not: they read nothing and replace whatever was in
     * progress, which is what typing the command already does. Everything else
     * does, and a button that cannot prove it is refused rather than guessed at.
     */
    public static function requiresRevision(string $bare): bool
    {
        foreach (self::CONVERSATION_FAMILIES as $prefix) {
            if (str_starts_with($bare, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split a tapped callback into its payload and the revision it carries.
     *
     * Strict on purpose. A suffix that is not a plain base36 number is not
     * "probably a revision" — it is a payload this build does not understand,
     * and the honest answer is no revision at all, which sends every
     * conversation family down the refusal path.
     *
     * @return array{0:string,1:int|null}
     */
    public static function parse(string $data): array
    {
        $at = strrpos($data, self::REVISION_SEPARATOR);
        if ($at === false) {
            return [$data, null];
        }

        $suffix = substr($data, $at + 1);
        if (preg_match('/^[0-9a-z]{1,7}$/', $suffix) !== 1) {
            return [$data, null];
        }

        return [substr($data, 0, $at), (int) base_convert($suffix, 36, 10)];
    }

    /**
     * Stamp every button on a keyboard with the revision it is being drawn at.
     *
     * Applied at the one place a customer keyboard reaches Telegram, so no
     * keyboard builder has to know revisions exist — which is the only version
     * of this that stays true. Twenty builders each remembering to append a
     * number is nineteen chances to forget, and forgetting is silent: the button
     * simply stops working.
     *
     * @param  array<int,array<int,array<string,mixed>>>|null  $keyboard
     * @return array<int,array<int,array<string,mixed>>>|null
     */
    public static function stamp(?array $keyboard, int $revision): ?array
    {
        if ($keyboard === null) {
            return null;
        }

        $token = self::REVISION_SEPARATOR.base_convert((string) $revision, 10, 36);

        foreach ($keyboard as $rowIndex => $row) {
            foreach ($row as $buttonIndex => $button) {
                $data = $button['callback_data'] ?? null;
                // Only customer families. An approval button (`ap:`, `apkg:`) or
                // an activation one (`ia:`) is answered by a different handler
                // with a different lifetime, and stamping it would make this
                // conversation's screen decide when somebody else's button dies.
                if (! is_string($data) || ! self::requiresRevision($data)) {
                    continue;
                }

                $keyboard[$rowIndex][$buttonIndex]['callback_data'] = $data.$token;
            }
        }

        return $keyboard;
    }
}
