import { CSSProperties, ReactNode } from 'react';
import { type UnifiedAccount } from '../api/accounts';
import { statusCellStyle } from '../api/serviceStatusColors';
import { ar } from '../i18n/ar';

/**
 * How each accounts-table column is labelled and rendered.
 *
 * The column *order* is not here — the server sends it (`column_order`), so the
 * order declared in AccountCapabilities::COLUMN_ORDER and the order shipped cannot drift.
 * This map only says how to draw a column once the server has said to draw it.
 *
 * Cell formatting follows the Levant Link table it replaces: identifiers are
 * monospace, forced LTR and never wrapped; names and notes wrap; the due date is
 * `YYYY-MM-DD`; statuses are badges.
 */

export type AccountColumnKey = string;

type ColumnDef = {
    label: string;
    /** Extra class on both the `th` and the `td`. */
    className?: string;
    /** Rendered for a data row. `operations` and `account_number` are special-cased by the table. */
    cell: (account: UnifiedAccount) => ReactNode;
    /**
     * Inline style for the `td`, derived from the row. Today only the status
     * cell uses it, for the owner's status-derived fills — presentation from
     * canonical `service_status`, never from `row_color`.
     */
    cellStyle?: (account: UnifiedAccount) => CSSProperties | undefined;
};

/** A value that copies to the clipboard on click, kept readable in an RTL row. */
export function Identifier({ value }: { value: string | null }) {
    if (value === null || value === '') return <span className="muted">—</span>;

    return (
        <button
            type="button"
            className="accounts-copy"
            title={ar.accounts_copy_hint}
            onClick={() => { void navigator.clipboard?.writeText(value); }}
        >
            <bdi className="accounts-mono">{value}</bdi>
        </button>
    );
}

/**
 * The two plan values the activation workflow stores, as a human reads them.
 *
 * The PHP side of this is `App\Modules\Accounts\ValueObjects\AccountPackage`
 * and `AccountPackageTest` pins both spellings against it. Anything else — an
 * unrecognised value, a historical null — renders as the dash `text()` already
 * gives every unknown field, so a stray string never reaches the table looking
 * like a plan we sell.
 */
function packageLabel(value: string | null): string | null {
    const stored = (value ?? '').trim().toLowerCase();

    if (stored === '100gb') return '100 GB';
    if (stored === 'unlimited') return 'غير محدود';
    if (stored === 'commercial') return 'الباقة التجارية المختارة';

    return null;
}

function text(value: string | null | undefined): ReactNode {
    return value === null || value === undefined || value === '' ? <span className="muted">—</span> : value;
}

function date(value: string | null): ReactNode {
    if (value === null || value === '') return <span className="muted">—</span>;
    const parsed = new Date(value);
    // Levant Link rendered the due date with toLocaleDateString('en-CA'), which
    // is YYYY-MM-DD. Same shape, and it sorts and scans predictably.
    return <bdi className="accounts-mono">{Number.isNaN(parsed.getTime()) ? value : parsed.toISOString().slice(0, 10)}</bdi>;
}

/**
 * A hierarchy level: the canonical name, or the unresolved imported value kept
 * clearly marked as not being a linked record.
 */
export function hierarchyCell(name: string | null, pendingName: string | null, isActive: boolean | null): ReactNode {
    if (name !== null && name !== '') {
        return (
            <span>
                {name}
                {isActive === false && <span className="badge badge-warn accounts-table__badge">{ar.hierarchy_inactive}</span>}
            </span>
        );
    }
    if (pendingName !== null && pendingName !== '') {
        return <span className="badge badge-warn" title={ar.accounts_pending_hint}>{pendingName}</span>;
    }
    return <span className="muted">—</span>;
}

const DEVICE_TYPE_LABELS: Record<string, string> = {
    standard: ar.accounts_device_standard,
    mini: ar.accounts_device_mini,
};

/*
 * The allocation badge's labels and tones went with its column.
 *
 * They coloured available / reserved / activated / disabled so an operator
 * could see at a glance which accounts were free to hand out. Activation V2
 * answers that question with `service_status`, which carries its own palette
 * (`serviceStatusColors`) — keeping a second, frozen colour scheme for the
 * same question is how two columns come to contradict each other.
 */

