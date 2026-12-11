import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    ExtensionCard,
    extensionDownloadUrl,
    listExtensions,
    listPlatformHelpLinks,
    PlatformHelpLink,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Icon, IconName } from '../components/Icon';
import { ar } from '../i18n/ar';

/**
 * Which icon an extension gets.
 *
 * Was an emoji per key. Emoji are drawn by the operating system, so a card was
 * a flat glyph on one machine and a full-colour cartoon on another, and the
 * envelope in particular rendered blue on Windows — a colour that appears
 * nowhere in this identity.
 */
function glyphFor(key: string): IconName {
    if (key.includes('starlink') || key.includes('mail')) return 'inbox';
    if (key.includes('telegram')) return 'link';
    if (key.includes('vpn'))      return 'shield';
    return 'puzzle';
}

/**
 * Extensions Hub.
 *
 * Each card always shows the install instructions parsed as a numbered
 * list and an optional warnings block, regardless of whether a ZIP is
 * configured. The actions row offers Install (download or scroll-to-
 * instructions), Pair, and Manage devices.
 */
export function ExtensionsHubPage() {
    const [items, setItems] = useState<ExtensionCard[] | null>(null);
    const [helpLinks, setHelpLinks] = useState<PlatformHelpLink[]>([]);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        listExtensions()
            .then(setItems)
            .catch((err) => {
                setItems([]);
                setError(friendlyMessage(err, ar.generic_error));
            });
        // Help links are a separate, non-blocking fetch — failure here
        // shouldn't block the whole page since the cards themselves
        // are the primary content.
        listPlatformHelpLinks().then(setHelpLinks).catch(() => setHelpLinks([]));
    }, []);

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.hub_title}</h1>
                    <p className="sub">{ar.hub_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {helpLinks.length > 0 && <PlatformHelpLinksSection links={helpLinks} />}

            {/* No global step-flow here on purpose. The platform hosts
                multiple extensions, only some of which have a pairing
                flow. Each ext-card drives its own actions conditional
                on what the extension actually supports (install /
                pair / devices / install guide). */}

            {error && <div className="alert alert-error">{error}</div>}

            {items === null && <p className="empty">{ar.loading}</p>}
            {items && items.length === 0 && <p className="empty">{ar.hub_no_extensions}</p>}

            {items && items.length > 0 && (
                <div className="ext-grid">
                    {items.map((ext) => <ExtensionCardView key={ext.key} ext={ext} />)}
                </div>
            )}
        </AppShell>
    );
}

