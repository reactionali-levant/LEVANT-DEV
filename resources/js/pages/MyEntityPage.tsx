import { useCallback, useEffect, useState } from 'react';
import {
    fetchMyBranches,
    isCopyablePublicCode,
    type SenderBranch,
    type SenderBranchesPayload,
} from '../api/senderWorkspace';
import { errorStatus, friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

/**
 * «جهاتي ومواقعي» — every branch this sender may file for, and the codes for
 * the places inside each.
 *
 * Plural, and the title changed with it. A page called «جهتي» that lists two is
 * worse than one that lists the wrong thing: it tells somebody there is one
 * choice while Telegram is about to offer two.
 *
 * There is nothing to choose here and nothing to send. The branches come from
 * the session; the client cannot ask for a different set, because there is no
 * parameter for it. That is why the page has no filters, no search and no
 * navigation into the hierarchy — it is not a view of the tree, it is a view of
 * what this person may use.
 *
 * **This is where the names are.** The bot sends codes and only codes, and
 * somebody has to be able to find out which code means which place. A page
 * behind a session and a second factor, on our own servers, is the right place
 * for that; a chat message that passes through Telegram is not.
 *
 * Branches that cannot currently be filed against are still listed, marked. One
 * that silently disappeared would leave a sender wondering why the bot offers
 * less than the page promised, with nothing to point at.
 */
export function MyEntityPage() {
    const [data, setData] = useState<SenderBranchesPayload | null>(null);
    const [loading, setLoading] = useState(true);
    const [denied, setDenied] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [copied, setCopied] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            setData(await fetchMyBranches());
            setDenied(false);
        } catch (err) {
            // A 403 here means the sender's own account is not fully set up —
            // an answer, not a fault, and worded as something they can act on.
            if (errorStatus(err) === 403) {
                setDenied(true);
                setData(null);
            } else {
                setError(friendlyMessage(err, ar.generic_error));
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => { void load(); }, [load]);

    if (loading) {
        return <AppShell><section className="card accounts-state">{ar.loading}</section></AppShell>;
    }

    if (denied || (data !== null && data.entities.length === 0)) {
        return (
            <AppShell>
                <div className="page-header"><h1>{ar.my_entity_title}</h1></div>
                <div className="gold-rule" />
                <section className="card accounts-state">
                    <h2>{ar.my_entity_setup_incomplete}</h2>
                    <p className="desc">{ar.my_entity_setup_note}</p>
                </section>
            </AppShell>
        );
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.my_entity_title}</h1>
                    <p className="sub">{ar.my_entity_intro}</p>
                </div>
            </div>
            <div className="gold-rule" />

            {error && <div className="alert alert-error">{error}</div>}

            {data?.entities.map((branch) => (
                <BranchCard
                    key={branch.id}
                    branch={branch}
                    onCopy={(code) => {
                        void navigator.clipboard?.writeText(code);
                        setCopied(code);
                    }}
                />
            ))}

            {copied !== null && (
                <p className="muted">{ar.my_entity_copy}: <bdi className="accounts-mono">{copied}</bdi></p>
            )}
        </AppShell>
    );
}

function BranchCard({ branch, onCopy }: { branch: SenderBranch; onCopy: (code: string) => void }) {
    return (
        <section className="card">
            <div className="accounts-pending__head">
                <div>
                    <h2 className="card-title">{branch.name}</h2>
                    <p className="muted">{ar.my_entity_classification}: {branch.classification.name}</p>
                </div>
                {/*
                  * The branch's own code, beside its name.
                  *
                  * This is the pairing the page exists to provide: the bot asks
                  * "which branch" with nothing but codes, and this is the only
                  * surface that says which is which.
                  */}
                {isCopyablePublicCode(branch.public_code) ? (
                    <button
                        type="button"
                        className="accounts-copy"
                        title={ar.my_entity_copy}
                        onClick={() => onCopy(branch.public_code as string)}
                    >
                        <bdi className="accounts-mono">{branch.public_code}</bdi>
                    </button>
                ) : (
                    <span className="muted">{ar.my_entity_code_pending}</span>
                )}
            </div>

            {!branch.is_active && (
                <p className="muted">
                    <span className="badge badge-warn">{ar.my_entity_inactive}</span>
                    {' '}{ar.my_entity_branch_inactive_note}
                </p>
            )}

            {branch.places.length === 0 ? (
                <p className="desc">{ar.my_entity_no_places}</p>
            ) : (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.md_name}</th>
                                <th>{ar.md_public_code}</th>
                                <th>{ar.md_status}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {branch.places.map((place) => (
                                <tr key={place.id} className={place.is_active ? undefined : 'is-archived'}>
                                    <td>{place.name}</td>
                                    <td>
                                        {isCopyablePublicCode(place.public_code) ? (
                                            <button
                                                type="button"
                                                className="accounts-copy"
                                                title={ar.my_entity_copy}
                                                onClick={() => onCopy(place.public_code as string)}
                                            >
                                                {/* Left-to-right inside the RTL page, the same
                                                    treatment serials get, so the code reads in
                                                    the order it was issued. */}
                                                <bdi className="accounts-mono">{place.public_code}</bdi>
                                            </button>
                                        ) : (
                                            <span className="muted">{ar.my_entity_code_pending}</span>
                                        )}
                                    </td>
                                    <td>
                                        {place.is_active
                                            ? <span className="badge badge-ok">{ar.md_active}</span>
                                            : <span className="badge badge-warn">{ar.my_entity_inactive}</span>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
