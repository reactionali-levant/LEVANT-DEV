import {
    useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState,
} from 'react';
import { createPortal } from 'react-dom';
import { Icon } from './Icon';
import { clampStart, placeLayer, type LayerPlacement } from './anchoredLayer';

/**
 * The dropdown.
 *
 * A native `<select>` gets you the operating system's menu, and that is the
 * one part of this interface nobody could style: on Windows it is a white box
 * in Segoe UI with a blue highlight, which is three things that appear nowhere
 * else here. The closed control had already been rebuilt — chevron moved to
 * the reading edge, matching height and radius — and the moment you clicked
 * it, the brand stopped.
 *
 * So this is a listbox rather than a select. What that costs is everything the
 * browser was doing for free, and the list below is what had to be paid:
 *
 *   - `role="combobox"` on the trigger, `role="listbox"` on the popup,
 *     `aria-activedescendant` tracking the highlighted row — so a screen
 *     reader announces the same thing a native select does
 *   - Arrow keys, Home/End, Enter, Space, Escape and Tab, all behaving the way
 *     a native select behaves, because muscle memory does not care that the
 *     element changed
 *   - typeahead, including Arabic: typing "غير" jumps to "غير مُفعّل" the way
 *     it would natively
 *   - the highlighted row scrolled into view, which the browser does for you
 *     and is jarring the moment it stops happening
 *
 * **Rendered through a portal, positioned fixed.** An absolutely-positioned
 * popup is clipped by the nearest `overflow: hidden` ancestor, and the status
 * dropdown in the Request Center lives inside a scrolling table wrapper — it
 * would have opened into a 20px sliver. Fixed positioning against the
 * trigger's own rect is the only version that works in a table, in a drawer
 * and on the page.
 *
 * On a phone this is deliberately NOT swapped for the native picker. Two
 * implementations means two behaviours to keep in step and two sets of bugs,
 * and the rows here are 44px, which is the same target the rest of the
 * interface is built to.
 */
export type SelectOption = {
    value: string;
    label: string;
    disabled?: boolean;
};

type Props = {
    value: string;
    onChange: (value: string) => void;
    /** Plain strings are accepted for the common "list of values" case. */
    options: Array<SelectOption | string>;
    /** Shown when nothing is selected. Rendered as the first, selectable row. */
    placeholder?: string;
    /** Renders the label above the control, in the shape `.field` expects. */
    label?: string;
    disabled?: boolean;
    id?: string;
    name?: string;
    className?: string;
    /**
     * A class for the open list. The list is portaled to `document.body`, so
     * a class on the control cannot reach it — and a picker whose options are
     * long ids (`sel__list--wrap`) needs its rows to wrap rather than cut a
     * Starlink product id off at the ellipsis.
     */
    listClassName?: string;
    'aria-label'?: string;
};

/** The height this list would like below the trigger before it flips upward. */
const COMFORTABLE = 220;

/** Longest gap between keystrokes that still counts as one typeahead word. */
const TYPEAHEAD_MS = 700;

function normalise(options: Array<SelectOption | string>): SelectOption[] {
    return options.map((option) => (
        typeof option === 'string' ? { value: option, label: option } : option
    ));
}

