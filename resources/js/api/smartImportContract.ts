/**
 * The Smart Import panel's decisions, as pure functions.
 *
 * Deliberately import-free, like the other contract modules: it compiles and runs
 * under plain Node for `npm run test:contract` without dragging in axios or the
 * translation bundle. So it deals in *i18n keys* rather than Arabic text, and the
 * component does the lookup. That split buys something real — the return type is a
 * union of literal key names, so TypeScript refuses to build if a key is missing
 * from `ar`. A missing translation is a compile error, not a screen reading
 * "undefined".
 *
 * None of these functions is a security boundary. The server re-resolves scope when
 * an apply runs, so the worst a bug here can do is mislabel a row or offer a button
 * that then 403s. What they must get right is *honesty*: never imply authority the
 * capability block did not grant, and never make a truncated list look complete.
 */

/** The shapes these functions need, described structurally to avoid an import. */
export type PlanShape = {
    classifications: readonly unknown[];
    entities: readonly unknown[];
    distribution_places: readonly unknown[];
    /** Entity↔Place links the apply would add. A number, not a list. */
    assignments?: number;
};

export type CapabilityShape = {
    can_apply?: boolean;
    can_create_classifications?: boolean;
    can_create_entities?: boolean;
    can_create_distribution_places?: boolean;
    /** The ملاحظات column is permissioned separately from importing. */
    can_write_notes?: boolean;
    can_write_sensitive?: boolean;
};

export type RowShape = {
    status: string;
    reason?: string;
};

export type ReasonKey =
    | 'smart_import_reason_distribution_place_not_found'
    | 'smart_import_reason_requires_admin_hierarchy_creation'
    | 'smart_import_reason_classification_scope_violation'
    | 'smart_import_reason_distribution_place_scope_violation'
    | 'smart_import_reason_distribution_place_code_name_conflict'
    | 'smart_import_reason_inventory_service_status_invalid'
    | 'smart_import_reason_inactive_hierarchy'
    | 'smart_import_reason_ambiguous_exact_match'
    | 'smart_import_reason_invalid_public_code'
    | 'smart_import_reason_malformed_row'
    | 'smart_import_reason_account_identifier_conflict'
    | 'smart_import_reason_missing_account_number'
    | 'smart_import_reason_duplicate_account_number'
    | 'smart_import_reason_invalid_account_number'
    | 'smart_import_reason_invalid_device_type'
    | 'smart_import_reason_invalid_payment_due_date'
    | 'smart_import_reason_invalid_row_color'
    | 'smart_import_reason_conflicting_duplicate_account_number'
    | 'smart_import_reason_financial_value_unreadable'
    | 'smart_import_reason_financial_amount_missing'
    | 'smart_import_reason_financial_amount_invalid'
    | 'smart_import_reason_financial_value_ambiguous'
    | 'smart_import_reason_contradictory_hierarchy'
    | 'smart_import_reason_service_status_blocked_active_job'
    | 'smart_import_reason_service_status_blocked_serial_present'
    | 'smart_import_reason_service_status_blocked_activated'
    | 'smart_import_reason_unknown';

/**
 * A warning never stops an apply.
 *
 * Its own union and its own map, kept apart from `ReasonKey` for the same
 * reason the allocation report is: one is why a row was refused, the other
 * is what the importer decided on the operator's behalf. Rendering them in
 * one list would make a preserved branch look like a failure.
 */
export type WarningKey =
    | 'smart_import_warn_hierarchy_preserved_from_account'
    | 'smart_import_warn_hierarchy_cleared_by_blank'
    | 'smart_import_warn_distribution_place_needs_entity'
    | 'smart_import_warn_entity_needs_classification'
    | 'smart_import_warn_hierarchy_reset_by_move'
    | 'smart_import_warn_duplicate_rows_merged'
    | 'smart_import_warn_unknown';

export type RowStatusKey =
    | 'smart_import_row_merged'
    | 'smart_import_row_ready'
    | 'smart_import_row_needs'
    | 'smart_import_row_blocked'
    | 'smart_import_row_truncated';

