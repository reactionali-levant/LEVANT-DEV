<?php

declare(strict_types=1);

/*
| Starlink Intake bot config. The OWNER sets these env vars at deploy
| (they are NOT in .env.example because a repo hook blocks .env writes):
|   STARLINK_INTAKE_BOT_TOKEN        — the bot's Telegram token
|   STARLINK_INTAKE_WEBHOOK_SECRET   — secret_token set on setWebhook (fail-closed if empty)
|   STARLINK_INTAKE_ACTIVATION_WORKFLOW_ENABLED — explicit rollout gate (default false)
|   STARLINK_INTAKE_THREAD_NEW       — message_thread_id of the /جديد topic
|                                      (a topic INSIDE the Classification's own
|                                      group; see `threads` below)
|   STARLINK_INTAKE_MAINTENANCE_ENABLED — maintenance override for THIS bot
*/

return [
    'api_base_url' => env('STARLINK_INTAKE_API_BASE_URL', 'https://api.telegram.org'),
    'bot_token' => env('STARLINK_INTAKE_BOT_TOKEN', ''),
    'webhook_secret' => env('STARLINK_INTAKE_WEBHOOK_SECRET', ''),

    /*
    | Maintenance mode for the intake bot.
    |
    | Overrides the platform-wide TELEGRAM_MAINTENANCE_ENABLED when the
    | variable is present at all — including when it is set to an empty value,
    | which explicitly means "off" and keeps this bot live while the rest of
    | the estate is down. Leave it unset to inherit.
    |
    | Accepted (case-insensitive, trimmed): true|1|yes|on / false|0|no|off|empty.
    | Stored raw so "absent" stays distinguishable from "empty" after
    | config:cache — see App\Platform\Telegram\BotMaintenanceGuard.
    |
    | Changing this does NOT touch the webhook, the token or the secret.
    */
    'maintenance' => [
        'enabled' => env('STARLINK_INTAKE_MAINTENANCE_ENABLED'),
    ],
    // Outbound messages are always plain text (IntakeTelegramClient sends no
    // parse_mode) because every message embeds user-supplied fields (names,
    // identifiers, notes) that would otherwise be a markup-injection vector.
    'request_timeout' => 5,

    // Phase 1 foundation is deliberately inert. The workflow fails closed
    // unless production explicitly enables it after the diagnostic passes.
    'activation_workflow' => [
        'enabled' => filter_var(env('STARLINK_INTAKE_ACTIVATION_WORKFLOW_ENABLED', false), FILTER_VALIDATE_BOOL),
        'email' => [
            'standard_prefix' => 'ahmadsyria',
            'mini_prefix' => 'ahmadsham',
            'domain' => 'shamstar.site',
        ],
        'recovery' => [
            'batch_limit' => max(1, (int) env('STARLINK_INTAKE_RECOVERY_BATCH_LIMIT', 100)),
            'automatic_retry_limit' => max(1, (int) env('STARLINK_INTAKE_RECOVERY_RETRY_LIMIT', 3)),
            'retry_backoff_minutes' => max(1, (int) env('STARLINK_INTAKE_RECOVERY_BACKOFF_MINUTES', 5)),
            'delivery_sending_timeout_minutes' => max(5, (int) env('STARLINK_INTAKE_DELIVERY_LEASE_MINUTES', 15)),
            'completion_sending_timeout_minutes' => max(5, (int) env('STARLINK_INTAKE_COMPLETION_LEASE_MINUTES', 15)),
            'inventory_shortage_alert_after_minutes' => max(5, (int) env('STARLINK_INTAKE_SHORTAGE_ALERT_MINUTES', 30)),
            'import_conflict_alert_threshold' => max(1, (int) env('STARLINK_INTAKE_IMPORT_CONFLICT_ALERT_THRESHOLD', 10)),
            'import_processing_timeout_minutes' => max(5, (int) env('STARLINK_INTAKE_IMPORT_PROCESSING_TIMEOUT_MINUTES', 30)),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity-bound sender intake
    |--------------------------------------------------------------------------
    |
    | When enabled, a sender names its delivery location by Distribution Place
    | public code and the server derives the entity and classification from the
    | sender's own assignment — instead of walking the hierarchy tree in chat.
    |
    | Default false, and parsed the same way every other rollout gate here is:
    | `filter_var(..., FILTER_VALIDATE_BOOL)`, never PHP truthiness. The string
    | "false" is truthy in PHP, and a rollout flag that turns itself on because
    | somebody wrote the word is not a rollout flag.
    |
    | Enabling this does NOT disable maintenance mode, and does not outrank it:
    | maintenance is still checked first on every update.
    |
    | There is no `readiness_ttl` any more, and no cached readiness to bound.
    | It existed because an estate-wide scan stood in front of every submission;
    | a submission is now judged against the one branch it is for, which is a
    | row and an indexed join, read live. A cache there could only make a
    | repaired branch stay refused, or a broken one stay accepted, for a TTL.
    */
    'entity_bound' => [
        'enabled' => filter_var(env('STARLINK_INTAKE_ENTITY_BOUND_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    | There is no `chat_id` here any more, and that is the rule, not an
    | omission. `STARLINK_INTAKE_CHAT_ID` used to name a group that received
    | every request whose Classification had no group of its own — so a new
    | Classification's customers appeared in somebody else's chat. A request is
    | forwarded to its own Classification's group or to no group at all
    | (`IntakeRoutingService::destinationForSubmission()`), and no migration
    | ever read the variable, so the key is gone rather than kept for history.
    | `SubmissionGroupFallbackRetiredTest` fails if a runtime reader returns.
    */

    /*
    | RETIRED — read by nothing at runtime.
    |
    | This was the private relay's fallback destination, consulted whenever a
    | sender's own routing produced no group. A newly added classification had
    | no relay group yet, which is an ordinary state, so the ordinary outcome
    | was that a customer's private conversation — and every operator reply in
    | it — appeared in whichever group this named. (The relay group is now the
    | Classification's Intake Group, never an Operator's.)
    |
    | There is no safe default for a private conversation: a destination is the
    | one that sender routes to, or it does not exist. `RelayBotService` now
    | skips the relay and logs `intake.relay.destination_missing`.
    |
    | The key survives only because `2026_07_11_000002_add_operator_relay_groups`
    | reads it to backfill historical mappings that predate per-operator groups.
    | Removing it would change what that migration does on a fresh install.
    | `RelayEnvFallbackRetiredTest` fails if anything starts reading it again.
    */
    'relay_group_id' => env('STARLINK_INTAKE_RELAY_GROUP_ID', ''),

    /*
    | Legacy inbound room for entering activated accounts' provider details.
    |
    | The saved Data Entry chat/topic pair in the bot settings is recognised
    | independently. This optional room keeps its behavior for the whole room:
    | messages carrying block markers reach the data-entry handler, and ordinary
    | chat is ignored. With neither destination configured, only DMs are accepted.
    |
    | The id names a room, never a person. Authorisation still comes from the
    | human who sent the message — `from.id` resolved to a platform user holding
    | the permission — because in a group `chat.id` is shared by everybody in it,
    | and treating it as an identity would grant the whole room whatever one
    | member holds.
    |
    | No thread id for this legacy room. The reply goes back to the thread it came
    | from, or to General when it came from General.
    */
    'activation_data_entry' => [
        'group_chat_id' => (string) env('STARLINK_INTAKE_ACTIVATION_DATA_ENTRY_GROUP_ID', ''),
    ],
    /*
    | Topics, per request type, applied only INSIDE the Classification's own
    | group and only where that group names no topic of its own for the type.
    | They never choose a chat.
    */
    'threads' => [
        'new_activation' => env('STARLINK_INTAKE_THREAD_NEW'),
        'fault' => env('STARLINK_INTAKE_THREAD_FAULT'),
        'password_change' => env('STARLINK_INTAKE_THREAD_PASSWORD'),
        /*
         * The three stop/reactivate types.
         *
         * Unset by default, which routes them to the group's general thread
         * exactly as an unconfigured type has always been routed. Giving them a
         * thread is an operational decision, not a code one.
         */
        'device_stop' => env('STARLINK_INTAKE_THREAD_DEVICE_STOP'),
        'device_temporary_stop' => env('STARLINK_INTAKE_THREAD_DEVICE_TEMPORARY_STOP'),
        'stopped_device_reactivation' => env('STARLINK_INTAKE_THREAD_DEVICE_REACTIVATION'),
        // Same rule: unset means the group's general thread.
        'plan_change' => env('STARLINK_INTAKE_THREAD_PLAN_CHANGE'),
    ],

    'conversation_ttl_minutes' => 15,
    'rate_limit' => ['per_minute' => 12],

    'sla_hours' => [
        'new_activation' => (int) env('STARLINK_INTAKE_SLA_NEW_HOURS', 24),
        'fault' => (int) env('STARLINK_INTAKE_SLA_FAULT_HOURS', 12),
        'password_change' => (int) env('STARLINK_INTAKE_SLA_PASSWORD_HOURS', 8),
        // No entries for the two stops, the reactivation or the plan change.
        // They fall through to the canonical 24-hour default until somebody
        // decides otherwise.
    ],

    'validation' => [
        'ut_regex' => '/^(ut)?[0-9a-f]{8}-[0-9a-f]{8}-[0-9a-f]{8}$/i',
        // House rule: serial starts with M or 4. Adjustable without code change.
        'name_regex' => '/^[\p{Arabic}A-Za-z][\p{Arabic}A-Za-z\s]{1,79}$/u',
    ],

    // keyword → command key. Arabic is the primary grammar; the ASCII aliases
    // exist only so the Telegram slash-menu (setMyCommands, ASCII-only) works.
    'commands' => [
        '/جديد' => 'new_activation',
        'جديد' => 'new_activation',
        'تفعيل' => 'new_activation',
        'تفعيل جديد' => 'new_activation',
        'طلب تفعيل' => 'new_activation',
        'طلب جديد' => 'new_activation',
        '/new' => 'new_activation',
        'new' => 'new_activation',
        'activation' => 'new_activation',
        'new activation' => 'new_activation',
        /*
         * The two stops are separate types with separate words.
         *
         * No keyword is shared between them and none is a prefix of the other's
         * phrase, because the resolver matches the whole message: a sender who
         * types «إيقاف» must land on the permanent stop and never be silently
         * routed to the temporary one, and vice versa. The temporary phrases all
         * carry «مؤقت» for exactly that reason.
         */
        '/ايقاف' => 'device_stop',
        '/إيقاف' => 'device_stop',
        'ايقاف' => 'device_stop',
        'إيقاف' => 'device_stop',
        'ايقاف الجهاز' => 'device_stop',
        'إيقاف الجهاز' => 'device_stop',
        'طلب ايقاف' => 'device_stop',
        'طلب إيقاف' => 'device_stop',
        '/stop' => 'device_stop',
        'stop' => 'device_stop',

        '/ايقاف-مؤقت' => 'device_temporary_stop',
        '/إيقاف-مؤقت' => 'device_temporary_stop',
        'ايقاف مؤقت' => 'device_temporary_stop',
        'إيقاف مؤقت' => 'device_temporary_stop',
        'ايقاف مؤقت للجهاز' => 'device_temporary_stop',
        'إيقاف مؤقت للجهاز' => 'device_temporary_stop',
        '/tempstop' => 'device_temporary_stop',
        'temporary stop' => 'device_temporary_stop',

        '/اعادة-تفعيل' => 'stopped_device_reactivation',
        '/إعادة-تفعيل' => 'stopped_device_reactivation',
        'اعادة تفعيل' => 'stopped_device_reactivation',
        'إعادة تفعيل' => 'stopped_device_reactivation',
        'اعادة تفعيل جهاز موقوف' => 'stopped_device_reactivation',
        'إعادة تفعيل جهاز موقوف' => 'stopped_device_reactivation',
        'تفعيل جهاز موقوف' => 'stopped_device_reactivation',
        '/reactivate' => 'stopped_device_reactivation',
        'reactivate' => 'stopped_device_reactivation',

        /*
         * Every phrase names the PACKAGE: a bare «تغيير» could mean the
         * password just as well, and a bare «باقة» is a word a requester types
         * about a New Activation too.
         */
        '/تغيير-الباقة' => 'plan_change',
        '/تغيير-باقة' => 'plan_change',
        'تغيير الباقة' => 'plan_change',
        'تغيير باقة' => 'plan_change',
        'تغيير الباقه' => 'plan_change',
        'تغيير باقة الجهاز' => 'plan_change',
        '/planchange' => 'plan_change',
        'planchange' => 'plan_change',
        'plan change' => 'plan_change',
        'change plan' => 'plan_change',

        '/أعطال' => 'fault',
        'أعطال' => 'fault',
        '/عطل' => 'fault',
        'عطل' => 'fault',
        'بلاغ عطل' => 'fault',
        'عندي عطل' => 'fault',
        'مشكلة' => 'fault',
        'عندي مشكلة' => 'fault',
        'في مشكلة' => 'fault',
        '/fault' => 'fault',
        'fault' => 'fault',
        'issue' => 'fault',
        'problem' => 'fault',
        '/تغيير-كلمة-مرور' => 'password_change',
        'تغيير كلمة مرور' => 'password_change',
        'تغيير كلمة المرور' => 'password_change',
        'كلمة المرور' => 'password_change',
        'باسورد' => 'password_change',
        'باسوورد' => 'password_change',
        '/password' => 'password_change',
        'password' => 'password_change',
        'change password' => 'password_change',

        // «إضافة حساب تقني» (owner, 2026-10-22). Telegram registers only the
        // ASCII `/technical`; the Arabic forms are typed.
        '/إضافة-حساب-تقني' => 'technical_account_addition',
        'إضافة حساب تقني' => 'technical_account_addition',
        'اضافة حساب تقني' => 'technical_account_addition',
        '/technical' => 'technical_account_addition',
        'technical' => 'technical_account_addition',
    ],

    /*
    |--------------------------------------------------------------------------
    | Bot-only senders
    |--------------------------------------------------------------------------
    |
    | A sender provisioned for Telegram alone still needs a `users.email`,
    | because the column is required and unique. It is an implementation
    | detail, not a way to reach the person, so it is derived from the ONE
    | stable identifier Telegram gives us: the numeric user id. A username can
    | be changed by its owner at any time and would silently detach the
    | account from the human.
    |
    | The domain is configuration rather than a literal, and everything sent
    | to it is undeliverable on purpose. `InviteCollisionGuard` refuses to
    | invite an address inside it, so a synthetic address can never be
    | mistaken for one somebody controls.
    |
    */
    'bot_sender_email_domain' => env('BOT_SENDER_EMAIL_DOMAIN', 'bot-senders.invalid'),
];
