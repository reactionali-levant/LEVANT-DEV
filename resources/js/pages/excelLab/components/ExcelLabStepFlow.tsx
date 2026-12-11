import { ar } from '../../../i18n/ar';

interface Step {
    num: number;
    label: string;
}

interface Props {
    steps: Step[];
}

export default function ExcelLabStepFlow({ steps }: Props) {
    return (
        <ol className="step-flow" aria-label={ar.excel_lab_steps_aria}>
            {steps.map((s) => (
                <li key={s.num} className="step-flow__item">
                    <span className="step-flow__num">{s.num}</span>
                    <span className="step-flow__txt">{s.label}</span>
                </li>
            ))}
        </ol>
    );
}
