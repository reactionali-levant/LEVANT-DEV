<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Register the Levant ops-report extension in the browser_extensions
 * catalog. The Hub picks it up automatically once a ZIP is built at the
 * `download_path` below (see config/extensions_packaging.php and
 * `php artisan platform:build-extension-release --key=levant-ops-report`).
 *
 * Idempotent — uses insertOrIgnore on the unique `key` column.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('browser_extensions')->insertOrIgnore([
            'key'                  => 'levant-ops-report',
            'name'                 => 'تقرير العمليات',
            'description'          => 'يجمع زر تنفيذ الكل + إرسال (إضافة حساب الفوترة، ضبط مشاركة البيانات، إرسال التقرير) مع التنسيق المختصر للتقرير في رسالة واحدة.',
            'status'               => 'active',
            'pairing_url'          => null,
            'tokens_url'           => null,
            'download_path'        => 'extensions/levant-ops-report.zip',
            'sort_order'           => 40,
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
        DB::table('browser_extensions')->where('key', 'levant-ops-report')->delete();
    }
};
