<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_products', function (Blueprint $table): void {
            $table->foreignId('classified_by_user_id')->nullable()->after('metadata')
                ->constrained('users', 'id', 'provider_products_classified_by_fk')->nullOnDelete();
            $table->timestamp('classified_at')->nullable()->after('classified_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('provider_products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('classified_by_user_id');
            $table->dropColumn('classified_at');
        });
    }
};
