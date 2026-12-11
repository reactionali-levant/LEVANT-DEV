<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('code_request_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email', 255);
            $table->string('alias_input', 120);
            $table->string('source', 16)->index();              // api / telegram / extension / web
            $table->string('source_identifier', 120)->nullable();
            $table->boolean('success')->default(false);
            $table->string('status', 32)->index();              // CodeResult statuses + 'forbidden'
            $table->timestamps();

            $table->index(['email', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('code_request_logs');
    }
};
