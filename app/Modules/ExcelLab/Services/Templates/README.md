# Excel Lab — Template Foundation

## Status

The ExcelLab module is unmounted in production (`EXCEL_LAB_ENABLED`, default
false) and its tests run from `phpunit.excel-lab.xml`; see
`docs/project/DECISIONS.md` for what re-enabling it needs.

Foundation only — code-defined templates, no DB store, no UI, no AI mapping.
No production tool uses templates yet. `inventory-update-v1` keeps its
hardcoded geometry. Future tools (e.g. `inventory-update-v2`,
`bulk-price-update-v1`) compose a `TemplateDefinition` internally.

## Why this exists

Without templates, every new write-tool reinvents:
* the column geometry (which letter is `serial_number` in this workbook?),
* the validation rules (`numeric` / `not_empty` / `regex`),
* the protection policy (which columns must never be written?),
* and the verification policy.

The Template foundation moves those concerns out of each format and
into a small set of reusable contracts and value objects, in
**logical** column terms (`serial_number`, never `Sheet1!C`).

## Layering

```
                FormatContract (orchestrator-facing — parse/match/plan)
                       │
                       │ a format INSTANTIATES a TemplateDefinition
                       ▼
                TemplateDefinition  ──── TemplateMatcher (strategy)
                  │   │   │   │
                  │   │   │   └─ TemplateProtectionPolicy
                  │   │   └───── TemplateVerificationPolicy
                  │   └───────── TemplateValidationRule (per-column)
                  └─────────────  TemplateColumn  →  TemplateColumnMap (runtime)
                                                            │
                                                            ▼
                                                  Excel coordinates
```

`FormatContract` is the contract with the orchestrator. The Template
layer sits **inside** a format implementation. A format wires:

```
$result = $template->matcher()->match($template, $reader);   // → TemplateColumnMap
foreach ($parsed as $record) {
    foreach ($template->columns() as $col) {
        if ($col->isWritable() && $template->protectionPolicy()->isWritable($col->key)) {
            $coord = $result->map->coordinate($col->key, $referenceRow);
            // emit a WritePlan entry
        }
    }
}
```

## Logical-key discipline

The contract surface uses logical keys exclusively. Excel column
letters appear only inside `TemplateColumnMap` and at the boundary
when emitting `WritePlan` entries. Searching the codebase for
`'Sheet1!'` should never find a logical concern; finding column
letters means you are at the workbook boundary.

## Versioning

Templates carry a versioned key (`demo-simple-template-v1`,
`inventory-update-v2`). v2 is a NEW class — never mutate v1.
Old jobs reproduce against the same code they originally ran on.

## Static / code-defined only

`TemplateRegistry` is in-memory. Tools register their template in
`ModuleServiceProvider::register()`. No DB-driven builder, no UI, no
user-supplied templates. This is deliberate — accepting templates
from untrusted input would open formula-evaluation / regex-DoS / etc.
attack surface that we are not ready to harden against.

## Workbook fingerprint

`WorkbookFingerprinter` consumes an `InspectionReport` (already
audit-safe, already-bomb-defended) and produces a stable
`WorkbookFingerprint`. Cell DATA does not affect the fingerprint —
only structural shape does. Used for:

* future drift detection (has the workbook changed structurally?),
* future template compatibility checks (does this workbook fit the
  template's expected shape?),
* future safer imports.

The fingerprint algorithm is versioned (`v1-sha256`); a future v2
algorithm tags every signature so stored fingerprints from older
algorithms can be regenerated cleanly.

## Audit safety

Templates and their value objects DO surface header text, sheet
names, and named-range names — but ONLY to the user who uploaded the
file. None of those reach `audit_events.metadata`:

* Aggregate counts only (matched, unmatched, etc).
* `WorkbookFingerprint::toAuditCounts()` returns
  `{algorithm, fingerprint_short}` — not the components, not the
  headers used to derive it.
* The existing `ExcelAuditMetadata::sanitize` deny-list still applies
  on top of any metadata that goes through `AuditLogger`.

## Process boundary

No file in `Services/Templates/` imports `PhpOffice\PhpSpreadsheet`.
`ProcessingBoundaryTest` enforces the boundary across the module —
templates touch workbooks only through the `WorkbookReaderContract`
or by consuming an already-built `InspectionReport`.

## What's deliberately not here

* Visual / no-code template builder.
* DB-driven template store.
* AI-assisted column mapping.
* Per-row conditional protection.
* Multi-sheet templates with cross-sheet rules.
* Template inheritance / composition.

These are explicit non-goals at the foundation stage. Each unlocks a
new attack surface or a complex correctness story that we are not
ready to commit to before a real tool needs it.

---

## Operating principles (pinned)

Four load-bearing decisions for the platform shape. When adding a new
tool or a new abstraction, check the change against each one before
merging.

### 1. inventory-update-v1 stays non-template-backed on purpose

It's the stable reference implementation — the working translation of
the original Python script, frozen by spec. The team validates new
abstractions against its real-world data; if templates regressed it
silently, we'd lose the only ground-truth comparison point.
Migrating it is a future cleanup pass, NOT a foundation pass. Until
then both shapes coexist: hardcoded geometry (v1) and template-driven
(v2 onward, e.g. `bulk-price-update-v1`).

### 2. Templates are static / code-defined

A template is a PHP class, registered in `ModuleServiceProvider::
register()` at boot. No DB store, no UI, no user-supplied template
input. This is a security choice as much as a complexity choice: a
DB-driven template would let user input become code paths (regex
eval, formula injection on named ranges, header-injection attacks
against matchers). We are not ready to harden against that threat
model and explicitly will not, until a real product need forces the
conversation. Code-defined keeps every template reviewable in git.

### 3. Logical column keys are mandatory

Excel column letters appear in exactly one place — `TemplateColumnMap`
— and at the boundary when emitting `WritePlan` entries. Every other
layer (formats, matchers, validation rules, protection policies,
audit) uses logical keys (`serial_number`, `sku`, `price`). This
discipline lets a workbook drift its column order without breaking a
template, makes diffs reviewable in human terms, and makes the audit
trail robust to geometry changes. `TemplateColumn::__construct`
rejects keys that don't match `[a-z][a-z0-9_]*` so a contributor
can't smuggle Excel coordinates into the logical layer by accident.

### 4. The abstraction stops before runtime / no-code builders

The line is drawn deliberately: this layer covers code-defined
templates, code-defined matchers, code-defined rules. Anything
beyond — visual template builders, runtime template editing,
AI-assisted mapping, drag/drop workflows — is a different product
with a different threat model. We will not build over this line
until:

* a third real template-driven tool has shipped,
* operational feedback confirms the static shape is friction in
  practice (not just theoretically limiting),
* the trust model for accepting user-supplied templates has been
  designed (sandboxing, regex-DoS hardening, formula-eval banning).

Until those preconditions are met, every feature request that points
toward "let users define their own template" is answered with a
polite no plus a pointer to this section.
