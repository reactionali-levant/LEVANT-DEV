import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { LAYER_EDGE, clampStart, placeLayer } from '../anchoredLayer';
import { Icon } from '../Icon';

type Props = {
    /** The explanation. */
    text: string;
    /** The button's accessible name — what it is about, not the text again. */
    label: string;
};

type Position = { top: number; left: number };

/**
 * The «?» beside a figure, and the explanation it opens.
 *
 * The bubble used to be an absolutely-positioned child of the card, and the
 * figures sit in `.stats-grid`, which is `overflow: hidden` for its rounded
 * hairline frame — so an explanation longer than the card was cut off at the
 * card's edge, and one in the last row was cut off entirely. It now lives in a
 * portal on `document.body`, positioned `fixed` at the button by the same
 * arithmetic the dropdowns use (`anchoredLayer`): below the button, or above it
 * when there is more room there, and clamped inside the viewport.
 *
 * It opens on hover, on keyboard focus and on a tap, and Escape or a tap
 * elsewhere closes it. The bubble is always in the DOM — hidden while closed —
 * so `aria-describedby` always names an element that exists.
 */
export function HintBubble({ text, label }: Props) {
    const id = useId();
    const buttonRef = useRef<HTMLButtonElement>(null);
    const bubbleRef = useRef<HTMLSpanElement>(null);
    const [hovered, setHovered] = useState(false);
    const [focused, setFocused] = useState(false);
    const [pinned, setPinned] = useState(false);
    // Escape hides it even while the pointer or the focus is still on the button.
    const [dismissed, setDismissed] = useState(false);
    const [position, setPosition] = useState<Position | null>(null);
    const open = !dismissed && (hovered || focused || pinned);

    const place = useCallback(() => {
        const button = buttonRef.current;
        const bubble = bubbleRef.current;
        if (button === null || bubble === null) return;

        const anchor = button.getBoundingClientRect();
        const width = bubble.offsetWidth;
        const height = bubble.offsetHeight;
        const layer = placeLayer(anchor, height + LAYER_EDGE);
        // The bubble opens toward the reading start, over the card it explains:
        // in a right-to-left page its left edge sits at the button's.
        const rtl = getComputedStyle(button).direction === 'rtl';
        const start = rtl ? anchor.left : anchor.right - width;
        const top = layer.drop === 'down' ? layer.top : layer.top - height;

        setPosition({
            top: Math.max(LAYER_EDGE, Math.min(top, window.innerHeight - height - LAYER_EDGE)),
            left: clampStart(start, width),
        });
    }, []);

    useLayoutEffect(() => {
        if (!open) return;

        place();
        // `true` on scroll: a scroll inside a wrapper does not bubble.
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, place]);

    useEffect(() => {
        if (!pinned) return;

        const onPointerDown = (event: PointerEvent) => {
            if (buttonRef.current?.contains(event.target as Node) === true) return;
            setPinned(false);
        };
        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, [pinned]);

    return (
        <span className="dash-hint">
            <button
                ref={buttonRef}
                type="button"
                className="dash-hint__button"
                aria-label={label}
                aria-describedby={id}
                aria-expanded={open}
                onMouseEnter={() => { setHovered(true); setDismissed(false); }}
                onMouseLeave={() => { setHovered(false); setDismissed(false); }}
                onFocus={() => setFocused(true)}
                onBlur={() => { setFocused(false); setPinned(false); setDismissed(false); }}
                onClick={() => {
                    if (open) {
                        setPinned(false);
                        setDismissed(true);
                    } else {
                        setPinned(true);
                        setDismissed(false);
                    }
                }}
                onKeyDown={(event) => {
                    if (event.key === 'Escape' && open) {
                        event.stopPropagation();
                        setPinned(false);
                        setDismissed(true);
                    }
                }}
            >
                <Icon name="help" size={14} />
            </button>
            {createPortal(
                <span
                    ref={bubbleRef}
                    role="tooltip"
                    id={id}
                    className={`dash-hint__bubble${open && position !== null ? ' is-open' : ''}`}
                    style={position === null ? undefined : { top: position.top, left: position.left }}
                >
                    {text}
                </span>,
                document.body,
            )}
        </span>
    );
}
