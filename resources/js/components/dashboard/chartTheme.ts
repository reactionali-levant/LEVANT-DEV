/**
 * Every colour a dashboard chart draws with, in one place.
 *
 * Recharts paints SVG attributes, which take colour VALUES, so the tokens are
 * mirrored here as hex. The mirrored brand and ink tokens are pinned to
 * `resources/css/app.css` by `tests/js/dashboardAnalyticsContract.test.ts`, the
 * same way the service-status colours are pinned to their PHP authority.
 *
 * ## Why the series colours are not the brand teal
 *
 * A categorical palette has to stay tellable apart for colour-blind readers,
 * and that is measured, not judged: the brand's `--teal` (#2B7488) is below the
 * chroma floor for a categorical slot and reads as grey beside other hues. The
 * series therefore use a validated eight-hue palette (the first seven slots,
 * checked on the white card surface: worst adjacent colour-blind ΔE 9.1, worst
 * normal-vision ΔE 19.6; slot 7, violet, added for «تغيير الباقة», clears
 * 27.9 / 34.1 beside its neighbour). Three slots sit under 3:1 contrast on white, which is
 * why every multi-series chart carries a legend AND a table view.
 *
 * The brand teal is used where there is ONE series — nothing to tell apart —
 * and the platform's success / danger tokens where a colour MEANS an outcome.
 *
 * Colour follows the entity: `OPERATION_COLORS` is keyed by request type, so a
 * type keeps its colour whatever else the period holds.
 */

/** Mirrored from `:root` in app.css. */
export const TOKENS = {
    teal: '#2B7488',
    ink: '#0D1321',
    inkSoft: '#4A5568',
    inkMute: '#7B8794',
    line: '#D8E7EF',
    card: '#FFFFFF',
    /** The page tint, used as the quiet track behind a single-series bar. */
    bg: '#EFF8FD',
    success: '#146C43',
    danger: '#B3261E',
    warn: '#8A5300',
} as const;

/** The validated categorical order. Assigned in this order, never cycled. */
export const CATEGORICAL = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#4a3aa7', '#e34948'] as const;

/*
 * Keyed by the request types literally, so this module stays import-free for
 * the Node contract test. `OPERATION_TYPES` indexes it with its own union, so a
 * type added there without a colour here fails the build.
 */
type OperationKey =
    | 'new_activation'
    | 'device_stop'
    | 'device_temporary_stop'
    | 'stopped_device_reactivation'
    | 'fault'
    | 'password_change'
    | 'plan_change'
    | 'technical_account_addition';

export const OPERATION_COLORS: Record<OperationKey, string> = {
    new_activation: CATEGORICAL[0],
    device_stop: CATEGORICAL[1],
    device_temporary_stop: CATEGORICAL[3],
    stopped_device_reactivation: CATEGORICAL[2],
    fault: CATEGORICAL[4],
    password_change: CATEGORICAL[5],
    plan_change: CATEGORICAL[6],
    technical_account_addition: CATEGORICAL[7],
};

/**
 * Service-status slices take the owner's status colours from the accounts
 * table where one exists (`serviceStatusColors.ts`), so «فعال» is the same
 * green in the table and in the chart. Statuses the table leaves uncoloured,
 * legacy words, and unknown values take muted neutrals — they are real
 * accounts, and a loud colour would promote them to a category.
 */
export const STATUS_FALLBACKS = ['#6B7FA3', '#8FA3B8', '#A7B4C2', '#5E6B78', '#C3CDD6'] as const;

export const SINGLE_SERIES = TOKENS.teal;

export const OUTCOME_COLORS = {
    activated: TOKENS.success,
    failed: TOKENS.danger,
} as const;

/** Axis and grid chrome: recessive, solid hairlines. */
export const AXIS = {
    tick: { fill: TOKENS.inkMute, fontSize: 12 },
    grid: TOKENS.line,
} as const;
