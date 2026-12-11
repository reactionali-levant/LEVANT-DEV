import { Link } from 'react-router-dom';
import { hasNavigationKey } from '../api/workspace';
import { AppShell } from '../components/AppShell';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

/**
 * «إدارة الاستقبال»: the one control plane for the intake bot (owner,
 * 2026-10-16) — every change to who may file, approve or work a request, where
 * a Classification's requests and conversations go, and what the bot
 * announces, starts from here. The bot itself administers nothing any more.
 *
 * Four groups, by the question an administrator arrives with: what is waiting,
 * who may act, where messages go, and what to tell everybody. Each card is a
 * link to the page that owns the job; the page itself counts and decides.
 *
 * No numbers here. A count on this page would be a second copy of one the
 * owning page already computes inside its own scope, and the first to drift.
 *
 * A card whose page is offered by a permission rather than by the admin role —
 * the identity pages, the Request Center, Data Entry — is shown only when the
 * server's workspace offers that entry: an administrator can be denied one by
 * name, and a card leading to a refusal is a broken promise.
 */
type Card = { to: string; title: string; text: string; entry?: string };

const sections: { title: string; intro: string; cards: Card[] }[] = [
    {
        title: ar.ic_work_title,
        intro: ar.ic_work_intro,
        cards: [
            { to: '/requests', title: ar.ic_requests, text: ar.ic_requests_text, entry: 'requests' },
            { to: '/admin/intake/submissions', title: ar.ic_submissions, text: ar.ic_submissions_text },
            { to: '/admin/intake/operations', title: ar.ic_operations, text: ar.ic_operations_text },
            { to: '/admin/intake/activations', title: ar.activation_ops_title, text: ar.ic_activations_text },
            { to: '/activation-data-entry', title: ar.nav_activation_data_entry, text: ar.ic_data_entry_text, entry: 'activation_data_entry' },
        ],
    },
    {
        title: ar.ic_people_title,
        intro: ar.ic_people_intro,
        cards: [
            { to: '/senders', title: ar.nav_senders, text: ar.ic_senders_text, entry: 'senders' },
            { to: '/admin/intake/supervisor-identities', title: ar.ic_supervisors, text: ar.ic_supervisors_text, entry: 'supervisor_identities' },
            { to: '/admin/intake/operators', title: ar.nav_intake_operators, text: ar.ic_operators_text, entry: 'intake_operators' },
            { to: '/admin/users', title: ar.nav_users, text: ar.ic_users_text, entry: 'users' },
        ],
    },
    {
        title: ar.ic_routing_title,
        intro: ar.ic_routing_intro,
        cards: [
            { to: '/admin/intake/groups', title: ar.ic_groups, text: ar.ic_groups_text },
            { to: '/admin/intake/classifications', title: ar.ic_classifications, text: ar.ic_classifications_text },
            { to: '/admin/intake/bot-settings', title: ar.ic_bot_settings, text: ar.ic_bot_settings_text },
        ],
    },
    {
        title: ar.ic_comms_title,
        intro: ar.ic_comms_intro,
        cards: [
            { to: '/admin/intake/announcements', title: ar.ann_title, text: ar.ic_announcements_text },
        ],
    },
];

export function AdminIntakePage() {
    const { workspace } = useAuth();

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.ic_title}</h1>
                    <p className="sub">{ar.ic_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {sections.map((section) => {
                const cards = section.cards.filter((card) => card.entry === undefined || hasNavigationKey(workspace, card.entry));
                if (cards.length === 0) return null;
                return (
                    <section key={section.title} className="control-section" aria-labelledby={`ic-${section.title}`}>
                        <h2 id={`ic-${section.title}`} className="md-section-heading">{section.title}</h2>
                        <p className="sub">{section.intro}</p>
                        <div className="control-grid">
                            {cards.map((card) => (
                                <Link key={card.to} to={card.to} className="card control-card">
                                    <h3>{card.title}</h3>
                                    <p className="sub">{card.text}</p>
                                </Link>
                            ))}
                        </div>
                    </section>
                );
            })}
        </AppShell>
    );
}
