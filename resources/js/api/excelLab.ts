import { api } from './client';
import { ar } from '../i18n/ar';

/**
 * Excel Lab — typed API client.
 */

export interface ExcelLabHealth {
    status: 'ok';
    module: 'excel-lab';
}

export type ExcelJobState =
    | 'queued'
    | 'parsing'
    | 'matching'
    | 'previewing'
    | 'awaiting_confirm'
    | 'writing'
    | 'verifying'
    | 'ready'
    | 'failed';

export type OutcomeStatus = 'matched' | 'unmatched' | 'ambiguous' | 'conflict' | 'error';

export interface InputRetention {
    opted_in: boolean;
    retained_until: string | null;
    deleted_at: string | null;
}

export interface ExcelJob {
    uuid: string;
    format_key: string;
    format_version: string;
    state: ExcelJobState;
    is_terminal: boolean;
    failure_code: string | null;
    parsed_count: number;
    matched_count: number;
    ambiguous_count: number;
    conflict_count: number;
    error_count: number;
    superseded_count: number;
    duration_ms: number | null;
    started_at: string | null;
    completed_at: string | null;
    output_size: number | null;
    output_expires_at: string | null;
    has_output: boolean;
    has_unverified_output: boolean;
    preview_expires_at: string | null;
    awaiting_confirm: boolean;
    input_retention: InputRetention;
    is_inspection: boolean;
    has_inspection_report: boolean;
}

export type RiskSeverity = 'high' | 'medium' | 'low' | 'info';

export interface RiskFlag {
    code: string;
    severity: RiskSeverity;
    detail?: string;
}

export interface SheetSummary {
    name: string;
    hidden: boolean;
    state: string;
    max_row: number;
    max_column: number;
    merged_count: number;
    formula_count: number;
    header_row_guess: number | null;
    header_values: { column: string; value: string }[];
}

export interface NamedRange {
    name: string;
    value: string;
}

export interface InspectionReport {
    job_uuid: string;
    original_extension: string;
    has_macros: boolean;
    has_external_links: boolean;
    sheets: SheetSummary[];
    named_ranges: NamedRange[];
    external_link_urls: string[];
    risk_flags: RiskFlag[];
    total_sheets: number;
    hidden_sheets: number;
    total_cells: number;
    total_formulas: number;
    total_merged_ranges: number;
}

export interface DiffEntry {
    sheet: string;
    column: string;
    row: number;
    existing: string;
    planned: string;
    mode: 'overwrite' | 'merge_append_dedupe';
    will_change: boolean;
}

export interface DiffPreview {
    job_uuid: string;
    sheet: string;
    changed_count: number;
    unchanged_count: number;
    entries: DiffEntry[];
    entries_truncated: boolean;
    preview_expires_at: string | null;
}

export interface OutcomeSampleEntry {
    record_index: number;
    detail_code: string | null;
}

export interface OutcomeBucket {
    count: number;
    sample: OutcomeSampleEntry[];
    sample_truncated: boolean;
}

export interface OutcomeBreakdown {
    job_uuid: string;
    state: ExcelJobState;
    parsed_count: number;
    superseded_count: number;
    sample_per_status: number;
    buckets: Record<OutcomeStatus, OutcomeBucket>;
}

export interface PaginatedJobs {
    data: ExcelJob[];
    meta: {
        total: number;
        per_page: number;
        current_page: number;
        last_page: number;
    };
}

interface JobEnvelope { data: ExcelJob; }
interface DiffEnvelope { data: DiffPreview; }
interface OutcomesEnvelope { data: OutcomeBreakdown; }

export async function fetchExcelLabHealth(): Promise<ExcelLabHealth> {
    const { data } = await api.get<ExcelLabHealth>('/api/excel-lab/health');
    return data;
}

export async function uploadExcelLabJob(args: {
    formatKey: string;
    input: File;
    reference?: File | null;
    retainInput?: boolean;
}): Promise<ExcelJob> {
    const form = new FormData();
    form.append('format_key', args.formatKey);
    form.append('input', args.input);
    if (args.reference) form.append('reference', args.reference);
    form.append('retain_input', args.retainInput ? '1' : '0');

    const { data } = await api.post<JobEnvelope>('/api/excel-lab/jobs', form, {
        headers: { 'Content-Type': 'multipart/form-data' },
    });
    return data.data;
}

export async function fetchExcelLabJob(uuid: string): Promise<ExcelJob> {
    const { data } = await api.get<JobEnvelope>(`/api/excel-lab/jobs/${uuid}`);
    return data.data;
}

export async function fetchExcelLabPreview(uuid: string): Promise<DiffPreview> {
    const { data } = await api.get<DiffEnvelope>(`/api/excel-lab/jobs/${uuid}/preview`);
    return data.data;
}

