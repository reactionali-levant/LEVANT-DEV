<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_operators', function (Blueprint $table): void {
            $table->string('relay_chat_id', 32)->nullable()->after('telegram_id');
            $table->string('relay_chat_title', 120)->nullable()->after('relay_chat_id');
            $table->boolean('relay_enabled')->default(true)->after('relay_chat_title')->index();
        });

        Schema::table('intake_relay_threads', function (Blueprint $table): void {
            $table->string('telegram_chat_id', 32)->nullable()->after('id');
            $table->foreignId('operator_id')->nullable()->after('topic_id')->constrained('intake_operators')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->after('operator_id')->constrained('intake_parties')->nullOnDelete();
        });

        $globalRelayGroupId = (string) config('starlink_intake.relay_group_id', '');
        if (preg_match('/^-?\d{1,32}$/', $globalRelayGroupId) === 1) {
            DB::table('intake_relay_threads')
                ->whereNull('telegram_chat_id')
                ->update(['telegram_chat_id' => $globalRelayGroupId]);
        }

        Schema::table('intake_relay_threads', function (Blueprint $table): void {
            $table->dropUnique(['telegram_user_id']);
            $table->unique(['telegram_chat_id', 'telegram_user_id'], 'intake_relay_threads_chat_user_unique');
            $table->index(['telegram_chat_id', 'topic_id'], 'intake_relay_threads_chat_topic_index');
        });
    }

    public function down(): void
    {
        Schema::table('intake_relay_threads', function (Blueprint $table): void {
            $table->dropIndex('intake_relay_threads_chat_topic_index');
            $table->dropUnique('intake_relay_threads_chat_user_unique');
            $table->unique('telegram_user_id');
            $table->dropConstrainedForeignId('party_id');
            $table->dropConstrainedForeignId('operator_id');
            $table->dropColumn('telegram_chat_id');
        });

        Schema::table('intake_operators', function (Blueprint $table): void {
            $table->dropColumn(['relay_chat_id', 'relay_chat_title', 'relay_enabled']);
        });
    }
};
