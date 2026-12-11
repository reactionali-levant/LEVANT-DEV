<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * The contract every Excel Lab template implements.
 *
 * A template DESCRIBES the expected shape of a reference workbook
 * (sheet, columns, validation, protection, verification). It does NOT
 * itself read or write workbooks — those concerns stay with the
 * existing WorkbookReader / Writer / Verifier contracts. A format
 * (e.g. a future inventory-update-v2) wires a TemplateDefinition to
 * those contracts to produce match → validate → plan → write.
 *
 * Versioning: the `key()` is versioned (`inventory-update-v2`); a v3
 * is a NEW class. This file contract is intentionally narrow — most
 * data lives in the column list — so a v2 vs v3 diff stays small and
 * reviewable.
 *
 * Static-only for now: no DB-driven template builder, no user-supplied
 * templates. Templates are PHP classes, registered in code via
 * TemplateRegistry::register() at boot.
 */
interface TemplateDefinition
{
    /** Versioned identifier, e.g. "inventory-update-v2". */
    public function key(): string;

    /** Format-style version aligned with the key. */
    public function version(): string;

    /** Arabic display name for the SPA. */
    public function displayName(): string;

    /**
     * Sheet names the matcher should consider, in priority order.
     * Empty array = "use the active sheet".
     *
     * @return array<int, string>
     */
    public function expectedSheetNames(): array;

    /**
     * Header row 1-based. Templates whose header row is fixed by
     * convention pin a number; templates that auto-detect return
     * null and the matcher derives the row from the header probe.
     */
    public function headerRow(): ?int;

    /**
     * @return array<int, TemplateColumn>
     */
    public function columns(): array;

    public function matcher(): TemplateMatcher;

    public function protectionPolicy(): TemplateProtectionPolicy;

    public function verificationPolicy(): TemplateVerificationPolicy;

    /**
     * Lightweight capability metadata. Distinct from FormatContract
     * lifecycle flags — capabilities are intrinsic traits of THIS
     * template, consulted by formats and future tooling.
     */
    public function capabilities(): TemplateCapabilities;
}