function PlatformHelpLinksSection({ links }: { links: PlatformHelpLink[] }) {
    return (
        <section className="card platform-help-links" aria-label={ar.hub_help_links_title}>
            <h2 className="platform-help-links__title">{ar.hub_help_links_title}</h2>
            <ul className="platform-help-links__list">
                {links.map((link) => (
                    <li key={link.id}>
                        <a href={link.url} target="_blank" rel="noopener noreferrer"
                           className="platform-help-link">
                            <span className="platform-help-link__icon" aria-hidden>
                                <Icon name={isYouTube(link.url) ? 'play' : 'external'} size={15} />
                            </span>
                            <span className="platform-help-link__title">{link.title}</span>
                        </a>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function ExtensionCardView({ ext }: { ext: ExtensionCard }) {
    const guide = parseInstructions(ext.install_instructions ?? '');
    const instructionsId = `inst-${ext.key}`;
    const hasGuide = guide.steps.length > 0 || guide.warnings.length > 0 || !!guide.preamble;

    /*
     * The warnings, minus the one that repeats the heading.
     *
     * The guide data carries a first entry reading "تنبيهات" directly under a
     * heading reading "تنبيهات مهمة", so the box opened by saying the same
     * word twice. Filtered here rather than edited in the data: the guides are
     * authored elsewhere and the same mistake will arrive again.
     */
    const warnings = (guide?.warnings ?? []).filter(
        (w) => w.trim() !== '' && !ar.hub_install_warnings.startsWith(w.trim()),
    );

    return (
        <article className="ext-card">
            <header>
                <div className="ext-card__icon"><Icon name={glyphFor(ext.key)} size={26} /></div>
                <div className="ext-card__title">
                    <h3>{ext.name}</h3>
                    <span className="ver">
                        {ext.status === 'active'
                            ? <span className="badge badge-ok">{ar.hub_status_active}</span>
                            : <span className="badge badge-warn">{ar.hub_status_coming}</span>}
                    </span>
                </div>
            </header>

            {ext.description && <p className="ext-desc">{ext.description}</p>}

            <div className="ext-meta">
                <div className="ext-meta__item">
                    <span className="label">{ar.ext_meta_pkg}</span>
                    <span className="val">{ext.has_download ? ar.ext_meta_pkg_zip : ar.ext_meta_pkg_inline}</span>
                </div>
                {ext.pairing_url && (
                    <div className="ext-meta__item">
                        <span className="label">{ar.ext_meta_pairing}</span>
                        <span className="val">✓</span>
                    </div>
                )}
                {ext.tokens_url && (
                    <div className="ext-meta__item">
                        <span className="label">{ar.ext_meta_devices}</span>
                        <span className="val">✓</span>
                    </div>
                )}
            </div>

            {ext.status === 'active' && (
                <div className="ext-actions">
                    {/*
                      * One primary, and everything else secondary at the same
                      * height.
                      *
                      * This row carried four treatments — filled, outlined and
                      * two ghosts — so it read as four unrelated things rather
                      * than one action and its alternatives. A ghost button
                      * inside a row of real ones is a link pretending to be a
                      * button: different weight, and on a touch screen its
                      * edges are invisible.
                      */}
                    {ext.has_download
                        ? <a className="btn" href={extensionDownloadUrl(ext.key)}>{ar.hub_install}</a>
                        : <a className="btn" href={`#${instructionsId}`}>{ar.hub_install}</a>}

                    {ext.pairing_url && <Link to={ext.pairing_url} className="btn btn-secondary">{ar.hub_pair}</Link>}
                    {ext.tokens_url  && <Link to={ext.tokens_url}  className="btn btn-secondary">{ar.hub_manage_devices}</Link>}
                    {hasGuide && <a className="btn btn-secondary" href={`#${instructionsId}`}>{ar.ext_view_guide}</a>}
                </div>
            )}

            {hasGuide && (
                <section id={instructionsId} className="ext-install">
                    <h4 className="ext-install-title">{ar.hub_install_title}</h4>

                    {guide.preamble && <p className="ext-install-preamble">{guide.preamble}</p>}

                    {guide.steps.length > 0 && (
                        <ol className="ext-install-steps">
                            {guide.steps.map((s, i) => <li key={i}>{s}</li>)}
                        </ol>
                    )}

                    {warnings.length > 0 && (
                        <div className="ext-install-warn">
                            <strong className="ext-install-warn__head">
                                <Icon name="alert" size={16} />
                                {ar.hub_install_warnings}
                            </strong>
                            <ul>
                                {warnings.map((w, i) => <li key={i}>{w}</li>)}
                            </ul>
                        </div>
                    )}

                    <p className="footer-note">{ar.hub_install_help}</p>
                </section>
            )}

        </article>
    );
}

function isYouTube(url: string): boolean {
    return /(?:^|\.)(youtube\.com|youtu\.be)/i.test(url);
}

/**
 * Parse a free-form install_instructions blob into:
 *   - steps:    numbered (1.) or bulleted (•) lines before any warnings marker
 *   - warnings: lines after a marker like ⚠️ / "تنبيه" / "تنبيهات"
 *   - preamble: lines before the first step (rare)
 */
function parseInstructions(raw: string): { steps: string[]; warnings: string[]; preamble: string } {
    const lines = raw.split(/\r?\n/);
    const steps: string[] = [];
    const warnings: string[] = [];
    const preambleLines: string[] = [];
    let inWarnings = false;

    const numberedRe = /^\s*\d+[.)\-]\s+(.*)$/;
    const bulletRe   = /^\s*[•\-\*]\s+(.*)$/;
    const warnMarker = /(⚠️|تنبيه|تنبيهات)/;

    for (const rawLine of lines) {
        const line = rawLine.trim();
        if (line === '') continue;

        if (warnMarker.test(line) && !numberedRe.test(line)) {
            inWarnings = true;
            const stripped = line
                .replace(warnMarker, '')
                .replace(/[:：]/g, '')
                .replace(/^\s*[\-•]\s*/, '')
                .trim();
            if (stripped !== '') warnings.push(stripped);
            continue;
        }

        const numbered = line.match(numberedRe);
        if (numbered) {
            (inWarnings ? warnings : steps).push(numbered[1].trim());
            continue;
        }

        const bullet = line.match(bulletRe);
        if (bullet) {
            (inWarnings ? warnings : steps).push(bullet[1].trim());
            continue;
        }

        if (steps.length === 0 && !inWarnings) {
            preambleLines.push(line);
        } else {
            const target = inWarnings ? warnings : steps;
            if (target.length > 0) {
                target[target.length - 1] += ' ' + line;
            } else {
                preambleLines.push(line);
            }
        }
    }

    return {
        steps,
        warnings,
        preamble: preambleLines.join(' ').trim(),
    };
}
