import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { friendlyMessage } from '../api/client';
import { ar } from '../i18n/ar';
import { clampStart, layerRoom, placeLayer, type LayerPlacement } from './anchoredLayer';

export type ComboboxOption = { id: number; name: string };

type Props = {
    label: string;
    value: number | null;
    options: ComboboxOption[];
    onChange: (id: number | null) => void;
    disabled?: boolean;
    loading?: boolean;
    /** Shown instead of the option list when the parent has not been chosen yet. */
    placeholder?: string;
    emptyText?: string;
    disabledHint?: string;
    error?: string | null;
    /** Rendered under the input when the caller may create a missing record. */
    onCreate?: (name: string) => Promise<void>;
    createLabel?: string;
    /**
     * Current value that is no longer selectable (an inactive historical
     * assignment). Rendered as the selected label with a badge so the operator
     * can see what the account is attached to without being able to re-pick it.
     */
    inactiveCurrent?: ComboboxOption | null;
    /**
     * The current value's name, from the record being edited. The option list
     * is capped (200, by name), so a current value can fall outside what was
     * loaded; without this its box showed empty, as if nothing were filed.
     */
    currentOption?: ComboboxOption | null;
    /**
     * Ask the server for options matching what was typed. The list is capped,
     * so filtering only what was loaded made anything past the cap unfindable.
     * Debounced here; the caller reloads `options`.
     */
    onSearch?: (query: string) => void;
    /** The options could not be loaded; shown in the list with `onRetry`. */
    loadError?: string | null;
    onRetry?: () => void;
};

const SEARCH_DEBOUNCE_MS = 250;

/** The height the list would like (15rem), as the CSS caps it. */
const COMFORTABLE = 240;

/**
 * Accessible searchable single-select.
 *
 * Native <select> cannot filter, and the hierarchy lists are expected to grow
 * past the point where scrolling is usable. Keyboard handling follows the
 * combobox pattern: arrows move the active option, Enter commits, Escape
 * closes, Tab leaves (and closes the list).
 *
 * The list floats in the layer every dropdown uses (`anchoredLayer`): fixed,
 * placed from script. It was absolute inside its field, so the nearest
 * scrolling box clipped it — in «نقل إلى جهة» on a 13-inch laptop the
 * classification list opened past the dialog's bottom edge and was cut off.
 * Only options and messages float. The create and retry buttons stay in the
 * field, so they stay in the dialog's own Tab order.
 *
 * Portaled into the dialog around it (its full-screen overlay, which clips
 * nothing), or `document.body` outside one — not always the body: a dialog
 * is `aria-modal`, and a screen reader may treat everything outside it as
 * absent, the list and the option `aria-activedescendant` names included.
 */
