<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Database\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives a submission the classification its sender files under.
 *
 * Written when the sender's assignment lived in `party_id`; it reads
 * `classification_id` now, because that is the column both sides own. The class
 * name is unchanged so the migrations that call it keep working — it is renamed
 * with the contract release.
 *
 * Only fills a null. A submission whose classification was set deliberately, or
 * corrected by hand afterwards, is left exactly as it is.
 */
final class BackfillIntakeSubmissionParties
{
    public function __invoke(): void
    {
        if (! Schema::hasColumn('intake_senders', 'classification_id')
            || ! Schema::hasColumn('intake_submissions', 'classification_id')) {
            return;
        }

        DB::table('intake_submissions')
            ->whereNull('intake_submissions.classification_id')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('intake_senders')
                    ->whereColumn('intake_senders.telegram_id', 'intake_submissions.sender_telegram_id')
                    ->whereNotNull('intake_senders.classification_id');
            })
            ->update([
                'classification_id' => DB::raw(
                    '(select intake_senders.classification_id from intake_senders '
                    .'where intake_senders.telegram_id = intake_submissions.sender_telegram_id limit 1)'
                ),
            ]);
    }
}
