<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One header row per batch Apply, beside the existing per-account rows.
 *
 * `excel_account_sync_operations` is naturally one row per affected account —
 * it carries an account id, an account number and that account's changed
 * fields. Widening it into a fake batch row, or storing several accounts in one
 * row's JSON, would lose exactly the per-account attribution an investigation
 * needs. So the batch gets a header of its own and each account keeps its row,
 * linked by `batch_id`.
 *
 * Existing single-account operations keep `batch_id` null and behave exactly as
 * before; their `operation_uuid` remains the client's idempotency key. For batch
 * items the client's key is `batch_uuid` here, and each item's `operation_uuid`
 * is generated server-side so the column stays unique and non-null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excel_account_sync_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('batch_uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Same reasoning as the operations table: revoking a credential must
            // not erase or block its historical attribution.
            $table->unsignedBigInteger('credential_id')->nullable()->index();
            $table->string('credential_name', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('account_count');
            $table->boolean('queue_intent')->default(false);
            $table->json('response_payload')->nullable();
            $table->timestamp('completed_at');
            $table->timestamps();
        });

        Schema::table('excel_account_sync_operations', function (Blueprint $table): void {
            // nullOnDelete rather than cascade: deleting a batch header must not
            // silently delete the evidence of what it changed.
            $table->foreignId('batch_id')->nullable()->after('id')
                ->constrained('excel_account_sync_batches')->nullOnDelete();
            $table->unsignedSmallInteger('batch_item_index')->nullable()->after('batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('excel_account_sync_operations', function (Blueprint $table): void {
            $table->dropForeign(['batch_id']);
            $table->dropColumn(['batch_id', 'batch_item_index']);
        });

        Schema::dropIfExists('excel_account_sync_batches');
    }
};
