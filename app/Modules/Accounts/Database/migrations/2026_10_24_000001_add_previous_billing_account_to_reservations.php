<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_account_reservations', function (Blueprint $table): void {
            // A wrong-day mailbox is replaced only if it still equals this
            // snapshot after Starlink confirms. Null keeps old reservations
            // bound to their original blank-account precondition.
            $table->string('previous_billing_account')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_account_reservations', function (Blueprint $table): void {
            $table->dropColumn('previous_billing_account');
        });
    }
};