export const ACCOUNT_COLUMNS: Record<AccountColumnKey, ColumnDef> = {
    account_number: { label: ar.accounts_account_number, className: 'accounts-col--identity', cell: () => null },
    /*
     * رمز الأمين, beside the account number rather than twelve columns away.
     * Reconciling with Finance's program means quoting the pair — our number
     * and theirs — so the two sit together. The server decides the order
     * (`AccountCapabilities::COLUMN_ORDER`); this map only says how a cell
     * renders.
     *
     * `Identifier` is the same treatment S/N, KIT, UT and ACC get: monospaced,
     * copyable, and never reformatted. It is a string of characters, not a
     * number — a leading zero is part of the code.
     */
    ameen_code: { label: ar.accounts_ameen_code, className: 'accounts-col--id', cell: (a) => <Identifier value={a.ameen_code ?? null} /> },

    // ---- Levant Link parity block ----------------------------------------
    device_type: {
        label: ar.accounts_type,
        cell: (a) => blank(a.device_type)
            ? <span className="muted">—</span>
            // Same rule as the allocation status below: an unnamed value is
            // shown as unknown, not as its raw enum. `standard` in Latin script
            // on an Arabic screen reads as a fault rather than as data.
            // Its own label. This read `accounts_allocation_unknown` ("حالة غير
            // معروفة") — an unrecognised device type is not a status.
            : <span className="badge badge-soft">{DEVICE_TYPE_LABELS[a.device_type] ?? ar.accounts_device_unknown}</span>,
    },
    account_name: { label: ar.accounts_account_name, className: 'accounts-col--name', cell: (a) => text(a.account_name) },
    serial_number: { label: ar.accounts_serial, className: 'accounts-col--id', cell: (a) => <Identifier value={a.serial_number} /> },
    kit_number: { label: ar.accounts_kit, className: 'accounts-col--id', cell: (a) => <Identifier value={a.kit_number} /> },
    ut_number: { label: ar.accounts_ut, className: 'accounts-col--id', cell: (a) => <Identifier value={a.ut_number} /> },
    acc_number: { label: ar.accounts_acc, className: 'accounts-col--id', cell: (a) => <Identifier value={a.acc_number} /> },
    classification: {
        label: ar.accounts_classification,
        cell: (a) => hierarchyCell(a.classification_name, a.pending_classification_name, a.classification_is_active),
    },
    entity: {
        label: ar.accounts_entity,
        cell: (a) => hierarchyCell(a.entity_name, a.pending_entity_name, a.entity_is_active),
    },
    distribution_place: {
        label: ar.accounts_distribution_place,
        cell: (a) => hierarchyCell(a.distribution_place_name, a.pending_distribution_place_name, a.distribution_place_is_active),
    },
    payment_due_date: { label: ar.accounts_payment_due, className: 'accounts-col--date', cell: (a) => date(a.payment_due_date) },
    financial_status: {
        label: ar.accounts_financial_status,
        cell: (a) => blank(a.financial_status)
            ? <span className="muted">—</span>
            : <span className="badge badge-soft">{a.financial_status}</span>,
    },
    financial_value: {
        label: ar.accounts_plan_sell_price,
        className: 'accounts-col--id',
        // The frozen linked offer is display-only; never round-trip its price
        // into the account's historical financial_value_amount.
        cell: (a) => a.plan_sell_price == null
            ? <span className="muted">غير محدد</span>
            : <bdi className="accounts-mono">{a.plan_sell_price.amount} {a.plan_sell_price.currency}</bdi>,
    },
    // payment_date is a free-text column in the source data, so it is shown as
    // stored rather than parsed into a date that might be wrong.
    payment_date: { label: ar.accounts_payment_date, className: 'accounts-col--date', cell: (a) => text(a.payment_date) },
    ownership_type: { label: ar.accounts_ownership, cell: (a) => text(a.ownership_type) },
    billing_account: { label: ar.accounts_billing_account, className: 'accounts-col--id', cell: (a) => <Identifier value={a.billing_account ?? null} /> },
    notes: {
        label: ar.accounts_notes,
        className: 'accounts-col--notes',
        // Levant Link truncated to one line with the full text in the native
        // tooltip. Same behaviour, same position.
        cell: (a) => blank(a.notes)
            ? <span className="muted">—</span>
            : <span className="accounts-notes" title={a.notes}>{a.notes}</span>,
    },
    service_status: {
        label: ar.accounts_service_status,
        // When the owner's palette paints the cell, the cell IS the colour and
        // a badge inside it would fight it; plain text reads better. Statuses
        // outside the palette keep their badge exactly as before.
        cell: (a) => blank(a.service_status)
            ? <span className="muted">—</span>
            : (statusCellStyle(a.service_status, 'statusCell') !== undefined
                ? <span className="accounts-status-cell__text">{a.service_status}</span>
                : <span className={`badge ${serviceStatusClass(a.service_status)}`}>{a.service_status}</span>),
        cellStyle: (a) => statusCellStyle(a.service_status, 'statusCell'),
    },

    /*
     * `inventory_service_status`, `allocation_status`, `allocation_order` and
     * `reserved_at` are gone from this map with Activation V2.
     *
     * They rendered the retired FIFO queue. Nothing writes those columns any
     * more, so every account in the current flow showed «غير متاح» under حالة
     * الحجز while حالة الخدمة beside it read جاهز للتفعيل — the dead column
     * looking like the authoritative one. The server stopped offering the keys
     * (`AccountCapabilities::COLUMN_ORDER`); this map stops being able to draw
     * them. The database columns are untouched.
     *
     * `availability_status` went with them for a different reason: it is still
     * written, but nothing reads it. Marking a جاهز للتفعيل device «موقوف»
     * never removed it from the activation pool, and a column that looks like a
     * switch and is wired to nothing is worse than no column. The API field and
     * `PATCH /availability` are untouched.
     */

    // ---- HELPER-only: allocation -----------------------------------------
    intake_party: { label: ar.accounts_intake_party, cell: (a) => text(a.intake_party_name) },

    // ---- HELPER-only: activation -----------------------------------------
    activated_at: { label: ar.accounts_activated_at, className: 'accounts-col--date', cell: (a) => date(a.activated_at) },
    /*
     * The plan, beside the activation date that describes the same event.
     *
     * Placed here rather than inside the Levant Link parity block above,
     * which reproduces a fixed historical column order nobody should reshuffle
     * to insert something new.
     *
     * The two labels are the one duplication of `AccountPackage` that cannot
     * be removed without shipping Arabic from PHP into a React table;
     * `AccountPackageTest` pins both spellings so they cannot drift.
     */
    package: { label: ar.accounts_package, cell: (a) => text(a.package_label !== undefined ? a.package_label : packageLabel(a.package)) },
    active_activation: {
        label: ar.accounts_active_activation,
        cell: (a) => blank(a.active_activation)
            ? <span className="muted">—</span>
            : <span className="badge badge-soft" title={a.active_activation.reference ?? ''}>{a.active_activation.status}</span>,
    },

    // ---- HELPER-only: provenance -----------------------------------------
    origin: { label: ar.accounts_origin, cell: (a) => text(a.origin) },
    // The legacy, unaudited column. Carried so no unified-table field is dropped.
    type: { label: ar.accounts_legacy_type, cell: (a) => text(a.type) },
    updated_at: { label: ar.accounts_updated_at, className: 'accounts-col--date', cell: (a) => date(a.updated_at) },
};

