<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Database-backed catalog of browser extensions shown on the Extensions Hub.
 *
 * Replaces the static config('platform.extensions') array. Adding,
 * editing, or disabling an extension is now an admin UI action; no
 * deploy or restart needed.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('browser_extensions', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 16)->default('active')->index();
            $table->text('install_instructions')->nullable();
            $table->string('pairing_url', 200)->nullable();
            $table->string('tokens_url',  200)->nullable();
            $table->string('download_path', 200)->nullable();
            $table->integer('sort_order')->default(0)->index();
            $table->timestamps();
        });

        // Seed the canonical Starlink helper inline so a single
        // `php artisan migrate --force` brings the Hub up with one visible
        // extension. insertOrIgnore makes this idempotent on repeated runs.
        \DB::table('browser_extensions')->insertOrIgnore([
            'key'                  => 'starlink-mail-helper',
            'name'                 => 'مساعد بريد ستارلينك',
            'description'          => 'يجلب رمز التحقق من بريد ستارلينك تلقائياً ويضعه في الحافظة من صفحة التحقق بعاملين.',
            'status'               => 'active',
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
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('browser_extensions');
    }
};
