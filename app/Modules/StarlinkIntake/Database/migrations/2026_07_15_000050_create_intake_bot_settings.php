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
        Schema::create('intake_bot_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('activation_group_chat_id', 32)->nullable();
            $table->unsignedBigInteger('activation_group_topic_id')->nullable();
            $table->string('billing_group_chat_id', 32)->nullable();
            $table->unsignedBigInteger('billing_group_topic_id')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_bot_settings ADD CONSTRAINT intake_bot_settings_singleton_chk CHECK (id = 1)');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER intake_bot_settings_insert_guard BEFORE INSERT ON intake_bot_settings WHEN NEW.id <> 1 BEGIN SELECT RAISE(ABORT, 'invalid intake settings singleton'); END");
            DB::statement("CREATE TRIGGER intake_bot_settings_update_guard BEFORE UPDATE ON intake_bot_settings WHEN NEW.id <> 1 BEGIN SELECT RAISE(ABORT, 'invalid intake settings singleton'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_bot_settings');
    }
};