/**
 * Is there nothing to draw for this cell?
 *
 * `=== null` was used throughout and it misses `undefined`, which is what an
 * absent field is. That distinction did not matter while every viewer received
 * every field, and became a white screen the moment one did not: a
 * classification supervisor receives a restricted projection, the table was
 * told to render a column that projection omits, and `serviceStatusClass`
 * called `.trim()` on undefined.
 *
 * The column list is fixed so that cannot happen again. This is the second
 * line: a field that goes missing for any other reason renders as a dash
 * rather than taking the page down with it.
 */
function blank<T>(value: T): value is Extract<T, null | undefined | ''> {
    return value === null || value === undefined || value === '';
}


/**
 * Levant Link mapped each service status to a colour so the table matched the
 * operations spreadsheet at a glance. The same groupings, as badge classes.
 */
function serviceStatusClass(status: string | null | undefined): string {
    // Typed to accept the absent cases rather than trusting a caller to have
    // checked. The signature said `string` and the payload disagreed, which is
    // how a type annotation becomes a comment nobody enforces at runtime.
    const value = (status ?? '').trim();

    /*
     * `محجوز` is green, and it is the only new colour here.
     *
     * It means somebody deliberately put this device in the activation
     * inventory — a good, finished state, and the one an operator scans the
     * column for. The allocation badge beside it never says the bare word any
     * more, so the green here cannot be confused with a device a request has
     * already taken; that one reads «محجوز لتفعيل جارٍ» and stays amber.
     */
    if (value === 'محجوز') return 'badge-ok';
    if (value === 'فعال' || value === 'مفعل من قبل الجهة') return 'badge-ok';

    // Legacy values kept exactly as they are. These rows predate the approved
    // vocabulary, they are not rewritten, and they still have to render.
    if ([
        'الايميل محظور', 'عطل كهرباء', 'عطل مدخل الصحن', 'مضروب', 'لا يوجد عليه حساب',
    ].includes(value)) return 'badge-error';
    if ([
        'إيقاف مؤقت', 'ايقاف مؤقت', 'متوقف بسبب الفاتورة', 'محظور',
        'الغاء خدمة لحين معرفة الجهة',
    ].includes(value)) return 'badge-warn';
    return 'badge-soft';
}
