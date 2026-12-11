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
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string('entity', 120)->nullable()->after('customer_party');
            $table->string('distribution_place', 160)->nullable()->after('entity');
            $table->string('package', 32)->nullable()->after('distribution_place');
            $table->string('party_name_snapshot', 120)->nullable()->after('party_id');
        });

        DB::table('intake_submissions')
            ->where('command', 'new_activation')
            ->whereNull('entity')
            ->whereNotNull('customer_party')
            ->update(['entity' => DB::raw('customer_party')]);

        DB::table('intake_submissions')
            ->where('command', 'new_activation')
            ->whereNull('package')
            ->whereNotNull('payload')
            ->orderBy('id')
            ->eachById(function (object $submission): void {
                $payload = json_decode((string) $submission->payload, true);
                $package = is_array($payload) ? ($payload['package'] ?? null) : null;
                if (in_array($package, ['100gb', 'unlimited'], true)) {
                    DB::table('intake_submissions')->where('id', $submission->id)->update(['package' => $package]);
                }
            }, 100, 'id', 'id');

        DB::table('intake_submissions')
            ->whereNull('party_name_snapshot')
            ->whereNotNull('party_id')
            ->orderBy('id')
            ->eachById(function (object $submission): void {
                $name = DB::table('intake_parties')->where('id', $submission->party_id)->value('name');
                if (is_string($name) && $name !== '') {
                    DB::table('intake_submissions')->where('id', $submission->id)->update(['party_name_snapshot' => $name]);
                }
            }, 100, 'id', 'id');
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn(['entity', 'distribution_place', 'package', 'party_name_snapshot']);
        });
    }
};
