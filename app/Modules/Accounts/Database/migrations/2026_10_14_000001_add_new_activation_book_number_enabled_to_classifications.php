<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this Classification's New Activations ask «رقم الكتاب».
 *
 * Some customers file an activation under an official letter whose reference
 * the operations team needs; most do not. So it is the owner's
 * per-Classification choice, made where the Classification is edited.
 *
 * **NOT NULL, default false, no backfill.** Deploying this asks nobody
 * anything new: an administrator turns it on, deliberately, for the
 * Classifications that need it, and the audit trail records who did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classifications', function (Blueprint $table): void {
            $table->boolean('new_activation_book_number_enabled')
                ->default(false)
                ->after('telegram_show_entity_names');
        });
    }

    public function down(): void
    {
        Schema::table('classifications', function (Blueprint $table): void {
            $table->dropColumn('new_activation_book_number_enabled');
        });
    }
};
