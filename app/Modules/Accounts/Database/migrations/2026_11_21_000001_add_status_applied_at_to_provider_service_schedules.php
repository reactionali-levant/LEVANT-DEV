<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When LEVANT itself wrote «إيقاف مؤقت» because a provider service-end date
 * passed (owner, 2026-11-20). Additive and nullable: existing rows mean "not
 * applied by date". It is LEVANT's record, never provider evidence — the
 * reactivation payment rule reads it as a stop nobody saw.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_service_schedules', function (Blueprint $table): void {
            $table->dateTime('status_applied_at', 6)->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('provider_service_schedules', function (Blueprint $table): void {
            $table->dropColumn('status_applied_at');
        });
    }
};
