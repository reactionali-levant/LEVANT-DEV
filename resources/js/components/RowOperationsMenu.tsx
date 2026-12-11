import { KeyboardEvent, ReactNode, useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ar } from '../i18n/ar';
import { placeMenu, type MenuPlacement } from './anchoredLayer';

export type RowOperation = {
    key: string;
    label: string;
    onSelect: () => void | Promise<void>;
    /** Renders in danger styling, after a separator. */
    danger?: boolean;
};

/**
 * The `⋮` operations menu for one table row.
 *
 * Rendered through a portal because the accounts table lives inside an
 * `overflow: auto` scroll container — a menu positioned inside that container is
 * clipped at its edge, which is exactly where the last column sits.
 *
 * Only actions the server said this actor may perform on this row are passed in.
 * An action absent from the list is absent from the DOM: a disabled item would
 * advertise a capability the user does not have, and hiding an item is not
 * authorisation either — every action is re-checked server-side.
 */
export function RowOperationsMenu({
    label,
    operations,
    busy = false,
}: {
    /** Accessible name, e.g. the account number this menu belongs to. */
    label: string;
    operations: RowOperation[];
    busy?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [position, setPosition] = useState<MenuPlacement | null>(null);
    const [activeIndex, setActiveIndex] = useState(0);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const menuRef = useRef<HTMLDivElement>(null);

    const close = useCallback((returnFocus = true) => {
        setOpen(false);
        setPosition(null);
        if (returnFocus) triggerRef.current?.focus();
    }, []);

    // One menu at a time. Any other menu opening announces itself, and every
    // open menu closes on hearing it — cheaper and more reliable than threading
    // an "open row id" through the table.
    useEffect(() => {
        if (!open) return;
        function onOtherOpened(event: Event) {
            if ((event as CustomEvent<HTMLElement>).detail !== triggerRef.current) close(false);
        }
        window.addEventListener('row-operations-open', onOtherOpened);
        return () => window.removeEventListener('row-operations-open', onOtherOpened);
    }, [open, close]);

    /*
     * From the menu's MEASURED size, through the shared placement.
     *
     * The menu renders hidden first so it can be measured: `scrollHeight` is
     * its full content height even once `maxHeight` makes it scroll, and its
     * width is whatever its labels need within the CSS bounds. An estimate of
     * forty pixels a row is what this used to trust, and a label that wraps
     * or a separator made it wrong.
     */
    const place = useCallback(() => {
        const trigger = triggerRef.current;
        const menu = menuRef.current;
        if (trigger === null || menu === null) return;
        setPosition(placeMenu(
            trigger.getBoundingClientRect(),
            { width: menu.offsetWidth, height: menu.scrollHeight },
            { width: window.innerWidth, height: window.innerHeight },
            document.documentElement.dir === 'ltr' ? 'ltr' : 'rtl',
        ));
    }, []);

    useEffect(() => {
        if (!open) return;
        function onPointerDown(event: MouseEvent | TouchEvent) {
            const target = event.target as Node;
            if (menuRef.current?.contains(target) || triggerRef.current?.contains(target)) return;
            close(false);
        }
        function onKeyDown(event: globalThis.KeyboardEvent) {
            if (event.key === 'Escape') { event.stopPropagation(); close(); }
        }
        /*
         * Follow the trigger rather than close.
         *
         * The menu is portalled to the body and positioned `fixed`, so it does
         * not travel with the table on its own — and this used to close it on
         * any scroll, which is the safe-looking choice that made every row
         * action unreachable on a phone. Focusing the trigger inside a
         * horizontally scrolling table makes the browser scroll that container
         * on the next frame, i.e. *after* the menu has opened, so the menu shut
         * itself the instant it appeared. Desktop never scrolled, so it worked
         * there and nowhere else.
         *
         * Re-placing is what `Select` already does with the same listener and
         * the same capture flag, for the same reason: a scroll inside a table
         * wrapper does not bubble.
         */
        document.addEventListener('mousedown', onPointerDown);
        document.addEventListener('touchstart', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);
        return () => {
            document.removeEventListener('mousedown', onPointerDown);
            document.removeEventListener('touchstart', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open, close, place]);


    // Placed before paint: the hidden first render is never seen.
    useLayoutEffect(() => {
        if (open) place();
    }, [open, place]);

    /*
     * Focus moves into the menu once it is PLACED, not when it opens.
     *
     * It used to be focused in the same effect that placed it, while the menu
     * was not yet in the DOM (it rendered only once it had a position), so
     * `menuRef` was null, focus stayed on the trigger, and the arrow keys,
     * Home, End and Enter the menu handles never reached it — End scrolled the
     * page instead. A hidden element cannot take focus either, so this waits
     * for the placed, visible render.
     */
    const placed = position !== null;
    useLayoutEffect(() => {
        if (!open || !placed) return;
        /*
         * `preventScroll`, or the menu closes itself the moment it opens.
         *
         * Focusing an element the browser considers out of view scrolls it into
         * view — and the effect below closes this menu on any scroll, so on a
         * phone, where the row sits inside a horizontally scrolling table, the
         * menu opened, scrolled itself, and shut. Every row action on both the
         * senders and the supervisors table was unreachable on a touch screen
         * and reachable on a desktop, which is why it went unnoticed. Focus
         * still moves; only the scrolling does not.
         */
        menuRef.current?.focus({ preventScroll: true });
    }, [open, placed]);

    // A menu that scrolls keeps the keyboard's choice in sight.
    useEffect(() => {
        if (!open) return;
        menuRef.current?.querySelectorAll<HTMLElement>('[role="menuitem"]')[activeIndex]?.scrollIntoView({ block: 'nearest' });
    }, [open, activeIndex]);

    function toggle() {
        if (open) { close(); return; }
        window.dispatchEvent(new CustomEvent('row-operations-open', { detail: triggerRef.current }));
        setActiveIndex(0);
        setOpen(true);
    }

    async function run(operation: RowOperation) {
        // Closing first: the action may open a drawer or a confirm dialog, and a
        // menu still hanging over it would be in the way.
        close(false);
        await operation.onSelect();
    }

    function onMenuKeyDown(event: KeyboardEvent<HTMLDivElement>) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const delta = event.key === 'ArrowDown' ? 1 : -1;
            setActiveIndex((current) => (current + delta + operations.length) % operations.length);
            return;
        }
        if (event.key === 'Home') { event.preventDefault(); setActiveIndex(0); return; }
        if (event.key === 'End') { event.preventDefault(); setActiveIndex(operations.length - 1); return; }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            const operation = operations[activeIndex];
            if (operation) void run(operation);
            return;
        }
        if (event.key === 'Tab') { close(); }
    }

    if (operations.length === 0) {
        // Nothing this actor may do to this row. An empty menu would be a
        // dead-end control, so there is no control.
        return <span className="muted" aria-hidden="true">—</span>;
    }

    // A separator sits before the first destructive action, wherever it falls.
    const firstDangerIndex = operations.findIndex((operation) => operation.danger);

    let menu: ReactNode = null;
    if (open) {
        menu = createPortal(
            <div
                ref={menuRef}
                className="row-menu"
                role="menu"
                aria-label={label}
                tabIndex={-1}
                style={position
                    ? { top: position.top, left: position.left, maxHeight: position.maxHeight }
                    : { top: 0, left: 0, visibility: 'hidden' }}
                onKeyDown={onMenuKeyDown}
            >
                {operations.map((operation, index) => (
                    <div key={operation.key}>
                        {index === firstDangerIndex && index > 0 && <div className="row-menu__separator" role="separator" />}
                        <button
                            type="button"
                            role="menuitem"
                            className={`row-menu__item${operation.danger ? ' row-menu__item--danger' : ''}${index === activeIndex ? ' is-active' : ''}`}
                            disabled={busy}
                            onMouseEnter={() => setActiveIndex(index)}
                            onClick={() => void run(operation)}
                        >
                            {operation.label}
                        </button>
                    </div>
                ))}
            </div>,
            document.body,
        );
    }

    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                className="row-menu__trigger"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`${ar.accounts_operations_for} ${label}`}
                disabled={busy}
                onClick={toggle}
            >
                <span aria-hidden="true">⋮</span>
            </button>
            {menu}
        </>
    );
}
