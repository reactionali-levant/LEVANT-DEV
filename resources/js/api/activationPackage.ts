import { ar } from '../i18n/ar';

/**
 * The two packages a New Activation can be approved with — the same pair the
 * bot's package keyboard offers (`ActivationPackage` on the server).
 *
 * Approving a New Activation IS choosing its package, whoever approves: a
 * Supervisor deciding somebody else's request, or a Supervisor or Operator
 * committing their own. Nothing on the page picks one for them; the server
 * refuses an approval that arrives without it.
 */
export const ACTIVATION_PACKAGES = ['100gb', 'unlimited', 'commercial'] as const;

export type ActivationPackage = (typeof ACTIVATION_PACKAGES)[number];

export function activationPackageLabel(activationPackage: ActivationPackage): string {
    if (activationPackage === 'commercial') return ar.activation_package_commercial;
    return activationPackage === '100gb' ? ar.activation_package_100gb : ar.activation_package_unlimited;
}

/**
 * What to tell somebody after an activation approval that the server answered
 * with a result rather than an error. `approved` is the success; the rest are
 * the serial decision table's recoverable refusals — nothing changed, and the
 * request can be approved again once the condition clears.
 */
export function activationResultMessage(result: string | null | undefined): string | null {
    switch (result) {
        case 'approved': return ar.activation_result_approved;
        case 'conversion_rejected': return ar.request_center_conversion_rejected;
        case 'no_stock': return ar.activation_result_no_stock;
        case 'serial_not_eligible': return ar.activation_result_serial_not_eligible;
        case 'serial_foreign': return ar.activation_result_serial_foreign;
        case 'serial_duplicate': return ar.activation_result_serial_duplicate;
        case 'serial_in_flight': return ar.activation_result_serial_in_flight;
        case 'prerequisite_failed': return ar.activation_result_prerequisite_failed;
        case 'incomplete_data': return ar.activation_result_incomplete_data;
        default: return null;
    }
}
