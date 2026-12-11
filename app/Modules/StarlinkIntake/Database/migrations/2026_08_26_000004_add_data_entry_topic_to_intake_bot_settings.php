<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where Data Entry is told that a completed request needs entering.
 *
 * The same Telegram group activation already posts to, and a topic of its own.
 * Data Entry work and activation dispatch are read by different people at
 * different moments, and mixing them means the operational thread fills with
 * items nobody there acts on while the people who do act on them scroll past
 * activations.
 *
 * ## A column, not an env var
 *
 * The Data Entry group id is env-only today
 * (`STARLINK_INTAKE_ACTIVATION_DATA_ENTRY_GROUP_ID`), which is why nobody can
 * change it without a deploy. The chat and topic ids for activation and billing
 * already live here, on the settings singleton, with an admin page that edits
 * them — so this is the smallest coherent field: one topic id, in the model
 * that already owns the related destinations.
 *
 * The chat id is deliberately NOT duplicated. The requirement is the same group
 * as activation, and a second copy of that id is a second thing to keep in step
 * — `ActivationDispatchService` and this would eventually disagree about which
 * group the estate uses.
 *
 * ## Nullable, and a missing value is a refusal
 *
 * Nullable because every estate has this unset until somebody fills it in, and
 * the release cannot wait for that. What it must NOT do is fall back: a Data
 * Entry item posted into the activation topic, or into General, is worse than
 * one not posted at all — it is read by the wrong people and quietly trains
 * them to ignore the thread. `DataEntryNotifier` refuses and logs instead, and
 * that refusal never rolls back the account change that earned it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_bot_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('data_entry_group_topic_id')
                ->nullable()
                ->after('billing_group_topic_id');
        });
    }

    public function down(): void
    {
        // Safe: routing configuration only. Dropping it stops Data Entry
        // notifications and changes nothing about the completions that
        // generated them, which are recorded on the account and in the queue.
        Schema::table('intake_bot_settings', function (Blueprint $table): void {
            $table->dropColumn('data_entry_group_topic_id');
        });
    }
};