export function Select({
    value, onChange, options, placeholder, label, disabled = false,
    id, name, className, listClassName, ...rest
}: Props) {
    const reactId = useId();
    const triggerId = id ?? `select-${reactId}`;
    const listId = `${triggerId}-list`;

    const triggerRef = useRef<HTMLButtonElement>(null);
    const listRef = useRef<HTMLDivElement>(null);
    const typed = useRef({ text: '', at: 0 });

    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    /*
     * The id of an external `<label for>`, when a caller used one.
     *
     * `<label for>` names form controls; this trigger is a `<button>`, so a
     * caller who wrote `<label htmlFor="x" />` beside `<Select id="x" />` got
     * a control that announced nothing — correct-looking markup, silent to a
     * screen reader, and invisible to every other kind of test.
     *
     * Fixing the two call sites that did it would have left the next one to
     * make the same mistake. Adopting the label instead means the pattern
     * works, which is the only version that stays true.
     */
    const [externalLabelId, setExternalLabelId] = useState<string | null>(null);
    const [rect, setRect] = useState<LayerPlacement | null>(null);

    // The placeholder is a real row rather than a greyed-out label, because it
    // is how somebody clears a filter — and a filter you cannot clear is worse
    // than one you cannot set.
    const rows = useMemo(() => {
        const list = normalise(options);

        return placeholder === undefined ? list : [{ value: '', label: placeholder }, ...list];
    }, [options, placeholder]);

    const selectedIndex = Math.max(0, rows.findIndex((row) => row.value === value));
    const selected = rows[selectedIndex];

    /**
     * Where the popup goes.
     *
     * Re-measured on scroll and resize, since a fixed element does not travel
     * with the trigger on its own. The arithmetic itself lives in
     * `anchoredLayer`, shared with the multi-select popover — two copies of
     * "flip up or down, and stay on screen" drift, and the copy that drifts is
     * the one nobody is looking at.
     */
    const place = useCallback(() => {
        const trigger = triggerRef.current;
        if (trigger === null) return;

        setRect(placeLayer(trigger.getBoundingClientRect(), COMFORTABLE));
    }, []);

    useLayoutEffect(() => {
        if (label !== undefined) return;

        const external = document.querySelector<HTMLLabelElement>(`label[for="${CSS.escape(triggerId)}"]`);
        if (external === null) return;

        if (external.id === '') external.id = `${triggerId}-external-label`;
        setExternalLabelId(external.id);
    }, [label, triggerId]);

    useLayoutEffect(() => {
        if (!open) return;

        place();
        setActive(selectedIndex);

        // `true` on scroll: a scroll inside a table wrapper does not bubble,
        // and that is exactly where this control is hardest to position.
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, place, selectedIndex]);

    // Keep the highlighted row visible, which the browser does for a native
    // select and is immediately missed when it stops.
    useEffect(() => {
        if (!open) return;
        listRef.current
            ?.querySelector<HTMLElement>(`[data-index="${active}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [open, active]);

    useEffect(() => {
        if (!open) return;

        const onPointerDown = (event: PointerEvent) => {
            const target = event.target as Node;
            if (triggerRef.current?.contains(target) === true) return;
            if (listRef.current?.contains(target) === true) return;
            setOpen(false);
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, [open]);

    const commit = (index: number) => {
        const row = rows[index];
        if (row === undefined || row.disabled === true) return;

        onChange(row.value);
        setOpen(false);
        triggerRef.current?.focus();
    };

    /** Skips disabled rows, and stops at the ends rather than wrapping. */
    const step = (from: number, delta: number): number => {
        for (let i = from + delta; i >= 0 && i < rows.length; i += delta) {
            if (rows[i].disabled !== true) return i;
        }

        return from;
    };

    const jumpTo = (char: string) => {
        const now = Date.now();
        const text = now - typed.current.at > TYPEAHEAD_MS ? char : typed.current.text + char;
        typed.current = { text, at: now };

        const found = rows.findIndex(
            (row) => row.disabled !== true && row.label.toLowerCase().startsWith(text.toLowerCase()),
        );
        if (found !== -1) {
            open ? setActive(found) : commit(found);
        }
    };

    const onKeyDown = (event: React.KeyboardEvent) => {
        switch (event.key) {
            case 'ArrowDown':
            case 'ArrowUp': {
                event.preventDefault();
                const delta = event.key === 'ArrowDown' ? 1 : -1;
                open ? setActive((i) => step(i, delta)) : setOpen(true);
                break;
            }
            case 'Home':
            case 'End':
                if (!open) break;
                event.preventDefault();
                setActive(event.key === 'Home' ? step(-1, 1) : step(rows.length, -1));
                break;
            case 'Enter':
            case ' ':
                event.preventDefault();
                open ? commit(active) : setOpen(true);
                break;
            case 'Escape':
                if (!open) break;
                event.preventDefault();
                setOpen(false);
                break;
            case 'Tab':
                // Not prevented: Tab should move on, it just closes first.
                setOpen(false);
                break;
            default:
                if (event.key.length === 1 && !event.metaKey && !event.ctrlKey && !event.altKey) {
                    event.preventDefault();
                    jumpTo(event.key);
                }
        }
    };

    const isPlaceholder = placeholder !== undefined && (value === '' || selected === undefined);

    const control = (
        <div className={`sel${className === undefined ? '' : ` ${className}`}${open ? ' sel--open' : ''}`}>
            <button
                type="button"
                id={triggerId}
                ref={triggerRef}
                className="sel__trigger control"
                disabled={disabled}
                role="combobox"
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                aria-haspopup="listbox"
                aria-activedescendant={open ? `${listId}-${active}` : undefined}
                /*
                 * The name, and the reason it is not the `<label for>` below.
                 *
                 * `<label for>` associates with form controls. This trigger is
                 * a `<button>`, so the label pointed at nothing and the
                 * control announced no name whatsoever — caught by the axe
                 * pass the supervising engineer asked for, and invisible to
                 * every keyboard test, which only ever proved the highlight
                 * moved.
                 *
                 * `aria-labelledby` is the association that works on a button.
                 * The label element still exists and is still clickable; this
                 * is what makes it mean something.
                 */
                aria-labelledby={label !== undefined ? `${triggerId}-label` : externalLabelId ?? undefined}
                aria-label={label === undefined && externalLabelId === null ? rest['aria-label'] : undefined}
                onClick={() => setOpen((was) => !was)}
                onKeyDown={onKeyDown}
            >
                <span className={`sel__value${isPlaceholder ? ' sel__value--placeholder' : ''}`}>
                    {selected?.label ?? placeholder ?? ''}
                </span>
                <Icon name="chevron" size={14} className="sel__chevron" />
            </button>

            {/* A hidden native field, so this control still submits inside a
                plain <form> and still shows up to anything reading form data. */}
            {name !== undefined && <input type="hidden" name={name} value={value} />}

            {open && rect !== null && createPortal(
                <div
                    ref={listRef}
                    id={listId}
                    role="listbox"
                    className={`sel__list sel__list--${rect.drop}${listClassName === undefined ? '' : ` ${listClassName}`}`}
                    style={{
                        top: rect.drop === 'down' ? rect.top : undefined,
                        bottom: rect.drop === 'up' ? window.innerHeight - rect.top : undefined,
                        left: clampStart(rect.left, rect.width),
                        width: rect.width,
                    }}
                >
                    {rows.map((row, index) => (
                        <div
                            key={`${row.value}-${index}`}
                            id={`${listId}-${index}`}
                            data-index={index}
                            role="option"
                            aria-selected={row.value === value}
                            aria-disabled={row.disabled === true ? true : undefined}
                            className={
                                'sel__option'
                                + (index === active ? ' is-active' : '')
                                + (row.value === value ? ' is-selected' : '')
                                + (row.disabled === true ? ' is-disabled' : '')
                            }
                            /*
                             * Click, not pointerup.
                             *
                             * Committing on pointerup unmounted this list
                             * before the browser had finished the tap, and a
                             * touch screen finishes one by hit-testing the
                             * point again to synthesise the click. The list was
                             * gone by then, so the click landed on whatever was
                             * behind it: one tap chose a value AND opened an
                             * unrelated dropdown underneath. A mouse never
                             * showed it, because a mouse click is derived from
                             * its own mousedown and mouseup targets and is
                             * simply not dispatched when they disagree.
                             *
                             * The old comment here said an outside-pointerdown
                             * handler would close the list before a click could
                             * arrive. That stopped being true once the handler
                             * learned to ignore pointers inside the list — see
                             * the effect above, which returns early for exactly
                             * this element.
                             */
                            onClick={() => commit(index)}
                            onPointerEnter={() => row.disabled !== true && setActive(index)}
                        >
                            <span className="sel__option-label">{row.label}</span>
                            {row.value === value && <Icon name="check" size={15} className="sel__tick" />}
                        </div>
                    ))}
                </div>,
                document.body,
            )}
        </div>
    );

    if (label === undefined) return control;

    return (
        <div className="field">
            <label id={`${triggerId}-label`} htmlFor={triggerId}>{label}</label>
            {control}
        </div>
    );
}
