import { Link } from 'react-router-dom';
import { ar } from '../../../i18n/ar';

interface Props {
    title: string;
    subtitle: string;
}

export default function ExcelLabToolHeader({ title, subtitle }: Props) {
    return (
        <>
            <header className="page-header">
                <div className="excel-tool-head">
                    <div>
                        <p className="excel-tool-head__crumb">
                            <Link to="/tools/excel-lab">{ar.excel_lab_crumb_root}</Link>
                            <span className="excel-tool-head__sep">·</span>
                            <span>{title}</span>
                        </p>
                        <h1>{title}</h1>
                        <p className="sub">{subtitle}</p>
                    </div>
                    <div className="excel-tool-head__actions">
                        <Link to="/tools/excel-lab" className="btn btn-secondary btn-sm">{ar.excel_lab_back_to_hub}</Link>
                        <Link to="/tools/excel-lab/history" className="btn btn-ghost btn-sm">{ar.excel_lab_view_history}</Link>
                    </div>
                </div>
            </header>
            <div className="gold-rule" />
        </>
    );
}