export function Combobox({
    label,
    value,
    options,
    onChange,
    disabled = false,
    loading = false,
    placeholder,
    emptyText,
    disabledHint,
    error,
    onCreate,
    createLabel,
    inactiveCurrent = null,
    currentOption = null,
    onSearch,
    loadError = null,
    onRetry,
}: Props) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [creating, setCreating] = useState(false);
    const [createError, setCreateError] = useState<string | null>(null);
    const rootRef = useRef<HTMLDivElement | null>(null);
    const anchorRef = useRef<HTMLDivElement | null>(null);
    const inputRef = useRef<HTMLInputElement | null>(null);
    const listRef = useRef<HTMLUListElement | null>(null);
    const [rect, setRect] = useState<LayerPlacement | null>(null);
    const listId = useId();

    const selected = useMemo(
        () => options.find((o) => o.id === value)
            ?? (inactiveCurrent && inactiveCurrent.id === value ? inactiveCurrent : null)
            ?? (currentOption && currentOption.id === value ? currentOption : null),
        [options, value, inactiveCurrent, currentOption],
    );

    // The latest search callback, so the debounce below does not restart
    // every time the parent re-renders with a new function.
    const searchRef = useRef(onSearch);
    searchRef.current = onSearch;
    // Only a CHANGED search reaches the server: not the mount, and not the
    // reset to '' after a choice when nothing had been searched.
    const lastSearched = useRef('');
    useEffect(() => {
        const q = query.trim();
        if (!searchRef.current || q === lastSearched.current) return undefined;
        const timer = window.setTimeout(() => {
            lastSearched.current = q;
            searchRef.current?.(q);
        }, SEARCH_DEBOUNCE_MS);
        return () => window.clearTimeout(timer);
    }, [query]);

    const filtered = useMemo(() => {
        const q = query.trim();
        if (q === '') return options;
        return options.filter((o) => o.name.includes(q));
    }, [options, query]);

    // The list is portaled, so "inside" is the field or the list.
    const isInside = (node: Node | null): boolean => node !== null
        && (rootRef.current?.contains(node) === true || listRef.current?.contains(node) === true);

    useEffect(() => {
        if (!open) return;
        const onDocPointerDown = (event: PointerEvent) => {
            if (!isInside(event.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', onDocPointerDown);
        return () => document.removeEventListener('pointerdown', onDocPointerDown);
    }, [open]);

    /*
     * Placed against the field (and the create or retry row under it, when
     * shown) and placed again on every scroll and resize: a fixed layer does
     * not travel with its field by itself. `true` on scroll, because the
     * drawer's fields scroll inside it and that scroll does not bubble.
     */
    const place = useCallback(() => {
        const anchor = anchorRef.current;
        if (anchor !== null) setRect(placeLayer(anchor.getBoundingClientRect(), COMFORTABLE));
    }, []);

    useLayoutEffect(() => {
        if (!open) {
            setRect(null);
            return undefined;
        }
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, place]);

    useEffect(() => {
        setActive(0);
    }, [query, options]);

    // The highlighted option stays in view as the arrows move through a long list.
    useEffect(() => {
        if (!open) return;
        listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [open, active]);

    const commit = (option: ComboboxOption) => {
        onChange(option.id);
        setOpen(false);
        setQuery('');
    };

    const onKeyDown = (event: React.KeyboardEvent<HTMLInputElement>) => {
        if (disabled) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((i) => Math.min(i + 1, Math.max(filtered.length - 1, 0)));
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
            return;
        }
        if (event.key === 'Enter') {
            // An open list owns Enter, even with nothing to pick: it used to
            // fall through and submit the form around it, which moved focus
            // to the refusal and closed the list under the operator.
            if (open) event.preventDefault();
            // Never while loading: the list on screen is a spinner, and the
            // options still in memory belong to the previous parent or search.
            if (open && !loading && filtered[active]) commit(filtered[active]);
            return;
        }
        if (event.key === 'Escape' && open) {
            // Marked handled, so the dialog around it (useDialogKeyboard)
            // does not also take it: one Escape shuts one thing.
            event.preventDefault();
            setOpen(false);
        }
    };

    const create = async () => {
        if (!onCreate) return;
        const name = query.trim();
        if (name === '') return;
        setCreating(true);
        setCreateError(null);
        try {
            await onCreate(name);
            setQuery('');
            setOpen(false);
        } catch (err) {
            // A refused create used to vanish into an unhandled rejection: the
            // button stopped spinning and nothing said why.
            setCreateError(friendlyMessage(err, ar.combobox_create_failed));
        } finally {
            setCreating(false);
        }
    };

    const showCreate = onCreate !== undefined
        && query.trim() !== ''
        && !filtered.some((o) => o.name === query.trim());

    const listOpen = open && !disabled;
    const layerHost = (): Element => rootRef.current?.closest('[role="dialog"]') ?? document.body;
    const optionId = (index: number) => `${listId}-option-${index}`;
    const activeOption = listOpen && !loading && filtered[active] !== undefined ? optionId(active) : undefined;
    // Rows of the re-placed anchor: a create or retry row moves the list down.
    useLayoutEffect(() => {
        if (listOpen) place();
    }, [listOpen, showCreate, loadError, loading, place]);

    return (
        <div
            className="field combobox"
            ref={rootRef}
            // Tab to another control closes the list. A press with no new
            // focus (a tap on an option, on touch) is the click's to decide:
            // closing here unmounted the list under the finger before.
            onBlur={(event) => {
                const next = event.relatedTarget as Node | null;
                if (next !== null && !isInside(next)) setOpen(false);
            }}
        >
            <label htmlFor={`${listId}-input`}>{label}</label>

            <div className="combobox__anchor" ref={anchorRef}>
            <div className="combobox__control">
                <input
                    ref={inputRef}
                    id={`${listId}-input`}
                    type="text"
                    role="combobox"
                    aria-expanded={listOpen}
                    aria-controls={listId}
                    aria-activedescendant={activeOption}
                    aria-autocomplete="list"
                    autoComplete="off"
                    disabled={disabled}
                    value={open ? query : (selected?.name ?? '')}
                    placeholder={disabled ? (disabledHint ?? placeholder) : placeholder}
                    onFocus={() => !disabled && setOpen(true)}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        setCreateError(null);
                        setOpen(true);
                    }}
                    onKeyDown={onKeyDown}
                />
                {value !== null && !disabled && (
                    <button
                        type="button"
                        className="combobox__clear"
                        aria-label={ar.combobox_clear}
                        onClick={() => {
                            onChange(null);
                            setQuery('');
                        }}
                    >
                        ×
                    </button>
                )}
            </div>

            {/* In the field, not the floating list: buttons there would sit
                outside the dialog's Tab order. A failed load stays said until
                it is retried, rather than leaving with the list. */}
            {!disabled && !loading && loadError && (
                <p className="combobox__msg combobox__msg--error" role="alert">
                    {loadError}
                    {onRetry && (
                        <button
                            type="button"
                            className="btn btn-sm btn-ghost"
                            // Back to the field with its list open, so what loads is in front of them.
                            onClick={() => { onRetry(); setOpen(true); inputRef.current?.focus(); }}
                        >
                            {ar.retry}
                        </button>
                    )}
                </p>
            )}
            {listOpen && showCreate && (
                <div className="combobox__create">
                    <button type="button" className="btn btn-sm" disabled={creating} onClick={create}>
                        {creating ? ar.saving : `${createLabel ?? ar.combobox_create}: ${query.trim()}`}
                    </button>
                </div>
            )}
            </div>

            {selected && inactiveCurrent && selected.id === inactiveCurrent.id && (
                <span className="badge badge-warn combobox__inactive">{ar.hierarchy_inactive}</span>
            )}

            {listOpen && rect !== null && (loading || !loadError || filtered.length > 0) && createPortal(
                <ul
                    ref={listRef}
                    className="combobox__list"
                    id={listId}
                    role="listbox"
                    aria-label={label}
                    style={{
                        top: rect.drop === 'down' ? rect.top : undefined,
                        bottom: rect.drop === 'up' ? window.innerHeight - rect.top : undefined,
                        left: clampStart(rect.left, rect.width),
                        width: rect.width,
                        maxHeight: Math.min(COMFORTABLE, layerRoom(rect, window.innerHeight)),
                    }}
                >
                    {loading && <li className="combobox__msg">{ar.loading}</li>}
                    {!loading && !loadError && filtered.length === 0 && (
                        <li className="combobox__msg">{emptyText ?? ar.combobox_empty}</li>
                    )}
                    {!loading && filtered.map((option, index) => (
                        <li
                            key={option.id}
                            id={optionId(index)}
                            data-index={index}
                            role="option"
                            aria-selected={option.id === value}
                            className={`combobox__option${index === active ? ' combobox__option--active' : ''}`}
                            /*
                             * Click, not pointerdown.
                             *
                             * A finger landing on a row is not a choice — it is
                             * usually the start of a scroll. Committing at
                             * finger-down meant that on a phone this list could
                             * not be scrolled at all: the first row the finger
                             * touched was selected and the list closed, so the
                             * hierarchy filters picked a branch nobody asked
                             * for. Preventing the default made it worse by
                             * cancelling the scroll gesture itself.
                             *
                             * The default is still refused for a mouse, and
                             * only for a mouse: it is what stops a press from
                             * pulling focus out of the search box, so the caret
                             * stays where someone typing expects it. Touch is
                             * left alone, which is the whole point.
                             */
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => commit(option)}
                            onMouseEnter={() => setActive(index)}
                        >
                            {option.name}
                        </li>
                    ))}
                </ul>,
                layerHost(),
            )}

            {createError && <p className="err" role="alert">{createError}</p>}
            {error && <p className="err">{error}</p>}
        </div>
    );
}
