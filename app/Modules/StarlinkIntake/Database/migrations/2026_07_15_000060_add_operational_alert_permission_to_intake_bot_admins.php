<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_bot_admins', function (Blueprint $table): void {
            $table->boolean('can_receive_operational_alerts')->default(false)->after('can_receive_unauthorized');
        });
    }

    public function down(): void
    {
        Schema::table('intake_bot_admins', function (Blueprint $table): void {
            $table->dropColumn('can_receive_operational_alerts');
        });
    }
};
