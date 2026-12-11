import { Link } from 'react-router-dom';
import {
    extensionWiderThanScope, surfaceReach,
    type AccessSurface, type IntakeIdentity, type ReachKind, type UserAccess,
} from '../../api/accessContract';
import { ar } from '../../i18n/ar';

type Props = {
    access: UserAccess;
};

const REACH_LABELS: Record<ReachKind, string> = {
    all: ar.acc_reach_all,
    scope: ar.acc_reach_scope,
    intake: ar.acc_reach_intake,
    none: ar.acc_reach_none,
};

const REACH_BADGES: Record<ReachKind, string> = {
    all: 'badge-ok',
    scope: 'badge-soft',
    intake: 'badge-soft',
    none: 'badge-soft',
};

const SURFACE_LABELS: Record<AccessSurface['key'], string> = {
    website_accounts: ar.acc_channel_website_accounts,
    telegram_lookup: ar.acc_channel_telegram_lookup,
    extension_operations: ar.acc_channel_extension_operations,
    intake_bot: ar.acc_channel_intake_bot,
};

const IDENTITY_LABELS: Record<IntakeIdentity['kind'], string> = {
    sender: ar.acc_identity_sender,
    classification_supervisor: ar.acc_identity_classification_supervisor,
    operator: ar.acc_identity_operator,
};

function reachText(surface: AccessSurface): string {
    const reach = surfaceReach(surface);
    if (reach === 'none' && surface.key === 'intake_bot') return ar.acc_reach_no_identity;
    return REACH_LABELS[reach];
}

/**
 * «ملخص الوصول» — one person's access, the result first.
 *
 * Every value is the server's (`UserAccessSummary`): the role and how many
 * exceptions sit on top of it, a dedicated Intake assignment when one owns the
 * scope, and every channel with the accounts it reaches. The Extension is its
 * own line, and when it reaches more than the website the page says so — so
 * "restricted to Classification A" is never read as covering the Extension.
 */
export function AccessSummaryCard({ access }: Props) {
    const summary = access.summary;
    if (summary === null) return null;

    const dedicated = summary.dedicated_assignment;
    const names = dedicated === null ? [] : [...dedicated.classifications, ...dedicated.entities].map((ref) => ref.name);

    return (
        <section className="card acc-summary">
            <h2>{ar.acc_summary_title}</h2>

            <dl className="acc-summary__facts">
                <div>
                    <dt>{ar.acc_summary_role}</dt>
                    <dd>{access.user.role_name}</dd>
                </div>
                <div>
                    <dt>{ar.acc_summary_exceptions}</dt>
                    <dd>
                        {summary.exceptions_count === 0
                            ? ar.acc_summary_no_exceptions
                            : ar.acc_summary_exceptions_n(summary.exceptions_count)}
                    </dd>
                </div>
            </dl>
            <p className="hint">{ar.acc_summary_role_hint}</p>

            {dedicated !== null && (
                <div className="acc-scope__summary acc-summary__dedicated">
                    <div>
                        {dedicated.role === 'sender'
                            ? ar.acc_scope_source_sender_assignment
                            : ar.acc_scope_source_supervisor_assignment}
                        {names.length > 0 && <>: {names.join('، ')}</>}
                    </div>
                    <div className="acc-summary__dedicated-hint">
                        {ar.acc_dedicated_hint} <Link to={dedicated.manage_path}>{ar.acc_identity_manage}</Link>
                    </div>
                    {dedicated.problems.length > 0 && (
                        <div className="alert alert-warn acc-summary__problem">{ar.acc_dedicated_problem}</div>
                    )}
                </div>
            )}

            {summary.intake_identities.length > 0 && (
                <div className="acc-summary__identities">
                    <span className="acc-summary__label">{ar.acc_summary_intake}</span>
                    <ul className="chips">
                        {summary.intake_identities.map((identity) => (
                            <li key={identity.kind} className="chip acc-summary__identity">
                                <Link to={identity.manage_path}>{IDENTITY_LABELS[identity.kind]}</Link>
                                {identity.operates_all_classifications ? (
                                    <span className="acc-grant__sub">{ar.acc_identity_all_classifications}</span>
                                ) : (
                                    identity.classifications &&
                                    identity.classifications.length > 0 && (
                                        <span className="acc-grant__sub">
                                            {identity.classifications.map((ref) => ref.name).join('، ')}
                                        </span>
                                    )
                                )}
                                {!identity.active && <span className="badge badge-warn acc-badge">{ar.acc_identity_inactive}</span>}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <h3 className="acc-subtitle">{ar.acc_channels_title}</h3>
            <ul className="acc-channels">
                {summary.surfaces.map((surface) => {
                    const reach = surfaceReach(surface);
                    return (
                        <li key={surface.key} className="acc-channel">
                            <span className="acc-channel__label">{SURFACE_LABELS[surface.key]}</span>
                            <span className={`badge ${REACH_BADGES[reach]}`}>{reachText(surface)}</span>
                            {surface.key === 'telegram_lookup' && reach !== 'none' && surface.telegram_linked === false && (
                                <span className="acc-grant__sub">{ar.acc_channel_not_linked}</span>
                            )}
                        </li>
                    );
                })}
            </ul>
            {extensionWiderThanScope(summary) && <p className="hint acc-summary__note">{ar.acc_extension_note}</p>}
        </section>
    );
}
