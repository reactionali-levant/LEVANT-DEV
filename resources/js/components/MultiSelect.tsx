import {
    useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState,
} from 'react';
import { createPortal } from 'react-dom';
import { Icon } from './Icon';
import { LAYER_EDGE, clampStart, placeLayer } from './anchoredLayer';
import { ar } from '../i18n/ar';

/**
 * Choosing several things from a long list, without the list being on the page.
 *
 * The sender form used to render every branch in the classification as an
 * inline checkbox, permanently. That is fine for the three the fixture had and
 * wrong for the hundreds the real hierarchy has: picking a classification took
 * the form from 1072px to 2754px and pushed its own Submit button most of a
 * screen below the fold, on a desktop as much as on a phone. Shortening the
 * list with a scrollbox fixed the height and left the wrong control — the
 * options were still always there, and what was asked for was a dropdown.
 *
 * So the options live in a layer now, and the closed state is one button.
 *
 * **Not a `Select` with more state.** A `Select` commits and closes, which is
 * the entire interaction; here choosing is repeated, so the layer deliberately
 * stays open across selections and closes only on a genuine outside pointer,
 * Escape, or the explicit Done. Selecting an entity and having the list vanish
 * — then reopening it four times — is the behaviour this exists to avoid.
 *
 * **Real checkboxes, not `role="option"`.** A multi-select listbox has to
 * reimplement toggling, announcing and the roving focus that goes with it. A
 * checkbox already announces "checked"/"not checked", already toggles on Space,
 * and is already in the tab order. Reimplementing that would also have meant
 * reimplementing the commit gesture, which is exactly where the two defects in
 * the other two dropdowns lived. `change` fires for a mouse, a finger and a
 * keyboard alike, and never for a drag — so a scroll cannot select anything
 * here, by construction rather than by handling.
 */
export type MultiSelectOption = {
    value: string;
    label: string;
};

type Props = {
    values: string[];
    onChange: (values: string[]) => void;
    options: MultiSelectOption[];
    /** Trigger text while nothing is chosen. */
    placeholder: string;
    /**
     * Trigger text while the control is disabled, naming what is missing.
     *
     * Same prop as `Combobox`, for the same reason: a disabled control that
     * only says what it would do leaves the operator to guess why they cannot
     * do it, and the answer belongs where they are already looking rather than
     * in a sentence underneath.
     */
    disabledHint?: string;
    /** Rendered above the control, in the shape `.field` expects. */
    label?: string;
    disabled?: boolean;
    id?: string;
    'aria-label'?: string;
};

/** Roughly the layer's own height, so it flips up only when it truly must. */
const COMFORTABLE = 320;

export function MultiSelect({
    values, onChange, options, placeholder, disabledHint, label, disabled = false, id, ...rest
}: Props) {
    const reactId = useId();
    const triggerId = id ?? `msel-${reactId}`;
    const panelId = `${triggerId}-panel`;

    const triggerRef = useRef<HTMLButtonElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [rect, setRect] = useState<ReturnType<typeof placeLayer> | null>(null);

    const chosen = useMemo(() => new Set(values), [values]);

    const visible = useMemo(() => {
        const text = query.trim();

        return text === '' ? options : options.filter((option) => option.label.includes(text));
    }, [options, query]);

    const place = useCallback(() => {
        const trigger = triggerRef.current;
        if (trigger === null) return;

        setRect(placeLayer(trigger.getBoundingClientRect(), COMFORTABLE));
    }, []);

    useLayoutEffect(() => {
        if (!open) return;

        place();
        // `true` on scroll: a scroll inside a table wrapper does not bubble, and
        // that is exactly where this control is hardest to position.
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, place]);

    // The search box takes focus, so a keyboard can narrow a long list without
    // tabbing through it first — and so the layer owns focus while it is open.
    useEffect(() => {
        if (open) searchRef.current?.focus();
    }, [open]);

    const close = useCallback((returnFocus = true) => {
        setOpen(false);
        setQuery('');
        if (returnFocus) triggerRef.current?.focus();
    }, []);

    useEffect(() => {
        if (!open) return;

        // Pointers inside the trigger or the layer are not "outside", including
        // the ones that begin a scroll of the option list.
        const onPointerDown = (event: PointerEvent) => {
            const target = event.target as Node;
            if (triggerRef.current?.contains(target) === true) return;
            if (panelRef.current?.contains(target) === true) return;
            close(false);
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, [open, close]);

    const toggle = (value: string) => {
        onChange(chosen.has(value) ? values.filter((held) => held !== value) : [...values, value]);
    };

    const onKeyDown = (event: React.KeyboardEvent) => {
        if (event.key === 'Escape' && open) {
            event.preventDefault();
            // Stopped here: this layer is often inside a drawer, and one Escape
            // should shut one thing.
            event.stopPropagation();
            close();
        }
    };

    const summary = (() => {
        if (values.length === 0) return disabled ? (disabledHint ?? placeholder) : placeholder;

        const first = options.find((option) => option.value === values[0]);
        const name = first?.label ?? values[0];

        return values.length === 1 ? name : `${name} +${values.length - 1}`;
    })();

    const width = Math.min(
        Math.max(rect?.width ?? 0, 260),
        Math.max(240, window.innerWidth - LAYER_EDGE * 2),
    );

    const control = (
        <div className={`msel${open ? ' msel--open' : ''}`}>
            <button
                type="button"
                id={triggerId}
                ref={triggerRef}
                className="msel__trigger control"
                disabled={disabled}
                aria-expanded={open}
                aria-controls={open ? panelId : undefined}
                // `aria-labelledby` rather than the `<label for>` below, which
                // names form controls and silently names nothing on a button.
                aria-labelledby={label !== undefined ? `${triggerId}-label` : undefined}
                aria-label={label === undefined ? rest['aria-label'] : undefined}
                onClick={() => (open ? close(false) : setOpen(true))}
                onKeyDown={onKeyDown}
            >
                <span className={`msel__value${values.length === 0 ? ' msel__value--placeholder' : ''}`}>
                    {summary}
                </span>
                <Icon name="chevron" size={14} className="msel__chevron" />
            </button>

            {open && rect !== null && createPortal(
                <div
                    ref={panelRef}
                    id={panelId}
                    className={`msel__panel msel__panel--${rect.drop}`}
                    onKeyDown={onKeyDown}
                    style={{
                        top: rect.drop === 'down' ? rect.top : undefined,
                        bottom: rect.drop === 'up' ? window.innerHeight - rect.top : undefined,
                        left: clampStart(rect.left, width),
                        width,
                    }}
                >
                    <input
                        ref={searchRef}
                        type="search"
                        className="msel__search"
                        value={query}
                        placeholder={ar.multiselect_search_ph}
                        aria-label={ar.multiselect_search_ph}
                        onChange={(event) => setQuery(event.target.value)}
                    />

                    <div className="msel__options" role="group" aria-label={ar.multiselect_options}>
                        {visible.length === 0 && <p className="msel__empty">{ar.combobox_empty}</p>}
                        {visible.map((option) => (
                            <label key={option.value} className="msel__option">
                                <input
                                    type="checkbox"
                                    checked={chosen.has(option.value)}
                                    onChange={() => toggle(option.value)}
                                />
                                <span className="msel__option-label">{option.label}</span>
                            </label>
                        ))}
                    </div>

                    <div className="msel__foot">
                        <span className="msel__count">{values.length}</span>
                        <button type="button" className="btn btn-sm" onClick={() => close()}>
                            {ar.multiselect_done}
                        </button>
                    </div>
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
