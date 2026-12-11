<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excel_account_sync_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Deliberately no foreign key: revoking/deleting the credential must
            // not erase or block its historical attribution.
            $table->unsignedBigInteger('credential_id')->nullable()->index();
            $table->string('credential_name', 255);
            // Historical snapshots rather than foreign keys. Account/user
            // deletion policy remains owned by their canonical services.
            $table->unsignedBigInteger('starlink_account_id')->index();
            $table->string('account_number', 32)->index();
            $table->char('request_hash', 64);
            $table->json('changed_fields');
            $table->json('response_payload')->nullable();
            $table->timestamp('completed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_account_sync_operations');
    }
};
