<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Excel Lab configuration
|--------------------------------------------------------------------------
|
| Quotas, retention, allow-listed extensions, rate-limit knobs. Operational
| values only — no secrets here.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Storage roots
    |--------------------------------------------------------------------------
    |
    | All Excel Lab files live under storage/app/private/excel-lab. The
    | module uses realpath() prefix-checks so a misconfigured path can
    | never escape this root.
    |
    */
    'storage' => [
        'root_relative' => 'excel-lab',  // resolved against storage_path('app/private')
    ],

    /*
    |--------------------------------------------------------------------------
    | Allow-listed file extensions per kind
    |--------------------------------------------------------------------------
    */
    'extensions' => [
        'input'     => ['txt', 'csv', 'xlsx'],
        'reference' => ['xlsx'],
        'output'    => ['xlsx'],
        'preview'   => ['json'],
        'report'    => ['json'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Hard quotas
    |--------------------------------------------------------------------------
    */
    'quotas' => [
        'max_input_size_bytes'        => 25 * 1024 * 1024,  // 25 MB
        'max_records_per_job'         => 50_000,
        'max_concurrent_jobs_per_user' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Output and preview expire after `output_ttl_hours`. Input is deleted
    | immediately after processing UNLESS the user opted into retention at
    | upload time, in which case it lives for `input_retention_hours`.
    | The job row itself is retained for `job_row_retention_days` to
    | preserve audit headroom, then cascade-deleted with its outcomes.
    |
    */
    'retention' => [
        'output_ttl_hours'           => 24,
        'input_retention_hours'      => 24,
        'job_row_retention_days'     => 30,
        // Preview / confirm window. Short by design — the user is
        // expected to review the diff and Confirm or Cancel within
        // minutes. After expiry the job moves to `failed` with code
        // `preview_expired` and the saved plan is unlinked.
        'preview_ttl_minutes'        => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    */
    'rate_limit' => [
        'upload_per_hour'    => 10,
        'poll_per_minute'    => 60,
        'download_per_hour'  => 20,
        'admin_per_minute'   => 30,
    ],

];
