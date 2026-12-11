import { useId } from 'react';
import { Icon } from './Icon';
import { ar } from '../i18n/ar';

/**
 * A search box.
 *
 * There were two kinds. Inside a `.field` wrapper it picked up the control
 * shape and looked like everything else; written bare — as it was in the
 * senders table header — it got nothing at all, and rendered as a 28px box
 * with a hairline border and square corners in the middle of a page built on
 * 44px rounded controls. Nobody wrote a second style; the second style was the
 * absence of the first.
 *
 * So this exists to make the bare case impossible. It carries `.control`, which
 * is where height, padding, radius, border and focus come from, and adds the
 * two things a search box has that a text field does not: a magnifier on the
 * reading edge and a clear button that appears once there is something to
 * clear.
 *
 * `type="search"` rather than `text`: it is what the field is, it gives mobile
 * keyboards a search key, and the browser's own clear affordance is suppressed
 * because it draws on the wrong edge in a right-to-left layout.
 */
type Props = {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    label?: string;
    disabled?: boolean;
    id?: string;
    className?: string;
    'aria-label'?: string;
    onSubmit?: () => void;
};

export function SearchField({
    value, onChange, placeholder, label, disabled = false, id, className, onSubmit, ...rest
}: Props) {
    const reactId = useId();
    const fieldId = id ?? `search-${reactId}`;

    const control = (
        <div className={`search-field${className === undefined ? '' : ` ${className}`}`}>
            <Icon name="search" size={16} className="search-field__icon" />
            <input
                id={fieldId}
                type="search"
                className="control search-field__input"
                value={value}
                placeholder={placeholder}
                disabled={disabled}
                aria-label={label === undefined ? rest['aria-label'] ?? placeholder : undefined}
                onChange={(event) => onChange(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && onSubmit !== undefined) {
                        event.preventDefault();
                        onSubmit();
                    }
                }}
            />
            {value !== '' && !disabled && (
                <button
                    type="button"
                    className="search-field__clear"
                    onClick={() => onChange('')}
                    aria-label={ar.search_clear}
                >
                    <Icon name="plus" size={14} />
                </button>
            )}
        </div>
    );

    if (label === undefined) return control;

    return (
        <div className="field">
            <label htmlFor={fieldId}>{label}</label>
            {control}
        </div>
    );
}
