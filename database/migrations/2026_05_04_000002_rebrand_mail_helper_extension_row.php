<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rebrand the seeded mail-helper catalog row to match the obfuscated
 * Arabic identity used in the Chrome manifest. The platform itself is
 * generic; per-extension display copy must not name third-party
 * services that employees aren't supposed to be visibly tied to.
 *
 * Only updates the row if the previous default values are still in
 * place — operators who already customised the name/description in
 * the admin UI keep their edits.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('browser_extensions')
            ->where('key', 'starlink-mail-helper')
            ->where('name', 'مساعد بريد ستارلينك')
            ->update([
                'name'        => 'اكستنشن الأكواد',
                'description' => 'أداة داخلية لجلب رموز التحقق من البريد ولصقها تلقائياً.',
                'updated_at'  => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('browser_extensions')
            ->where('key', 'starlink-mail-helper')
            ->where('name', 'اكستنشن الأكواد')
            ->update([
                'name'        => 'مساعد بريد ستارلينك',
                'description' => 'يجلب رمز التحقق من بريد ستارلينك تلقائياً ويضعه في الحافظة من صفحة التحقق بعاملين.',
                'updated_at'  => now(),
            ]);
    }
};
