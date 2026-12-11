<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * Refines the Starlink helper's Arabic install instructions to a clear
 * step-by-step list the React Hub renders as a numbered guide. Plus two
 * standing warnings every employee should see.
 *
 * Idempotent: only updates the row that the previous migration seeded
 * with the original short text. Admin-edited instructions stay untouched.
 */
return new class extends Migration {
    public function up(): void
    {
        $oldShort = "خطوات التثبيت:\n"
            . "١) اضغط زرّ \"تثبيت\" لتنزيل الحزمة (ZIP) ثم فُكّ ضغطها.\n"
            . "٢) افتح chrome://extensions وفعّل \"وضع المطور\".\n"
            . "٣) اضغط \"تحميل غير مضغوط\" واختر المجلد الذي فُكّ منه الضغط.\n"
            . "٤) عُد إلى لوحة التحكم واضغط \"إقران\".";

        $new = "1. اضغط زر \"تثبيت\" لتنزيل ملف ZIP.\n"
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
            . "• إذا اختفت الإضافة، أعد تحميلها من chrome://extensions.";

        // Only update if the row still has the old text — never overwrite
        // an admin's manual edit.
        \DB::table('browser_extensions')
            ->where('key', 'starlink-mail-helper')
            ->where('install_instructions', $oldShort)
            ->update([
                'install_instructions' => $new,
                'updated_at'           => now(),
            ]);
    }

    public function down(): void
    {
        // No-op: rolling back to the older copy isn't meaningful and we
        // don't want to clobber admin edits on rollback either.
    }
};
