<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A party (جهة) is a named external entity. Senders belong to a party, and a
 * party has at most one supervising operator. One operator may supervise many
 * parties. A party with no operator is "unassigned" — admins handle it.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('intake_parties', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->foreignId('operator_id')->nullable()->constrained('intake_operators')->nullOnDelete();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_parties');
    }
};
