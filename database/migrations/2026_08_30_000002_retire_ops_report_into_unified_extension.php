<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One extension on the Hub instead of two.
 *
 * `levant-ops-report`'s capabilities now live inside the mail helper, which
 * already had the things the ops extension never did: a pinned key and a stable
 * ID, a service worker, backend pairing, and a per-person revocable token
 * instead of a shared bot credential in shipped source.
 *
 * Retired the way `2026_05_18_000003_swap_report_helper_with_ops_report`
 * retired the extension before it — status `disabled`, nothing deleted. The
 * row, the source directory and the built ZIP all stay, so a rollback is
 * flipping one column rather than restoring history.
 *
 * **The two must not run at once.** Both mount a floating menu on Starlink and
 * both drive the billing flow — the old one against its stale deny-list, the
 * new one against the server allocator. Two operational content scripts on one
 * page is a double-allocation hazard, so removing the old extension is a
 * required rollout step and the install text says so.
 */
return new class extends Migration
{
    private const UNIFIED = 'starlink-mail-helper';

    private const RETIRED = 'levant-ops-report';

    public function up(): void
    {
        DB::table('browser_extensions')
            ->where('key', self::RETIRED)
            ->update(['status' => 'disabled', 'updated_at' => now()]);

        // The catalog copy stays vague about third-party services — an
        // installed extension's description is visible outside the company.
        DB::table('browser_extensions')
            ->where('key', self::UNIFIED)
            ->update([
                'name' => 'Levant OPS',
                'description' => 'جلب رموز التحقق، تنفيذ العمليات التشغيلية، وإرسال التقرير — في إضافة واحدة.',
                'install_instructions' => implode("\n", [
                    '1. نزّل الملف وفكّ الضغط.',
                    '2. افتح chrome://extensions وفعّل وضع المطوّر.',
                    '3. اضغط "تحميل غير مضغوط" واختر المجلد.',
                    '4. مهم: احذف إضافة التقارير القديمة إن كانت مثبتة — لا يجوز تشغيل الاثنتين معاً.',
                    '5. افتح إعدادات الإضافة وأعد الربط للحصول على صلاحية العمليات.',
                ]),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('browser_extensions')
            ->where('key', self::RETIRED)
            ->update(['status' => 'active', 'updated_at' => now()]);

        DB::table('browser_extensions')
            ->where('key', self::UNIFIED)
            ->update([
                'name' => 'اكستنشن الأكواد',
                'description' => 'أداة داخلية لجلب رموز التحقق من البريد ولصقها تلقائياً.',
                'updated_at' => now(),
            ]);
    }
};
