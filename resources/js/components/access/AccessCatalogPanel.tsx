import type { CatalogGroup } from '../../api/accessContract';
import { ar } from '../../i18n/ar';

type Props = {
    catalog: CatalogGroup[];
};

/**
 * «دليل الصلاحيات» — every permission the platform knows, grouped, in Arabic.
 * The raw key is kept under «تفاصيل تقنية» for whoever needs to grep for it;
 * nobody has to read one to understand what a permission does.
 */
export function AccessCatalogPanel({ catalog }: Props) {
    return (
        <div className="acc-catalog">
            {catalog.map((group) => (
                <section key={group.key} className="card acc-group">
                    <h2 className="acc-group__title">{group.title}</h2>
                    <ul className="acc-perm-list">
                        {group.permissions.map((permission) => (
                            <li key={permission.key} className="acc-perm-row">
                                <div className="acc-perm-row__main">
                                    <div className="acc-perm-row__label">
                                        {permission.label}
                                        {permission.explicit_only && (
                                            <span className="badge badge-warn acc-badge" title={ar.acc_explicit_only_hint}>
                                                {ar.acc_explicit_only}
                                            </span>
                                        )}
                                    </div>
                                    <div className="acc-perm-row__desc">{permission.description}</div>
                                    <details className="acc-tech">
                                        <summary>{ar.acc_technical}</summary>
                                        <code dir="ltr">{permission.key}</code>
                                    </details>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </div>
    );
}