/** Every blocked reason the server emits, mapped to its translation key. */
const REASON_KEYS: Record<string, ReasonKey> = {
    distribution_place_not_found: 'smart_import_reason_distribution_place_not_found',
    requires_admin_hierarchy_creation: 'smart_import_reason_requires_admin_hierarchy_creation',
    classification_scope_violation: 'smart_import_reason_classification_scope_violation',
    distribution_place_scope_violation: 'smart_import_reason_distribution_place_scope_violation',
    distribution_place_code_name_conflict: 'smart_import_reason_distribution_place_code_name_conflict',
    inactive_hierarchy: 'smart_import_reason_inactive_hierarchy',
    ambiguous_exact_match: 'smart_import_reason_ambiguous_exact_match',
    invalid_public_code: 'smart_import_reason_invalid_public_code',
    malformed_row: 'smart_import_reason_malformed_row',
    account_identifier_conflict: 'smart_import_reason_account_identifier_conflict',

    // Refused by the file reader, before hierarchy is considered at all.
    // Absent from this map until now, so every one of them reached the
    // operator as "unknown reason" — see AccountCsvReader::ROW_ERROR_CODES.
    missing_account_number: 'smart_import_reason_missing_account_number',
    duplicate_account_number: 'smart_import_reason_duplicate_account_number',
    invalid_account_number: 'smart_import_reason_invalid_account_number',
    invalid_device_type: 'smart_import_reason_invalid_device_type',
    invalid_payment_due_date: 'smart_import_reason_invalid_payment_due_date',
    invalid_row_color: 'smart_import_reason_invalid_row_color',
    inventory_service_status_invalid: 'smart_import_reason_inventory_service_status_invalid',

    // Two rows for one account that do not agree about what the account is.
    // A repeat that says the same thing is merged and warned about instead.
    conflicting_duplicate_account_number: 'smart_import_reason_conflicting_duplicate_account_number',

    // The money column. Unreadable blocks the row rather than being
    // ignored: a value parsed loosely becomes a fact nobody goes back to.
    financial_value_unreadable: 'smart_import_reason_financial_value_unreadable',
    financial_amount_missing: 'smart_import_reason_financial_amount_missing',
    financial_amount_invalid: 'smart_import_reason_financial_amount_invalid',
    financial_value_ambiguous: 'smart_import_reason_financial_value_ambiguous',
    contradictory_hierarchy: 'smart_import_reason_contradictory_hierarchy',

    // The domain refusing a row's جاهز للتفعيل, by pool rule. Absent from this
    // map until a production preview rendered one as «سبب غير معروف».
    service_status_blocked_active_job: 'smart_import_reason_service_status_blocked_active_job',
    service_status_blocked_serial_present: 'smart_import_reason_service_status_blocked_serial_present',
    service_status_blocked_activated: 'smart_import_reason_service_status_blocked_activated',
};

const WARNING_KEYS: Record<string, WarningKey> = {
    hierarchy_preserved_from_account: 'smart_import_warn_hierarchy_preserved_from_account',
    hierarchy_cleared_by_blank: 'smart_import_warn_hierarchy_cleared_by_blank',
    distribution_place_needs_entity: 'smart_import_warn_distribution_place_needs_entity',
    entity_needs_classification: 'smart_import_warn_entity_needs_classification',
    hierarchy_reset_by_move: 'smart_import_warn_hierarchy_reset_by_move',
    duplicate_rows_merged: 'smart_import_warn_duplicate_rows_merged',
};

/** Exported so a test can assert this map covers exactly the server's warnings. */
export const KNOWN_WARNINGS: readonly string[] = Object.keys(WARNING_KEYS);

/**
 * Columns the apply will not write, and why.
 *
 * A third map rather than a third meaning stuffed into the other two: these
 * are neither refusals nor decisions about hierarchy. The row applies and one
 * column does not, which an operator has to be told or they read the result
 * as the import losing data.
 */
export type WithheldKey =
    | 'smart_import_withheld_notes_permission_missing'
    | 'smart_import_withheld_sensitive_permission_missing'
    | 'allocation_change_skipped_activation_in_progress'
    | 'field_change_skipped_activation_in_progress'
    | 'smart_import_withheld_unknown';

const WITHHELD_KEYS: Record<string, WithheldKey> = {
    notes_permission_missing: 'smart_import_withheld_notes_permission_missing',
    sensitive_permission_missing: 'smart_import_withheld_sensitive_permission_missing',
    allocation_change_skipped_activation_in_progress: 'allocation_change_skipped_activation_in_progress',
    field_change_skipped_activation_in_progress: 'field_change_skipped_activation_in_progress',
};

/** Exported so a test can assert this map covers exactly the server's reasons. */
export const KNOWN_WITHHELD: readonly string[] = Object.keys(WITHHELD_KEYS);

export function withheldKey(reason: string): WithheldKey {
    return WITHHELD_KEYS[reason] ?? 'smart_import_withheld_unknown';
}

