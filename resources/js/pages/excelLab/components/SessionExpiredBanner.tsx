import { Link, useLocation } from 'react-router-dom';
import { ar } from '../../../i18n/ar';

/**
 * Shown when an Excel Lab API call returns 401 — the SPA's cookie session
 * is no longer valid. Stops the user from staring at a silent failure or
 * a polling loop hammering the server.
 */
export default function SessionExpiredBanner() {
    const location = useLocation();
    const from = `${location.pathname}${location.search}`;
    return (
        <section className="card excel-session-expired" role="alert">
            <h2>{ar.excel_session_expired_title}</h2>
            <p>{ar.excel_session_expired_body}</p>
            <div className="excel-session-expired__actions">
                <Link to="/login" state={{ from }} className="btn">{ar.excel_session_expired_login}</Link>
                <Link to="/tools/excel-lab" className="btn btn-secondary btn-sm">{ar.excel_lab_back_to_hub}</Link>
            </div>
        </section>
    );
}
