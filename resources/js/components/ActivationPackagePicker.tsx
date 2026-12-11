import { activationPackageLabel, type ActivationPackage } from '../api/activationPackage';
import { ar } from '../i18n/ar';

/**
 * The package choice, as an explicit act — two buttons and no default.
 *
 * Used wherever a New Activation is approved on the web: a Supervisor
 * deciding somebody else's request, and a Supervisor or Operator committing
 * their own. The bot draws the same two choices as a keyboard.
 */
export function ActivationPackagePicker({
    prompt,
    busy,
    onChoose,
    onCancel,
    packages = ['100gb', 'unlimited'],
}: {
    prompt: string;
    busy: boolean;
    onChoose: (activationPackage: ActivationPackage) => void;
    onCancel?: () => void;
    packages?: readonly ActivationPackage[];
}) {
    return (
        <div>
            <p className="sub">{prompt}</p>
            <div style={{ display: 'flex', gap: '.5rem', marginTop: '.75rem', flexWrap: 'wrap' }}>
                {packages.map((activationPackage) => (
                    <button
                        key={activationPackage}
                        type="button"
                        className="btn btn-sm btn-primary"
                        disabled={busy}
                        onClick={() => onChoose(activationPackage)}
                    >
                        {activationPackageLabel(activationPackage)}
                    </button>
                ))}
                {onCancel !== undefined && (
                    <button type="button" className="btn btn-sm" disabled={busy} onClick={onCancel}>
                        {ar.approvals_cancel}
                    </button>
                )}
            </div>
        </div>
    );
}