export async function fetchExcelLabOutcomes(uuid: string): Promise<OutcomeBreakdown> {
    const { data } = await api.get<OutcomesEnvelope>(`/api/excel-lab/jobs/${uuid}/outcomes`);
    return data.data;
}

export async function confirmExcelLabJob(uuid: string): Promise<ExcelJob> {
    const { data } = await api.post<JobEnvelope>(`/api/excel-lab/jobs/${uuid}/confirm`);
    return data.data;
}

export async function cancelExcelLabJob(uuid: string): Promise<ExcelJob> {
    const { data } = await api.post<JobEnvelope>(`/api/excel-lab/jobs/${uuid}/cancel`);
    return data.data;
}

export async function fetchMyExcelLabJobs(args: { page?: number; perPage?: number } = {}): Promise<PaginatedJobs> {
    const params = new URLSearchParams();
    if (args.page)    params.set('page', String(args.page));
    if (args.perPage) params.set('per_page', String(args.perPage));
    const qs = params.toString();
    const { data } = await api.get<PaginatedJobs>(`/api/excel-lab/jobs${qs ? '?' + qs : ''}`);
    return data;
}

export async function fetchAdminExcelLabJobs(args: { page?: number; perPage?: number; state?: string } = {}): Promise<PaginatedJobs> {
    const params = new URLSearchParams();
    if (args.page)    params.set('page', String(args.page));
    if (args.perPage) params.set('per_page', String(args.perPage));
    if (args.state)   params.set('state', args.state);
    const { data } = await api.get<PaginatedJobs>(`/api/excel-lab/admin/jobs?${params.toString()}`);
    return data;
}

export function excelLabDownloadUrl(uuid: string): string {
    return `/api/excel-lab/jobs/${uuid}/download`;
}

interface InspectionEnvelope { data: InspectionReport; }

export async function uploadExcelLabInspection(args: { input: File; retainInput?: boolean }): Promise<ExcelJob> {
    const form = new FormData();
    form.append('input', args.input);
    form.append('retain_input', args.retainInput ? '1' : '0');
    const { data } = await api.post<JobEnvelope>('/api/excel-lab/inspect', form, {
        headers: { 'Content-Type': 'multipart/form-data' },
    });
    return data.data;
}

export async function fetchExcelLabInspection(uuid: string): Promise<InspectionReport> {
    const { data } = await api.get<InspectionEnvelope>(`/api/excel-lab/jobs/${uuid}/inspection`);
    return data.data;
}

export function excelLabUnverifiedDownloadUrl(uuid: string): string {
    return `/api/excel-lab/admin/jobs/${uuid}/unverified-download`;
}

/**
 * Maps confirm/preview/cancel error codes to user-facing Arabic.
 * Falls back to friendlyMessage's default behaviour (response.data.message
 * or the supplied fallback) when the code is unknown.
 *
 * Use INSTEAD of friendlyMessage for the confirm/cancel/preview catch
 * blocks so codes like `preview_not_available` and `preview_expired`
 * surface as actionable Arabic instead of the raw translation key.
 */
export function excelLabErrorMessage(err: unknown, fallback: string): string {
    const e = err as { response?: { status?: number; data?: { code?: string } } };
    const code = e?.response?.data?.code;
    switch (code) {
        case 'preview_not_available':
            return 'انتهت صلاحية المعاينة أو لم تعد متاحة. الرجاء إعادة رفع الملفات وتشغيل المعالجة من جديد.';
        case 'preview_expired':
            return 'انتهت مهلة المعاينة قبل التأكيد. الرجاء إعادة رفع الملفات لإنشاء معاينة جديدة.';
        case 'preview_missing':
            return 'تعذّر العثور على بيانات المعاينة على الخادم. الرجاء إعادة المحاولة.';
        case 'preview_corrupt':
            return 'بيانات المعاينة تالفة. الرجاء إعادة رفع الملفات.';
        case 'job_not_found':
            return 'لم يعد بالإمكان العثور على هذه المهمة.';
    }
    return fallback;
}

/**
 * For a confirm 409 the server includes the actual job state. If it
 * is `ready`, the previous confirm click already finalized the job —
 * the user's data is saved. The SPA should re-fetch the job rather
 * than show an error. Returns the state when present, else null.
 */
export function extractConflictState(err: unknown): ExcelJobState | null {
    const e = err as { response?: { status?: number; data?: { state?: string } } };
    const status = e?.response?.status;
    const state = e?.response?.data?.state;
    if (status !== 409 || typeof state !== 'string') return null;
    return state as ExcelJobState;
}

/**
 * Translate a job lifecycle state to friendly Arabic.
 *
 * Single source of truth for the three previously-duplicated inline
 * `translateState` copies (JobStatePill, AdminExcelLabJobsPage,
 * MyExcelLabJobsPage). Unknown tokens fall back to a generic Arabic
 * label — never the raw machine token.
 */
