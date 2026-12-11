<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Register the Levant report-helper extension in the browser_extensions
 * catalog. The Hub picks it up automatically once a ZIP is built at the
 * `download_path` below (see config/extensions_packaging.php and
 * `php artisan platform:build-extension-release --key=levant-report-helper`).
 *
 * Idempotent — uses insertOrIgnore on the unique `key` column.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('browser_extensions')->insertOrIgnore([
            'key'                  => 'levant-report-helper',
            'name'                 => 'اكستنشن التقارير',
            'description'          => 'يضيف قائمة جانبية صغيرة على لوحة الحسابات لتجميع تقرير سريع ونسخه للحافظة بنقرة واحدة.',
            'status'               => 'active',
            'pairing_url'          => null,
            'tokens_url'           => null,
            'download_path'        => 'extensions/levant-report-helper.zip',
            'sort_order'           => 20,
            'install_instructions' => implode("\n", [
                '١. اضغط «تثبيت» لتنزيل الحزمة المضغوطة (ZIP).',
                '٢. فُكّ الضغط، ثم افتح chrome://extensions وفعّل «وضع المطوّر».',
                '٣. اضغط Load unpacked واختر المجلد المُفكّ.',
                '٤. افتح صفحة الحساب على لوحة الموقع وستظهر القائمة الجانبية.',
                '',
                '⚠️ تنبيهات:',
                '- اختر المجلد وليس ملف الـ ZIP.',
                '- لا تحذف المجلد بعد التحميل وإلا توقفت الإضافة عن العمل.',
            ]),
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('browser_extensions')->where('key', 'levant-report-helper')->delete();
    }
};
