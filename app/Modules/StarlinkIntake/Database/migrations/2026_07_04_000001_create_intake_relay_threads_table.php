<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('intake_relay_threads', function (Blueprint $table): void {
            $table->id();
            $table->string('telegram_user_id', 32)->unique();
            $table->unsignedBigInteger('topic_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_relay_threads');
    }
};