export function translateJobState(state: ExcelJobState | string): string {
    switch (state) {
        case 'queued':           return ar.excel_state_queued;
        case 'parsing':          return ar.excel_state_parsing;
        case 'matching':         return ar.excel_state_matching;
        case 'previewing':       return ar.excel_state_previewing;
        case 'awaiting_confirm': return ar.excel_state_awaiting_confirm;
        case 'writing':          return ar.excel_state_writing;
        case 'verifying':        return ar.excel_state_verifying;
        case 'ready':            return ar.excel_state_ready;
        case 'failed':           return ar.excel_state_failed;
        default:                 return ar.excel_state_generic;
    }
}

/**
 * Translate an outcome status bucket label (matched / unmatched /
 * ambiguous / conflict / error) to friendly Arabic.
 */
export function translateOutcomeStatus(status: OutcomeStatus | string): string {
    switch (status) {
        case 'matched':   return ar.excel_outcome_matched;
        case 'unmatched': return ar.excel_outcome_unmatched;
        case 'ambiguous': return ar.excel_outcome_ambiguous;
        case 'conflict':  return ar.excel_outcome_conflict;
        case 'error':     return ar.excel_outcome_error;
        default:          return ar.excel_outcome_error;
    }
}

/**
 * Per-record detail codes attached to outcome samples. Most codes are
 * dynamic (e.g. `ambiguous_*`, `by_*`, `parse_error_line_*`); only the
 * stable ones are mapped. Unknown / dynamic codes fall back to a generic
 * Arabic phrase — never the raw code.
 */
export function detailCodeToArabic(code: string | null | undefined): string {
    if (!code) return ar.excel_detail_generic;
    switch (code) {
        case 'template_unmatched': return ar.excel_detail_template_unmatched;
        case 'sku_format':         return ar.excel_detail_sku_format;
        case 'price_not_numeric':  return ar.excel_detail_price_not_numeric;
        case 'sku_duplicate':      return ar.excel_detail_sku_duplicate;
        case 'by_sku':             return ar.excel_detail_by_sku;
        default:                   return ar.excel_detail_generic;
    }
}

/**
 * Inspector risk-flag codes → friendly Arabic. Unknown codes fall back to
 * a generic Arabic sentence (never the raw code).
 */
export function translateRiskCode(code: string | null | undefined): string {
    switch (code) {
        case 'macro_detected':          return ar.excel_risk_macro_detected;
        case 'external_links_detected': return ar.excel_risk_external_links_detected;
        case 'oversized':               return ar.excel_risk_oversized;
        case 'many_hidden_sheets':      return ar.excel_risk_many_hidden_sheets;
        case 'suspicious_named_range':  return ar.excel_risk_suspicious_named_range;
        default:                        return ar.excel_risk_generic;
    }
}

/**
 * Sheet visibility state (`visible` / `hidden` / `veryHidden`) → friendly
 * Arabic. Unknown states fall back to the generic visible label.
 */
export function sheetVisibilityToArabic(state: string | null | undefined): string {
    switch (state) {
        case 'hidden':     return ar.excel_sheet_hidden;
        case 'veryHidden': return ar.excel_sheet_very_hidden;
        case 'visible':    return ar.excel_sheet_visible;
        default:           return ar.excel_sheet_visible;
    }
}

/** Stable failure codes the server can emit → friendly Arabic message. */
export function failureCodeToArabic(code: string | null | undefined): string {
    if (!code) return ar.excel_failure_generic;
    switch (code) {
        case 'verify_failed':                return ar.excel_failure_verify_failed;
        case 'preview_expired':              return ar.excel_failure_preview_expired;
        case 'preview_missing':              return ar.excel_failure_preview_missing;
        case 'preview_corrupt':              return ar.excel_failure_preview_corrupt;
        case 'cancelled':                    return ar.excel_failure_cancelled;
        case 'input_missing':                return ar.excel_failure_input_missing;
        case 'reference_missing':            return ar.excel_failure_reference_missing;
        case 'processing_exception':         return ar.excel_failure_processing_exception;
        case 'finalize_exception':           return ar.excel_failure_finalize_exception;
        case 'worker_died':                  return ar.excel_failure_worker_died;
        case 'output_path_invalid':          return ar.excel_failure_output_path_invalid;
        case 'preview_path_invalid':         return ar.excel_failure_preview_path_invalid;
        case 'preview_write_failed':         return ar.excel_failure_preview_write_failed;
        case 'preview_atomic_rename_failed': return ar.excel_failure_preview_atomic_rename_failed;
        case 'write_without_reference':      return ar.excel_failure_write_without_reference;
        case 'preview_without_reference':    return ar.excel_failure_preview_without_reference;
        default:                             return ar.excel_failure_generic;
    }
}
