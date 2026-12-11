import { useEffect, useRef, type RefObject } from 'react';
import { wrapFocus } from '../lib/dialogKeyboard';

const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])';

/** The controls Tab can reach right now, in document order. */
function tabbables(root: HTMLElement): HTMLElement[] {
    return [...root.querySelectorAll<HTMLElement>(FOCUSABLE)].filter((el) =>
        // `:disabled` also covers a control inside a disabled fieldset, which
        // the attribute selector alone would have counted as reachable.
        !el.matches(':disabled') && el.tabIndex >= 0 && el.getClientRects().length > 0,
    );
}

/**
 * Keyboard behaviour for a modal form dialog: focus moves in on open and back
 * to whatever opened it on close, Tab cycles inside, and Escape is handed to
 * `onEscape` — the dialog decides what it means (`escapeDecision()`).
 *
 * A native listener on `document`, not on the dialog and not a React prop.
 * React handles keys at its root container, which is ABOVE the dialog element:
 * a listener on the dialog ran before an open dropdown's own Escape and so
 * closed the drawer when the operator only meant to close the list. At the
 * document the dropdown has already marked the key handled. Keys from inside
 * the dialog count, and so do keys with nothing focused (the body), which is
 * where focus lands after a click on the dialog's plain background.
 */
export function useDialogKeyboard(
    dialog: RefObject<HTMLElement | null>,
    onEscape: (event: KeyboardEvent) => void,
    initialFocus: () => HTMLElement | null = () => null,
): void {
    const escape = useRef(onEscape);
    escape.current = onEscape;
    const initial = useRef(initialFocus);
    initial.current = initialFocus;

    useEffect(() => {
        const root = dialog.current;
        if (root === null) return undefined;
        const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;

        (initial.current() ?? tabbables(root)[0])?.focus();

        const onKeyDown = (event: KeyboardEvent) => {
            const target = event.target;
            const inside = target instanceof Node && root.contains(target);
            if (!inside && target !== document.body && target !== document.documentElement) return;
            if (event.key === 'Escape') {
                escape.current(event);
                return;
            }
            if (event.key !== 'Tab') return;
            const controls = tabbables(root);
            const active = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            const next = wrapFocus(controls, active, event.shiftKey);
            if (next !== null) {
                event.preventDefault();
                next.focus();
            }
        };
        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('keydown', onKeyDown);
            // The row menu that opened the drawer may be gone; focusing a
            // detached element would silently drop focus to the page.
            if (opener !== null && opener.isConnected) opener.focus();
        };
    }, [dialog]);
}
