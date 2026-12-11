import { AppShell } from '../components/AppShell';
import { Icon } from '../components/Icon';
import { ar } from '../i18n/ar';

/**
 * Help / Support landing page. Step-by-step Arabic guides for the three
 * things every employee needs to do (install, pair, use) plus a "common
 * issues" card mapping symptoms to the right next step. Each card is
 * fronted by an emoji glyph rather than a custom icon — keeps the page
 * approachable and avoids extra SVG plumbing for non-functional decoration.
 */
export function HelpPage() {
    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.help_title}</h1>
                    <p className="sub">{ar.help_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            <div className="help-grid">
                <article className="help-card">
                    <header className="help-card__head">
                        <span className="help-card__icon"><Icon name="puzzle" size={22} /></span>
                        <h3>{ar.help_section_install}</h3>
                    </header>
                    <ol>
                        {ar.help_install_steps.map((s, i) => <li key={i}>{s}</li>)}
                    </ol>
                </article>

                <article className="help-card">
                    <header className="help-card__head">
                        <span className="help-card__icon"><Icon name="link" size={22} /></span>
                        <h3>{ar.help_section_pair}</h3>
                    </header>
                    <ol>
                        {ar.help_pair_steps.map((s, i) => <li key={i}>{s}</li>)}
                    </ol>
                </article>

                <article className="help-card">
                    <header className="help-card__head">
                        <span className="help-card__icon"><Icon name="sheet" size={22} /></span>
                        <h3>{ar.help_section_use}</h3>
                    </header>
                    <ol>
                        {ar.help_use_steps.map((s, i) => <li key={i}>{s}</li>)}
                    </ol>
                </article>

                <article className="help-card">
                    <header className="help-card__head">
                        <span className="help-card__icon"><Icon name="alert" size={22} /></span>
                        <h3>{ar.help_section_issues}</h3>
                    </header>
                    <ul>
                        <li>{ar.help_issue_no_code}</li>
                        <li>{ar.help_issue_forbidden}</li>
                        <li>{ar.help_issue_token_old}</li>
                        <li>{ar.help_issue_extension_dead}</li>
                    </ul>
                </article>
            </div>

            <section className="card" style={{ marginTop: '1rem', textAlign: 'center' }}>
                <header className="help-card__head" style={{ justifyContent: 'center' }}>
                    <span className="help-card__icon"><Icon name="help" size={22} /></span>
                    <h3>{ar.help_contact}</h3>
                </header>
                <p className="desc" style={{ textAlign: 'center' }}>{ar.help_contact_intro}</p>
            </section>
        </AppShell>
    );
}
