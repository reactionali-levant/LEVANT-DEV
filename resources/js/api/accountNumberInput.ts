/**
 * The device type an account number already says.
 *
 * `271` is a Standard and `M271` a Mini (ARCHITECTURE § 3): the number decides
 * the type, and the server refuses a number that disagrees with the type sent
 * beside it. The create form defaulted the type to Standard, so typing a Mini
 * number was refused as "invalid" until somebody found the type control. The
 * form now follows the number; the server still decides.
 *
 * Digits may be Arabic-Indic or Persian — the server folds them.
 */
export function inferDeviceType(accountNumber: string): 'mini' | 'standard' | null {
    const head = accountNumber.trim().charAt(0);
    if (head === 'M' || head === 'm') return 'mini';
    if (/[0-9٠-٩۰-۹]/.test(head)) return 'standard';

    return null;
}
