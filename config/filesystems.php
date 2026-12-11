<?php

declare(strict_types=1);

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [
        /*
         * `serve` is OFF. With it on, Laravel registers `GET` and `PUT
         * storage/{path}` for this disk, guarded only by a URL signature —
         * and this root holds the provider invoices, classification invoices,
         * account imports and the extension ZIPs the Hub serves. Nothing here
         * issues temporary URLs, so the routes were an unused door whose only
         * lock is APP_KEY: whoever held it could read those files or replace an
         * extension package.
         */
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
        'activation_imports' => [
            'driver' => 'local',
            'root' => storage_path('app/private/intake-imports'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // Uploaded CSVs for the unified account importer. Private: the files
        // carry customer account data and are pinned by hash until confirmed.
        'account_imports' => [
            'driver' => 'local',
            'root' => storage_path('app/private/account-imports'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],
        /*
         * Supplier invoice images — private financial evidence.
         *
         * Deliberately has NO `url` key and `serve => false`. A local disk
         * without a `url` throws on `Storage::url()`, so there is no way to
         * hand out a link to one of these files even by accident: every read
         * goes through a controller that checks `provider-billing.view` first.
         *
         * `throw => true` for the same reason `account_imports` has it — a
         * missing financial file must be an error somebody sees, not a silent
         * empty string.
         */
        'provider_invoices' => [
            'driver' => 'local',
            'root' => storage_path('app/private/provider-invoices'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        /*
         * Generated classification invoices — the ZIP a revision IS.
         *
         * Separate from `provider_invoices`, which holds the supplier's own
         * evidence images. One disk per concern: these are documents LEVANT
         * produces and bills against, those are screenshots a third party
         * uploaded, and a single root would make retention or a mistaken purge
         * apply to both.
         *
         * Private and unserved, like its sibling: a generated invoice is
         * reachable only through a controller that has authorised the caller.
         */
        'classification_invoices' => [
            'driver' => 'local',
            'root' => storage_path('app/private/classification-invoices'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],
    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
