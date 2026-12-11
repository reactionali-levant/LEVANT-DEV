import { ReactNode, useId } from 'react';

/**
 * The three control shapes the plans page is built from.
 *
 * The page used to put a bare `<input>` inside a `<label>` in a grid of
 * `minmax(180px, 1fr)` columns. A bare input is outside `.field`, so it got
 * the browser's own box — 20px tall beside a 44px dropdown — and a grid item
 * keeps its content's width, so a long product id in a dropdown pushed the
 * whole row past the card and the page scrolled sideways on a tablet.
 * Every field here is a `.field` with a real `<label for>`, and the grids
 * these sit in let a column shrink (`.plan-fields`).
 */
type FieldProps = {
    label: string;
    help?: string;
    /** Takes the whole row: a description, a product picker, a long id. */
    wide?: boolean;
    children: (ids: { id: string; helpId: string | undefined }) => ReactNode;
};

export function PlanField({ label, help, wide = false, children }: FieldProps) {
    const id = useId();
    const helpId = help === undefined ? undefined : `${id}-help`;

    return (
        <div className={`field plan-field${wide ? ' plan-field--wide' : ''}`}>
            <label htmlFor={id}>{label}</label>
            {children({ id, helpId })}
            {help !== undefined && <p id={helpId} className="field-help">{help}</p>}
        </div>
    );
}

type CheckProps = {
    label: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (checked: boolean) => void;
};

export function PlanCheck({ label, checked, disabled = false, onChange }: CheckProps) {
    return (
        <label className="check plan-check">
            <input type="checkbox" checked={checked} disabled={disabled} onChange={(event) => onChange(event.target.checked)} />
            <span>{label}</span>
        </label>
    );
}

type Choice<T extends string> = { value: T; title: string; hint: string };

type ChoicesProps<T extends string> = {
    legend: string;
    value: T;
    options: Array<Choice<T>>;
    disabled?: boolean;
    onChange: (value: T) => void;
};

/**
 * A choice whose options need a sentence each — a plan's kind, its pricing
 * method. A dropdown hides the explanation until it is open, and these are
 * exactly the choices that need it read before choosing.
 */
export function PlanChoices<T extends string>({ legend, value, options, disabled = false, onChange }: ChoicesProps<T>) {
    const name = useId();

    return (
        <fieldset className="plan-choices">
            <legend>{legend}</legend>
            <div className="plan-choices__options">
                {options.map((option) => (
                    <label key={option.value} className={`plan-choice${option.value === value ? ' is-checked' : ''}`}>
                        <input
                            type="radio"
                            name={name}
                            value={option.value}
                            checked={option.value === value}
                            disabled={disabled}
                            onChange={() => onChange(option.value)}
                        />
                        <span className="plan-choice__body">
                            <span className="plan-choice__title">{option.title}</span>
                            <span className="plan-choice__hint">{option.hint}</span>
                        </span>
                    </label>
                ))}
            </div>
        </fieldset>
    );
}
