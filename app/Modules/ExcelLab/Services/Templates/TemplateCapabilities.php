<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Lightweight capability metadata exposed by every TemplateDefinition.
 *
 * Distinct from FormatContract::requiresPreview() / needsReferenceWorkbook(),
 * which are LIFECYCLE flags consulted by ProcessExcelJob to decide what
 * stages to run. Capabilities here are TEMPLATE-INTRINSIC traits a
 * format consults to populate its own answers — and that future
 * tooling (admin dashboards, UI hints, telemetry) can read directly
 * from a template without forcing every consumer through a format.
 *
 * Composition over giant objects: capabilities are a small,
 * focused value object, separate from columns, matchers, policies.
 *
 * Cleanup discipline: only fields with a real orchestrator/runtime
 * consumer ship. supportsDiffPreview / supportsPartialWrite /
 * requiresInspection were drafted with the second tool but had no
 * enforcement path; pulled until a real consumer needs them. Adding
 * them later is one new field on this object — no contract churn.
 */
final class TemplateCapabilities
{
    public function __construct(
        /**
         * If true, a format that consumes this template should pause
         * the pipeline at awaiting_confirm before any workbook write.
         * Today the only consumer is BulkPriceUpdateV1Format::
         * requiresPreview() — which is the lifecycle flag
         * ProcessExcelJob actually reads.
         */
        public readonly bool $supportsPreview = true,
    ) {}

    /** Default profile for a workbook-rewriting tool. */
    public static function defaultWriteTool(): self
    {
        return new self();
    }

    /** Read-only / inspection-style template profile. */
    public static function readOnly(): self
    {
        return new self(supportsPreview: false);
    }
}
