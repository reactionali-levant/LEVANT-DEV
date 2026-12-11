<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Platform\Extensions\BrowserExtension;
use Illuminate\Database\Seeder;

/**
 * Seeds the canonical Starlink Mail Helper extension. Idempotent — re-runs
 * never overwrite an admin-edited row, only fill in missing rows.
 *
 * The migration runs once; this seeder is invoked from DatabaseSeeder so a
 * fresh deploy comes up with one visible extension on the Hub immediately.
 */
class BrowserExtensionsSeeder extends Seeder
{
    public function run(): void
    {
        BrowserExtension::firstOrCreate(
            ['key' => 'starlink-mail-helper'],
            [
                'name'                 => 'اكستنشن الأكواد',
                'description'          => 'أداة داخلية لجلب رموز التحقق من البريد ولصقها تلقائياً.',
                'status'               => BrowserExtension::STATUS_ACTIVE,
                'pairing_url'          => '/pair',
                'tokens_url'           => '/tokens',
                'download_path'        => 'extensions/starlink-mail-helper.zip',
                'install_instructions' =>
                    "1. اضغط زر \"تثبيت\" لتنزيل ملف ZIP.\n"
                    . "2. فُكّ الضغط عن الملف.\n"
                    . "3. افتح في المتصفح: chrome://extensions\n"
                    . "4. فعّل \"وضع المطوّر\" من زاوية الصفحة.\n"
                    . "5. اضغط \"Load unpacked\" (تحميل غير مضغوط).\n"
                    . "6. اختر المجلد الذي فككت الضغط عنه — وليس ملف ZIP نفسه.\n"
                    . "7. ارجع للوحة التحكم واضغط \"إقران\".\n"
                    . "8. انسخ رمز الإقران وضعه في الإضافة من شاشة الإعدادات.\n"
                    . "9. انتهى. سيظهر زر \"الحصول على الكود\" داخل صفحة التحقق.\n"
                    . "\n"
                    . "⚠️ تنبيهات مهمة:\n"
                    . "• لا تحذف المجلد بعد التثبيت — كروم يشغّل الإضافة منه.\n"
                    . "• إذا اختفت الإضافة، أعد تحميلها من chrome://extensions.",
                'sort_order'           => 0,
            ],
        );
    }
}
