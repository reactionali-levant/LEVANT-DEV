<?php

declare(strict_types=1);

use App\Modules\Accounts\Manifest as AccountsManifest;
use App\Modules\ExcelLab\Manifest as ExcelLabManifest;
use App\Modules\StarlinkHelper\Manifest as StarlinkHelperManifest;
use App\Modules\StarlinkIntake\Manifest as StarlinkIntakeManifest;
use App\Modules\TelegramAccountLookup\Manifest as TelegramAccountLookupManifest;

/*
|--------------------------------------------------------------------------
| Platform module registry
|--------------------------------------------------------------------------
|
| Each entry is the fully qualified class name of a module's Manifest.
| The Platform layer instantiates them on boot and uses their declared
| paths for routes, migrations, and views.
|
| Adding a new internal tool to the platform = create a Manifest class and
| append its FQCN here. No other Core file needs changing.
|
*/

return [
    // Excel Lab is suspended. Unmounting the manifest removes its routes,
    // views and migration path in one place and leaves every line of its code
    // where it is, so turning it back on is a config change rather than a
    // revert.
    //
    // Suspended rather than guarded because its two upload endpoints were the
    // one open item left by the route authorization audit — any authenticated
    // user, a sender included, could create a job — and switching a feature off
    // is a cheaper answer than inventing a permission for a feature nobody is
    // using. The question comes back the day EXCEL_LAB_ENABLED does.
    //
    // Parsed with FILTER_VALIDATE_BOOL, not PHP truthiness: the string "false"
    // is truthy, and a module that mounts because somebody wrote the word is
    // not a switch.
    'modules' => array_values(array_filter([
        StarlinkHelperManifest::class,
        filter_var(env('EXCEL_LAB_ENABLED', false), FILTER_VALIDATE_BOOL)
            ? ExcelLabManifest::class
            : null,
        StarlinkIntakeManifest::class,
        AccountsManifest::class,
        TelegramAccountLookupManifest::class,
    ])),

    /*
    |--------------------------------------------------------------------------
    | Telegram maintenance mode
    |--------------------------------------------------------------------------
    |
    | The global switch for every Telegram bot. Each bot also has its own
    | variable, declared in its own module config, which overrides this one:
    |
    |   TELEGRAM_MAINTENANCE_ENABLED                  (this key — the default)
    |   STARLINK_INTAKE_MAINTENANCE_ENABLED           (intake bot override)
    |   TELEGRAM_ACCOUNT_LOOKUP_MAINTENANCE_ENABLED   (lookup bot override)
    |
    | Accepted values, case-insensitive and trimmed:
    |   on  -> true | 1 | yes | on
    |   off -> false | 0 | no | off | an explicitly empty value
    |
    | The RAW value is stored, not a cast boolean. BotMaintenanceGuard has to
    | distinguish "variable absent" (inherit the level above) from "variable
    | set to empty" (explicitly off), and only the raw value carries that
    | difference through `php artisan config:cache`.
    |
    | Unset everywhere means maintenance is OFF. Deploying this code does not
    | switch anything on; that stays a separate, deliberate act.
    |
    */
    'telegram' => [
        'maintenance' => [
            'enabled' => env('TELEGRAM_MAINTENANCE_ENABLED'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Browser extensions registry
    |--------------------------------------------------------------------------
    |
    | The Extensions Hub lists these on /tools/starlink (legacy URL kept) and
    | /extensions. Adding a new extension = one entry here, no code changes.
    |
    | Each entry:
    |   key            stable machine name (URL-safe)
    |   name           Arabic display name
    |   description    one-paragraph Arabic description
    |   status         'active' | 'coming_soon'
    |   pairing_url    front-end path of the pairing page (or null)
    |   tokens_url     front-end path of the device-management page (or null)
    |   download       null OR { type: 'zip', file: 'absolute or storage_path/...' }
    |                  When null the UI shows the install_instructions text.
    |   install_instructions  Arabic string shown when no download is available.
    |
    */
    'extensions' => [
        [
            'key' => 'starlink-mail-helper',
            'name' => 'مساعد بريد ستارلينك',
            'description' => 'يجلب رمز التحقق من بريد ستارلينك تلقائياً ويضعه في الحافظة من صفحة التحقق بعاملين.',
            'status' => 'active',
            'pairing_url' => '/pair',
            'tokens_url' => '/tokens',
            // Path is resolved by ExtensionRegistry::resolveDownloadPath()
            // against an allow-list rooted at storage/app/private. If the
            // file is missing the API returns has_download=false and the
            // Hub falls back to install_instructions — so it is safe to
            // leave this set even before
            //   php artisan platform:build-extension-release
            // has been run on the server.
            'download' => ['type' => 'zip', 'file' => 'extensions/starlink-mail-helper.zip'],
            'install_instructions' => "خطوات التثبيت:\n"
                ."١) اضغط زرّ \"تثبيت\" لتنزيل الحزمة (ZIP) ثم فُكّ ضغطها.\n"
                ."٢) افتح في المتصفح: chrome://extensions ثم فعّل \"وضع المطور\" من الزاوية.\n"
                ."٣) اضغط \"تحميل غير مضغوط\" (Load unpacked) واختر المجلد الذي فُكّ منه الضغط.\n"
                .'٤) عُد إلى لوحة التحكم واضغط "إقران"، ثم انسخ الرمز إلى الإضافة لإكمال الربط.',
        ],
    ],
];
