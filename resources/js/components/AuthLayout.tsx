import type { ReactNode } from 'react';
import { ar } from '../i18n/ar';

/**
 * The way into the platform: login, the two-factor challenge, two-factor
 * setup, and accepting an invitation.
 *
 * All four used to be a 420px white card floating in the middle of a field of
 * tiled stars. The stars were a placeholder — an eight-pointed SVG repeated
 * every 80px at 4% opacity — and they belonged to nothing: there is no star in
 * the identity, in the logo, or anywhere else in the product.
 *
 * What replaced them is the thing that actually is the identity. The navy is
 * the logo's dominant colour and it is the one surface in the whole
 * application allowed to be dark, which makes the sign-in screen the only
 * place the brand gets to speak at full volume. The form sits beside it on the
 * pale tint, with no card around it — a box inside a box adds a frame and says
 * nothing, and at this size the form is obviously the form.
 *
 * The panel's texture is two very soft radial fields of the brand teal, drawn
 * in CSS. No image, nothing to load, nothing to go missing on a slow
 * connection — and on a screen that is the first thing anybody sees, on
 * connections that are not reliable here, that matters more than the texture
 * does.
 *
 * On a phone the panel becomes a short header instead of disappearing: the
 * logo is how somebody confirms they are on the right site before typing a
 * password into it.
 */
type Props = {
    title: string;
    subtitle?: string;
    children: ReactNode;
    /** Two-factor setup carries a QR code and recovery codes; it needs room. */
    wide?: boolean;
};

export function AuthLayout({ title, subtitle, children, wide = false }: Props) {
    return (
        <div className="auth">
            <aside className="auth__brand">
                <img
                    className="auth__logo"
                    src="/brand/logo-horizontal-white.svg"
                    alt={ar.brand}
                    width={196}
                    height={44}
                />
                <p className="auth__pitch">{ar.login_subtitle}</p>
                <span className="auth__rule" aria-hidden />
                <p className="auth__note">{ar.invite_only_note}</p>
            </aside>

            <main className={`auth__panel${wide ? ' auth__panel--wide' : ''}`}>
                <div className="auth__content">
                    <h1 className="auth__title">{title}</h1>
                    {subtitle !== undefined && <p className="auth__subtitle">{subtitle}</p>}
                    {children}
                </div>
            </main>
        </div>
    );
}