/** Same fallback rule as `reasonKey`: never echo an internal identifier. */
export function warningKey(warning: string): WarningKey {
    return WARNING_KEYS[warning] ?? 'smart_import_warn_unknown';
}

/**
 * Why stock did not reach the allocation queue, by reason code.
 *
 * A separate map from `REASON_KEYS` because these are not refusals — the row
 * imported. It simply did not do the thing the operator may have been expecting,
 * and the two belong in different places on the screen: one is an error, this is
 * a report.
 */
export type AllocationReasonKey =
    | 'allocation_not_requested_by_file'
    | 'allocation_blocked_classification_unresolved'
    | 'allocation_blocked_device_type_missing'
    | 'allocation_blocked_no_allocation_order'
    | 'allocation_blocked_pending_classification'
    | 'allocation_change_skipped_activation_in_progress'
    | 'field_change_skipped_activation_in_progress'
    | 'smart_import_reason_unknown';

const ALLOCATION_REASON_KEYS: Record<string, AllocationReasonKey> = {
    allocation_not_requested_by_file: 'allocation_not_requested_by_file',
    allocation_blocked_classification_unresolved: 'allocation_blocked_classification_unresolved',
    allocation_blocked_device_type_missing: 'allocation_blocked_device_type_missing',
    allocation_blocked_no_allocation_order: 'allocation_blocked_no_allocation_order',
    allocation_blocked_pending_classification: 'allocation_blocked_pending_classification',
    allocation_change_skipped_activation_in_progress: 'allocation_change_skipped_activation_in_progress',
    field_change_skipped_activation_in_progress: 'field_change_skipped_activation_in_progress',
};

/** Exported so a test can assert this map covers exactly the server's reasons. */
export const KNOWN_ALLOCATION_REASONS: readonly string[] = Object.keys(ALLOCATION_REASON_KEYS);

/**
 * The translation key for an allocation reason.
 *
 * Same rule as `reasonKey`: an unrecognised code reads as "unknown reason" and
 * never reaches the screen as a raw identifier.
 */
export function allocationReasonKey(reason: string): AllocationReasonKey {
    return ALLOCATION_REASON_KEYS[reason] ?? 'smart_import_reason_unknown';
}

/** Exported so a test can assert the map covers exactly the server's reasons. */
export const KNOWN_BLOCKED_REASONS: readonly string[] = Object.keys(REASON_KEYS);

/**
 * The translation key for a reason code.
 *
 * An unrecognised code falls back to the generic key rather than being echoed.
 * A future reason with no translation should read as "unknown reason" and never
 * leak an internal identifier onto an operator's screen.
 */
export function reasonKey(reason: string): ReasonKey {
    return REASON_KEYS[reason] ?? 'smart_import_reason_unknown';
}

export function rowStatusKey(row: RowShape): RowStatusKey {
    if (row.status === 'blocked') return 'smart_import_row_blocked';
    if (row.status === 'needs_hierarchy') return 'smart_import_row_needs';
    if (row.status === 'detail_truncated') return 'smart_import_row_truncated';
    if (row.status === 'duplicate_merged') return 'smart_import_row_merged';
    return 'smart_import_row_ready';
}

export function planTotal(plan: PlanShape | null): number {
    if (plan === null) return 0;
    return plan.classifications.length + plan.entities.length + plan.distribution_places.length;
}

/**
 * Whether the plan asks for a creation this actor cannot make.
 *
 * Used to warn, not to hide. Those rows come back blocked either way, and an
 * operator is better served by "these rows need authority you do not have" than by
 * a silently shorter list they cannot account for.
 *
 * Checked per level rather than in aggregate: an actor may create places but not
 * classifications, and a plan needing only places must not raise the warning.
 *
 * Absent capability fields read as *not granted*. That default matters — a stripped
 * or malformed response must not silently look permissive.
 */
export function planNeedsMissingAuthority(plan: PlanShape | null, capabilities: CapabilityShape): boolean {
    if (plan === null) return false;

    return (plan.classifications.length > 0 && capabilities.can_create_classifications !== true)
        || (plan.entities.length > 0 && capabilities.can_create_entities !== true)
        || (plan.distribution_places.length > 0 && capabilities.can_create_distribution_places !== true);
}

/**
 * Whether the apply button should be offered.
 *
 * `can_apply` is the server's answer. The extra condition is that at least one row
 * would actually be written — offering apply on a file where every row is blocked
 * invites the operator to press a button that does nothing.
 */
export function canOfferApply(capabilities: CapabilityShape, validRows: number): boolean {
    return capabilities.can_apply === true && validRows > 0;
}
