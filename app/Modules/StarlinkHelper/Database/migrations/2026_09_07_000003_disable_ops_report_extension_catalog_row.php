<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stop distributing the extension that carried a bot token.
 *
 * `levant-ops-report` shipped a live Telegram credential as a literal in
 * `content.js` and posted straight to `api.telegram.org`. The package is
 * sideloaded — unpacked into a folder — so every employee who installed it had
 * the credential in plaintext on disk and could post to the operations group as
 * the bot.
 *
 * The source no longer carries it, and the build now refuses any package that
 * does (`ExtensionSecretScanner`). But the send is gone with it, and this
 * extension has no pairing bridge to route a report through, so what remains in
 * the Hub is a build whose headline feature no longer works.
 *
 * The replacement already ships: the unified `starlink-mail-helper` sends its
 * report to LEVANT over a per-person pairing token, and LEVANT holds the bot
 * credential with the chat and thread as server configuration. Employees should
 * be pointed there, so the Hub stops offering this one — the same treatment
 * `levant-report-helper` already had when this superseded it
 * (`2026_05_18_000003_swap_report_helper_with_ops_report.php`).
 *
 * The row is kept rather than deleted, exactly as that migration did, so a
 * rollback is a status flip rather than a re-registration.
 *
 * NOTE FOR WHOEVER RUNS THIS: disabling distribution does not revoke anything.
 * The token is in this repository's history and on every machine that ever
 * installed the package. It has to be revoked in BotFather.
 */
return new class extends Migration
{
    private const KEY = 'levant-ops-report';

    public function up(): void
    {
        if (! Schema::hasTable('browser_extensions')) {
            return;
        }

        DB::table('browser_extensions')
            ->where('key', self::KEY)
            ->update(['status' => 'disabled', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('browser_extensions')) {
            return;
        }

        DB::table('browser_extensions')
            ->where('key', self::KEY)
            ->update(['status' => 'active', 'updated_at' => now()]);
    }
};
