<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Audit;

/**
 * Stable action-name constants written to the `audit_events.action` column.
 * Action names are part of the audit contract — once written, they're
 * never renamed; new action variants ship as new constants.
 */
final class ExcelAuditActions
{
    public const MODULE = 'excel-lab';

    // Lifecycle
    public const JOB_CREATED         = 'excel-lab.job.created';
    public const JOB_STARTED         = 'excel-lab.job.started';
    public const JOB_PROCESSED       = 'excel-lab.job.processed';
    public const JOB_VERIFY_FAILED   = 'excel-lab.job.verify_failed';
    public const JOB_FAILED          = 'excel-lab.job.failed';

    // Preview / confirm
    public const JOB_PREVIEW_READY    = 'excel-lab.job.preview_ready';
    public const JOB_PREVIEW_VIEWED   = 'excel-lab.job.preview_viewed';
    public const JOB_CONFIRMED        = 'excel-lab.job.confirmed';
    public const JOB_CANCELLED        = 'excel-lab.job.cancelled';
    public const JOB_PREVIEW_EXPIRED  = 'excel-lab.job.preview_expired';

    // Inspector
    public const JOB_INSPECTED        = 'excel-lab.job.inspected';
    public const JOB_INSPECTION_VIEWED = 'excel-lab.job.inspection_viewed';

    // Surface visibility
    public const JOB_DOWNLOADED      = 'excel-lab.job.downloaded';

    // Pruner
    public const JOB_EXPIRED         = 'excel-lab.job.expired';
    public const JOB_INPUT_PRUNED    = 'excel-lab.job.input_pruned';
    public const JOB_ORPHAN_PRUNED   = 'excel-lab.job.orphan_pruned';

    // Format-registry misuse
    public const FORMAT_UNKNOWN      = 'excel-lab.format.unknown';

    // Cross-user (admin) surfaces
    public const JOB_CROSS_USER_VIEW     = 'excel-lab.job.cross_user_view';
    public const JOB_CROSS_USER_DOWNLOAD = 'excel-lab.job.cross_user_download';

    private function __construct() {}
}
