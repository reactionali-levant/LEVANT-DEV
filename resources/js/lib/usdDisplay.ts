/**
 * How a supplier amount READS on screen, and nothing else.
 *
 * The ledger stores DECIMAL(12,2) and the API sends two-place strings —
 * `"115.00"` — which is the right shape for money in transit and the wrong one
 * for a person. The supplier bills whole dollars, so on the Provider Billing
 * page the cents were a column of `.00` that carried no information and made
 * every figure read like an accounting export.
 *
 * ## A zero fraction goes; any other fraction stays exactly as written
 *
 * `"115.00"` and `"130.000"` read `115` and `130`. `"115.50"` reads `115.50`:
 * showing `115` for it would be a wrong number, not a tidy one, and the whole
 * point of keeping the column at two places is that a half-dollar stays
 * representable. The fraction is not re-spelled either — the server's own
 * digits are returned — so this can never disagree with the ledger about a
 * value it did not change.
 *
 * ## String surgery, never a number
 *
 * The value is never passed through `Number`, `parseFloat` or `toFixed`, so it
 * cannot be rounded on its way to the screen; the page's money contract test
 * refuses all three for the same reason.
 *
 * ## Display only
 *
 * React keys, chip identity (`isSameBucket`), the bucket query sent back to the
 * server, the correction form's value and the invoice's customer-due figure all
 * keep the raw string. Formatting one of those would change what is compared or
 * sent, which is a different change from this one.
 */
export function formatUsdAmount(stored: string): string {
    const trimmed = stored.trim();
    const match = /^(-?\d+)(?:\.(\d+))?$/.exec(trimmed);
    if (match === null) {
        // `—`, an empty cell, or anything that is not a plain decimal: shown
        // exactly as it arrived rather than guessed at.
        return stored;
    }

    const [, whole, fraction = ''] = match;

    return /^0*$/.test(fraction) ? whole : trimmed;
}
