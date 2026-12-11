<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-wide audit events. Every module routes its sensitive actions
 * through AuditLogger which writes here.
 *
 * Strict allowlist on `metadata`: never tokens, codes, or passwords.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('occurred_at')->index();

            // Actor (nullable for unauthenticated events like a failed login)
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_session_id', 64)->nullable();
            $table->string('actor_ip', 45)->nullable();
            $table->string('actor_user_agent', 255)->nullable();

            // What happened
            $table->string('module', 32)->index();          // platform | starlink | …
            $table->string('action', 64)->index();          // login.success | login.fail | code.request | …
            $table->string('result', 16)->index();          // success | denied | error
            $table->string('target_type', 32)->nullable();
            $table->string('target_id', 120)->nullable();

            // Sanitized JSON. Never tokens, codes, or passwords.
            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['module', 'action', 'occurred_at']);
            $table->index(['actor_user_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
