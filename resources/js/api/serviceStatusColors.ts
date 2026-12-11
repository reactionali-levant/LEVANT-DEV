/**
 * The owner's status-derived cell colours for the accounts table.
 *
 * Mirrored from `app/Modules/Accounts/Services/ServiceStatusCellPalette.php`
 * — a contract test compares the two maps value for value, which is the only
 * reason it is safe to write the colours down twice. The backend file is the
 * authority; this one follows.
 *
 * Presentation, never business state: the canonical `service_status` decides,
 * exactly two cells are painted (the account-number cell and the status
 * cell), unspecified cells get NO fill, and `row_color` — the
 * operator-authored whole-row highlight — is a separate concept these
 * helpers never read.
 */

export interface StatusCellColors {
    accountCell?: string;
    statusCell?: string;
}

export const SERVICE_STATUS_COLORS: Record<string, StatusCellColors> = {
    'فعال': { accountCell: '#BF8F00', statusCell: '#00B050' },
    'إيقاف مؤقت': { accountCell: '#ED7D31', statusCell: '#ED7D31' },
    'محظور': { accountCell: '#C00000', statusCell: '#C00000' },
    'غير مفعل بعد': { accountCell: '#92D050' },
    'مفعل من قبل الجهة': { accountCell: '#305496', statusCell: '#305496' },
};

/** Fills that are light enough to need dark text for contrast. */
const LIGHT_FILLS = new Set(['#92D050']);

export function statusCellColors(status: string | null | undefined): StatusCellColors {
    return SERVICE_STATUS_COLORS[(status ?? '').trim()] ?? {};
}

/** Assignable to React.CSSProperties; kept import-free for the Node contract test. */
export interface StatusCellInlineStyle {
    backgroundColor: string;
    color: string;
}

/**
 * The inline style for one of the two coloured cells, or undefined so an
 * unspecified cell keeps the table's own background untouched.
 */
export function statusCellStyle(
    status: string | null | undefined,
    cell: keyof StatusCellColors,
): StatusCellInlineStyle | undefined {
    const fill = statusCellColors(status)[cell];
    if (fill === undefined) {
        return undefined;
    }

    return {
        backgroundColor: fill,
        color: LIGHT_FILLS.has(fill) ? '#1F2937' : '#FFFFFF',
    };
}
