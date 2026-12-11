<?php

declare(strict_types=1);

/**
 * Per-extension packaging recipes for `platform:build-extension-release`.
 *
 * Each entry describes one Chrome extension that lives inside this repo
 * and gets packaged into a sideload ZIP under storage/app/private/extensions.
 *
 *   source        — directory under base_path() containing manifest.json
 *   output        — path under storage_path() where the ZIP is written
 *   allowed_files — flat list of files (relative to source) that go in
 *   allowed_dirs  — directory names (relative to source) shipped recursively
 *
 * The deny-list is global (defined inside the command) and applies to
 * every recipe. Any file matching .env / .pem / .key / node_modules /
 * .git etc. is refused even if it appears in allowed_files.
 *
 * Adding a new extension here is enough — no command changes needed.
 */

return [

    'default' => 'starlink-mail-helper',

    'extensions' => [

        // -- Mail/code helper -------------------------------------------------
        // Lives at extension/. Manifest carries the pinned `key` field so the
        // sideload extension ID is stable across employee re-installs.
        'starlink-mail-helper' => [
            'source' => 'extension',
            'output' => 'app/private/extensions/starlink-mail-helper.zip',
            'allowed_files' => [
                'manifest.json',
                'strings.js',
                'background.js',
                // The worker's operation-event outbox, imported by background.js
                // as a module: without it the service worker does not start.
                'event-outbox.js',
                // The worker's automatic-sync queue, imported the same way —
                // the one owner of every post-operation sync kept for later.
                'auto-sync-queue.js',
                'content.js',
                // The page-world login accelerator, moved over with the ops
                // module. It must be a web-accessible resource, so it is a
                // shipped file rather than a bundled one.
                'inject.js',
                'popup.html',
                'popup.js',
                'popup.css',
                'options.html',
                'options.js',
                // The keyboard-shortcut settings on the same page; the rules
                // it applies ship in ops/shortcuts.js.
                'options-shortcuts.js',
                'options.css',
                'styles.css',
                'README.md',
            ],
            // `ops/` is the operations module absorbed from levant-ops-report.
            // Adding it here is the whole change — the build command reads this
            // recipe and needed no edit, which is what the recipe file is for.
            'allowed_dirs' => ['icons', 'ops'],
        ],

        // -- Levant report helper ---------------------------------------------
        // Lives at extensions/levant-report-helper/. A small content-script-
        // only extension that injects a side menu on the Starlink portal to
        // build a quick account report and copy it to the clipboard.
        'levant-report-helper' => [
            'source' => 'extensions/levant-report-helper',
            'output' => 'app/private/extensions/levant-report-helper.zip',
            'allowed_files' => [
                'manifest.json',
                'strings.js',
                'content.js',
                'styles.css',
            ],
            'allowed_dirs' => ['icons'],
        ],

        // -- Levant ops report ------------------------------------------------
        // Lives at extensions/levant-ops-report/. RETIRED: its catalog row is
        // disabled (2026_08_30_000002) and the unified extension does its work.
        // Not a working rollback — its report send was removed with the leaked
        // bot token, and its billing flow picks the mailbox in the browser
        // instead of the server allocator. Deleting it is an owner decision.
        'levant-ops-report' => [
            'source' => 'extensions/levant-ops-report',
            'output' => 'app/private/extensions/levant-ops-report.zip',
            'allowed_files' => [
                'manifest.json',
                'content.js',
                'inject.js',
                'styles.css',
            ],
            'allowed_dirs' => ['icons'],
        ],

        // -- Levant supplier billing ------------------------------------------
        // Lives at extensions/levant-supplier-billing/. The ONLY extension not
        // meant for employees: it goes to the Starlink supplier, who runs it
        // inside their Billing-role session to record what each account cost.
        //
        // Packaged separately and NOT listed in the Hub catalog. The Hub is the
        // employee distribution channel, and an external party has no business
        // browsing the internal tool catalogue to reach one download. It is sent
        // to them directly, and its authority is a pairing token minted for one
        // named person.
        //
        // No `key` is pinned. That is deliberate and the opposite of the mail
        // helper's rule: nothing here is bound to a stable extension ID, so
        // regenerating costs a re-install and nothing else.
        'levant-supplier-billing' => [
            'source' => 'extensions/levant-supplier-billing',
            'output' => 'app/private/extensions/levant-supplier-billing.zip',
            'allowed_files' => [
                'manifest.json',
                'background.js',
                // Both shipped BEFORE content.js by the manifest: they publish
                // the pure modules the panel reads, and the Node harness runs
                // these same files rather than a copy of them.
                'date-format.js',
                'daily-view.js',
                'invoice-attribution.js',
                'panel-position.js',
                'review-queue.js',
                'cycle-fallback.js',
                'content.js',
                'inject.js',
                'styles.css',
                'options.html',
                'options.js',
                'options.css',
            ],
            'allowed_dirs' => ['icons'],
        ],

    ],

];
