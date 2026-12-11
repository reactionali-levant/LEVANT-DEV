/**
 * Where the floating panel is allowed to be.
 *
 * The panel used to be pinned to the top-right with a fixed offset, and no
 * offset was ever right: 96px overlapped Starlink's sidebar controls, 160px
 * still did, and the next number would have been another guess about somebody
 * else's layout that changes when they redeploy. So the panel moved to the
 * bottom-left — out of the way of every control the host page puts along its
 * top — and the supplier drags it wherever they actually want it.
 *
 * That makes clamping the load-bearing part. A dragged or restored position is
 * the only thing standing between the supplier and a panel they cannot reach:
 * saved on a wide monitor and reopened on a laptop, a stored x of 1800 is
 * off-screen, and a panel whose header is off-screen cannot be dragged back.
 *
 * Pure on purpose — no DOM, no chrome, no storage. The rule that decides
 * reachability is the one worth testing directly, and it is asserted under Node
 * against this file rather than against a copy of it.
 */
(() => {
  'use strict';

  /**
   * How much of the panel must stay on screen, in px.
   *
   * Not zero, and not the whole panel. Zero lets a panel sit one pixel inside
   * the edge with its handle outside it; requiring the whole panel would stop
   * the supplier tucking it mostly off-screen on purpose, which is a reasonable
   * thing to want. This keeps a grabbable strip of the HEADER visible on every
   * edge, which is the thing you need in order to drag it back.
   */
  const MIN_VISIBLE = 48;

  /** The gap the default position leaves from the viewport edges. */
  const EDGE_GAP = 16;

  const isFiniteNumber = (v) => typeof v === 'number' && Number.isFinite(v);

  /**
   * A stored value is only a position if it is two finite numbers.
   *
   * Storage is per-browser and survives upgrades, so this also has to survive
   * whatever an older version of this extension wrote there — and reject it
   * without throwing rather than trusting its shape.
   */
  const sanitize = (raw) => {
    if (!raw || typeof raw !== 'object') return null;
    const x = raw.x;
    const y = raw.y;
    if (!isFiniteNumber(x) || !isFiniteNumber(y)) return null;
    return { x, y };
  };

  /**
   * Pull a position back inside the viewport.
   *
   * `panel` is the panel's own measured size, because clamping to the viewport
   * alone would let a 316px-wide panel sit at x = viewportWidth - 1.
   *
   * A viewport SMALLER than the panel is not an error — a short window happens
   * constantly — and the answer there is to pin to the top-left edge rather
   * than to compute a negative range and let the max/min fight each other.
   */
  const clamp = (pos, panel, viewport) => {
    const width = Math.max(0, panel.width || 0);
    const height = Math.max(0, panel.height || 0);

    // Never let the whole panel leave: at least MIN_VISIBLE px of it stays on
    // each axis, on both sides.
    const minX = Math.min(0, viewport.width - width);
    const maxX = Math.max(minX, viewport.width - Math.min(width, MIN_VISIBLE));
    const minY = Math.min(0, viewport.height - height);
    const maxY = Math.max(minY, viewport.height - Math.min(height, MIN_VISIBLE));

    return {
      x: Math.min(Math.max(pos.x, minX), maxX),
      y: Math.min(Math.max(pos.y, minY), maxY),
    };
  };

  /**
   * The bottom-left default, as absolute coordinates.
   *
   * Expressed in x/y so the default and a dragged position are the same kind of
   * thing and go through the same clamp — a default that lived only in CSS
   * would be a second placement model to keep in step with this one.
   */
  const defaultPosition = (panel, viewport) => clamp(
    { x: EDGE_GAP, y: viewport.height - (panel.height || 0) - EDGE_GAP },
    panel,
    viewport,
  );

  /**
   * The position to actually use, given whatever was stored.
   *
   * Null, malformed and off-screen all resolve to something reachable; a valid
   * stored position is honoured after clamping. One entry point so a caller
   * cannot restore without clamping.
   */
  const resolve = (stored, panel, viewport) => {
    const parsed = sanitize(stored);

    return parsed === null
      ? defaultPosition(panel, viewport)
      : clamp(parsed, panel, viewport);
  };

  const api = { sanitize, clamp, defaultPosition, resolve, MIN_VISIBLE, EDGE_GAP };

  if (typeof globalThis !== 'undefined') {
    globalThis.LSB_PANEL_POSITION = api;
  }
})();
