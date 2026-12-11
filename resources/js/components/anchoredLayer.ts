/**
 * Where a floating layer goes, for every control that opens one.
 *
 * Both dropdowns and the row `⋮` menu portal their popup to `document.body` and position it
 * `fixed`, because an absolutely-positioned popup is clipped by the nearest
 * scrolling ancestor — and one of these lives inside a table wrapper, where it
 * opened into a 20px sliver. That decision carries three pieces of arithmetic
 * with it (flip up or down, clamp to the viewport, follow the trigger), and
 * they belong in one place: two copies drift, and the copy that drifts is the
 * one nobody is looking at.
 */
export type LayerPlacement = {
    top: number;
    left: number;
    width: number;
    drop: 'down' | 'up';
};

/** How close to the viewport edge a layer is allowed to sit. */
export const LAYER_EDGE = 8;

/**
 * Measured against the viewport, not the document, because the layer is
 * `position: fixed`.
 *
 * `comfortable` is the height the layer would like. It flips upward only when
 * there is genuinely more room there — a popup that flips on every small
 * scroll is worse than one that is a little short.
 */
export function placeLayer(anchor: DOMRect, comfortable: number): LayerPlacement {
    const below = window.innerHeight - anchor.bottom;
    const drop: 'down' | 'up' = below < comfortable && anchor.top > below ? 'up' : 'down';

    return {
        top: drop === 'down' ? anchor.bottom + 4 : anchor.top - 4,
        left: anchor.left,
        width: anchor.width,
        drop,
    };
}

/**
 * How tall a placed layer may be before it leaves the window: the room from
 * its edge to the far side of the viewport, less the margin. A layer that
 * opened short of `comfortable` and did not flip is capped here, so it
 * scrolls inside itself instead of running off the bottom.
 */
export function layerRoom(placement: LayerPlacement, viewportHeight: number): number {
    const room = placement.drop === 'down'
        ? viewportHeight - placement.top - LAYER_EDGE
        : placement.top - LAYER_EDGE;

    return Math.max(0, room);
}

/** Keeps a layer of this width fully on screen, whichever edge it started near. */
export function clampStart(left: number, width: number): number {
    return Math.max(LAYER_EDGE, Math.min(left, window.innerWidth - width - LAYER_EDGE));
}

export type MenuPlacement = { top: number; left: number; maxHeight: number };

type Box = { top: number; bottom: number; left: number; right: number };

/**
 * A menu of MEASURED size beside its trigger, wholly on screen.
 *
 * The row `⋮` menu used to do its own arithmetic from an estimated height and
 * hang leftwards from the trigger's right edge with no clamp. The actions
 * column is the last one — the far left in an RTL table — so on every laptop
 * measured (2026-11-13, 1440×789 down to 960×500) the menu started 54–84px
 * past the screen's left edge and every action was partly cut off. That was
 * the copy of this arithmetic that drifted; it now lives here with the rest.
 *
 *  - Vertical: below if it fits, else above if it fits, else on the roomier
 *    side with `maxHeight` set so the menu scrolls rather than leaving the
 *    screen.
 *  - Horizontal: hangs from the trigger's start edge (the right, in RTL), then
 *    clamped so neither edge leaves the viewport.
 *
 * Pure — sizes in, placement out — so it can be asserted without a browser.
 */
export function placeMenu(
    anchor: Box,
    size: { width: number; height: number },
    viewport: { width: number; height: number },
    direction: 'rtl' | 'ltr' = 'rtl',
): MenuPlacement {
    const gap = 4;
    const below = viewport.height - anchor.bottom - gap - LAYER_EDGE;
    const above = anchor.top - gap - LAYER_EDGE;

    let top: number;
    let maxHeight: number;
    if (size.height <= below) {
        top = anchor.bottom + gap;
        maxHeight = below;
    } else if (size.height <= above) {
        top = anchor.top - gap - size.height;
        maxHeight = above;
    } else if (below >= above) {
        top = anchor.bottom + gap;
        maxHeight = below;
    } else {
        top = anchor.top - gap - Math.min(size.height, above);
        maxHeight = above;
    }

    const width = Math.min(size.width, viewport.width - 2 * LAYER_EDGE);
    const preferred = direction === 'rtl' ? anchor.right - width : anchor.left;
    const left = Math.max(LAYER_EDGE, Math.min(preferred, viewport.width - width - LAYER_EDGE));

    return { top, left, maxHeight: Math.max(0, maxHeight) };
}
