import { ChangeEvent, useId } from 'react';
import { ar } from '../../../i18n/ar';

interface Props {
    label: string;
    hint?: string;
    accept: string;
    file: File | null;
    onChange: (file: File | null) => void;
    required?: boolean;
}

export default function FileField({ label, hint, accept, file, onChange, required }: Props) {
    const id = useId();
    function onPick(e: ChangeEvent<HTMLInputElement>) {
        onChange(e.target.files?.[0] ?? null);
    }
    return (
        <div className={`file-field ${file ? 'file-field--filled' : ''}`}>
            <label htmlFor={id} className="file-field__label">
                <span className="file-field__title">{label}</span>
                {hint && <span className="file-field__hint">{hint}</span>}
            </label>
            <input
                id={id}
                type="file"
                accept={accept}
                onChange={onPick}
                required={required}
                className="file-field__input"
            />
            {file && (
                <p className="file-field__chosen">
                    {ar.excel_file_chosen} <strong>{file.name}</strong> · {humanSize(file.size)}
                </p>
            )}
        </div>
    );
}

function humanSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}
