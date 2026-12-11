import { useId, useRef, useState } from 'react';
import { Icon } from './Icon';
import { ar } from '../i18n/ar';

/**
 * Choosing a file.
 *
 * This was a bare `<input type="file">`, so the import panel — the screen an
 * operator uses to load five thousand accounts — showed a grey "Choose File"
 * button in the browser's own font, with an English "No file chosen" beside
 * it, inside an otherwise Arabic right-to-left interface. It was the single
 * most obviously unstyled thing in the product, and no amount of CSS reaches
 * it: the control is drawn by the browser.
 *
 * So the native input is still the input — it is what the form submits, what
 * the file dialog belongs to, and what assistive technology understands — and
 * it is hidden visually rather than replaced. `sr-only`, not
 * `display: none`: a hidden input is not focusable, and a keyboard user would
 * lose the control entirely. The label is what people see and press, and a
 * label pointing at a file input opens the dialog natively, with no click
 * handler and no way for the two to drift apart.
 *
 * The filename truncates from the middle. A long name in this system usually
 * differs from another long name at the END — `accounts-2026-08-inventory.csv`
 * against `accounts-2026-09-inventory.csv` — and clipping the tail hides
 * exactly the part somebody is checking.
 */
type Props = {
    label: string;
    accept?: string;
    hint?: string;
    error?: string;
    disabled?: boolean;
    file: File | null;
    onChange: (file: File | null) => void;
};

/** A size somebody can read, rather than a byte count. */
function readableSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function FileField({ label, accept, hint, error, disabled = false, file, onChange }: Props) {
    const id = useId();
    const inputRef = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);

    const clear = () => {
        onChange(null);
        // The native input keeps its own value, and a form that re-picks the
        // same file after a clear fires no change event unless this is reset.
        if (inputRef.current !== null) inputRef.current.value = '';
        inputRef.current?.focus();
    };

    return (
        <div className="field file-field">
            <label htmlFor={id}>{label}</label>

            <div
                className={`file-field__box${dragging ? ' is-dragging' : ''}${disabled ? ' is-disabled' : ''}`}
                onDragOver={(event) => { if (!disabled) { event.preventDefault(); setDragging(true); } }}
                onDragLeave={() => setDragging(false)}
                onDrop={(event) => {
                    if (disabled) return;
                    event.preventDefault();
                    setDragging(false);
                    const dropped = event.dataTransfer.files[0] ?? null;
                    if (dropped !== null) onChange(dropped);
                }}
            >
                <input
                    ref={inputRef}
                    id={id}
                    type="file"
                    className="sr-only"
                    accept={accept}
                    disabled={disabled}
                    aria-describedby={error !== undefined ? `${id}-error` : undefined}
                    onChange={(event) => onChange(event.target.files?.[0] ?? null)}
                />

                {/* The label IS the button. Pointing it at the input is what
                    opens the dialog — no click handler, so the visible control
                    and the real one cannot come apart. */}
                <label htmlFor={id} className="btn btn-secondary file-field__pick">
                    <Icon name="upload" size={16} />
                    <span>{file === null ? ar.file_pick : ar.file_replace}</span>
                </label>

                {file === null ? (
                    <span className="file-field__empty">{ar.file_none}</span>
                ) : (
                    <>
                        <span className="file-field__name" title={file.name}>{file.name}</span>
                        <span className="file-field__size">{readableSize(file.size)}</span>
                        <button
                            type="button"
                            className="file-field__clear"
                            onClick={clear}
                            disabled={disabled}
                            aria-label={`${ar.file_remove}: ${file.name}`}
                        >
                            <Icon name="plus" size={15} />
                        </button>
                    </>
                )}
            </div>

            {hint !== undefined && <p className="hint">{hint}</p>}
            {error !== undefined && <p className="err" id={`${id}-error`}>{error}</p>}
        </div>
    );
}
