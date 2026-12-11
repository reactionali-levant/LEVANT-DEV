/**
 * The six canonical service statuses, mirrored from the backend enum.
 *
 * Import-free like the other contract modules, so `npm run test:contract` can
 * run it under Node — and one of those tests reads
 * `app/Modules/Accounts/Enums/ServiceStatus.php` and compares the two lists
 * character for character. That check is the only reason it is safe to have the
 * values written twice: the server decides them, this file follows, and drift
 * fails the build rather than reaching an operator as a status the API refuses.
 *
 * Activation V2 made `service_status` the source of truth for activation
 * eligibility: `جاهز للتفعيل` is free stock a new serial may consume, and
 * `غير مفعل بعد` is a known serial awaiting activation. The retired `محجوز`
 * and `غير فعال` are legacy data — still displayed and re-sendable on rows
 * that hold them (see `serviceStatusOptions`), never offered as new values.
 *
 * The backend canonicalises harmless spelling variants (the hamza-less
 * `ايقاف مؤقت`) into the approved form on write; this list carries only the
 * canonical spellings.
 */

export const SERVICE_STATUSES = [
    'إيقاف مؤقت',
    'جاهز للتفعيل',
    'غير مفعل بعد',
    'فعال',
    'محظور',
    'مفعل من قبل الجهة',
    // Operational hold while a device is being moved. Listed here so the page
    // offers it and the filters know it; it is deliberately absent from the
    // colour map, exactly like 'جاهز للتفعيل', which renders with the default.
    'محجوز للنقل',
] as const;

export type ServiceStatus = typeof SERVICE_STATUSES[number];

export const SERVICE_STATUS_READY = 'جاهز للتفعيل';

export const SERVICE_STATUS_NOT_YET_ACTIVATED = 'غير مفعل بعد';

export function isApprovedServiceStatus(value: string | null | undefined): boolean {
    return SERVICE_STATUSES.includes((value ?? '').trim() as ServiceStatus);
}

/**
 * What the editor should offer for one account.
 *
 * The six, plus the account's own stored value when that value predates the
 * vocabulary — `محجوز`, `غير فعال`, or older free text. A legacy row must stay
 * editable and its status must stay visible and re-sendable, because dropping
 * it from the list would turn "edit this account's notes" into "silently
 * change its status to whichever option happened to be first".
 */
export function serviceStatusOptions(current: string | null | undefined): string[] {
    const value = (current ?? '').trim();
    if (value === '' || isApprovedServiceStatus(value)) {
        return [...SERVICE_STATUSES];
    }

    return [value, ...SERVICE_STATUSES];
}
