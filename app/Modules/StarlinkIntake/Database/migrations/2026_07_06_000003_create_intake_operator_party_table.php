<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_operator_party', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('intake_operator_id')->constrained('intake_operators')->cascadeOnDelete();
            $table->foreignId('intake_party_id')->constrained('intake_parties')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['intake_operator_id', 'intake_party_id'], 'intake_operator_party_unique');
            $table->index('intake_operator_id');
            $table->index('intake_party_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_operator_party');
    }
};
