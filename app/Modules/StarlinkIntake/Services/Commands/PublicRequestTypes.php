<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

/**
 * The request types a sender may start, and how each one is offered.
 *
 * Written because the menu had drifted from the bot. Three request types —
 * stop, temporary stop and reactivation — were fully implemented, routed and
 * tested, and reachable only by somebody who already knew the words to type:
 * the slash menu registered four commands, the help text listed three, and the
 * "I did not understand" reply listed the same three. The inline keyboard was
 * the one surface that had been kept current, so the flows looked present in
 * code review and absent to the owner.
 *
 * The fix is that every surface now reads this list, and the list sits beside
 * `CommandRegistry` rather than inside it: the registry is built from the
 * command handlers, the handlers take `IntakeMessageCatalog`, and the catalog
 * needs this to write the help — injecting the registry there would close that
 * loop. A plain table with no dependencies can be read by all three.
 *
 * `IntakeRequestTypeMenuTest` pins it to the registry in both directions, so a
 * seventh command cannot be added without appearing here, and nothing can be
 * offered here that the bot does not actually accept.
 *
 * Sender-facing only. The operator commands (/mine, /req, /note) are scoped to
 * operator chats and are deliberately not request types.
 */
final class PublicRequestTypes
{
    /**
     * Ordered as the sender meets them: the new request first, then the things
     * that happen to an account that already exists.
     *
     * The two command forms are not interchangeable, which is why both are
     * here. `command` is the ASCII slash alias Telegram registers, because
     * command *names* must be ASCII. `slash` is the Arabic slash alias quoted
     * in the menu description, and it is hyphenated where the phrase has a
     * space — a Telegram command cannot contain one, so «/تغيير-كلمة-مرور» is
     * a command and «/تغيير كلمة المرور» would be a typo the bot never sees.
     * `keyword` is the plain word the help invites people to type, spaces and
     * all, because that path is ordinary text and not a command at all.
     *
     * `label` is the noun used when naming a submitted request, `description`
     * the slash-menu line, and `menu` the button face — the last carries its
     * own emoji because the button is chrome and the label is not.
     *
     * Every `command`, `slash` and `keyword` here must resolve through the
     * config map in `starlink_intake.commands`; the test asserts that rather
     * than trusting it.
     *
     * @var array<string,array{command:string,slash:string,keyword:string,label:string,description:string,menu:string,callback:string}>
     */
    private const TYPES = [
        'new_activation' => [
            'command' => 'new',
            'slash' => '/جديد',
            'keyword' => 'جديد',
            'label' => 'تفعيل جديد',
            'description' => 'طلب تفعيل جديد',
            'menu' => '🆕 طلب تفعيل جديد',
            'callback' => 'menu:new',
        ],
        'fault' => [
            'command' => 'fault',
            'slash' => '/أعطال',
            'keyword' => 'عطل',
            'label' => 'بلاغ عطل',
            'description' => 'بلاغ عطل',
            'menu' => '🛠 بلاغ عطل',
            'callback' => 'menu:fault',
        ],
        'password_change' => [
            'command' => 'password',
            'slash' => '/تغيير-كلمة-مرور',
            'keyword' => 'كلمة المرور',
            'label' => 'تغيير كلمة المرور',
            'description' => 'تغيير كلمة المرور',
            'menu' => '🔐 تغيير كلمة المرور',
            'callback' => 'menu:password',
        ],
        'device_stop' => [
            'command' => 'stop',
            'slash' => '/إيقاف',
            'keyword' => 'إيقاف',
            'label' => 'إيقاف الجهاز',
            'description' => 'إيقاف الجهاز',
            'menu' => '⛔ إيقاف الجهاز',
            'callback' => 'menu:stop',
        ],
        'device_temporary_stop' => [
            'command' => 'tempstop',
            'slash' => '/إيقاف-مؤقت',
            'keyword' => 'إيقاف مؤقت',
            'label' => 'إيقاف مؤقت',
            'description' => 'إيقاف مؤقت للجهاز',
            'menu' => '⏸️ إيقاف مؤقت',
            'callback' => 'menu:tempstop',
        ],
        'stopped_device_reactivation' => [
            'command' => 'reactivate',
            'slash' => '/إعادة-تفعيل',
            'keyword' => 'إعادة تفعيل',
            'label' => 'إعادة تفعيل جهاز موقوف',
            'description' => 'إعادة تفعيل جهاز موقوف',
            'menu' => '♻️ إعادة تفعيل جهاز موقوف',
            'callback' => 'menu:reactivate',
        ],
        'plan_change' => [
            'command' => 'planchange',
            'slash' => '/تغيير-الباقة',
            'keyword' => 'تغيير الباقة',
            'label' => 'تغيير الباقة',
            'description' => 'تغيير باقة الجهاز',
            'menu' => '📦 تغيير الباقة',
            'callback' => 'menu:planchange',
        ],
        'technical_account_addition' => [
            'command' => 'technical',
            'slash' => '/إضافة-حساب-تقني',
            'keyword' => 'إضافة حساب تقني',
            'label' => 'إضافة حساب تقني',
            'description' => 'إضافة حساب تقني للجهاز',
            'menu' => '💻 إضافة حساب تقني',
            'callback' => 'menu:technical',
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    /** @return array<string,array{command:string,keyword:string,label:string,menu:string,callback:string}> */
    public static function all(): array
    {
        return self::TYPES;
    }

    /** The type a main-menu button starts, or null when it starts none. */
    public static function keyForCallback(string $callback): ?string
    {
        foreach (self::TYPES as $key => $type) {
            if ($type['callback'] === $callback) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The plain noun for a type.
     *
     * Falls back to the new-activation label for an unknown key, which is the
     * behaviour the topic headers already relied on.
     */
    public static function label(string $key): string
    {
        return self::TYPES[$key]['label'] ?? self::TYPES['new_activation']['label'];
    }
}
