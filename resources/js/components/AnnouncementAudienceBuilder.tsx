import { FormEvent, useState } from 'react';
import {
    adminSearchIntakeAnnouncementUsers,
    IntakeAnnouncementAudience,
    IntakeAnnouncementRecipientType,
} from '../api/intake';
import { friendlyMessage } from '../api/client';
import { MultiSelect } from './MultiSelect';
import { ar } from '../i18n/ar';

export const ANNOUNCEMENT_KINDS: IntakeAnnouncementRecipientType[] = ['sender', 'supervisor', 'operator'];

/** The server refuses more than this many named people (AnnouncementAudience::MAX_USERS). */
const MAX_NAMED = 200;

export type NamedPerson = { id: number; name: string };

type Props = {
    audience: IntakeAnnouncementAudience;
    named: NamedPerson[];
    classifications: { id: number; name: string; is_active: boolean }[];
    disabled: boolean;
    onChange: (audience: IntakeAnnouncementAudience, named: NamedPerson[]) => void;
};

/**
 * Who an announcement is for: Classifications (every one the sender may
 * address, or a chosen few), the identity kinds inside them, and people named
 * one by one in addition. It only draws the choice — what may be reached is
 * decided by the server on every preview, save and send.
 */
export function AnnouncementAudienceBuilder({ audience, named, classifications, disabled, onChange }: Props) {
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<{ users: { id: number; name: string; email: string }[]; total: number } | null>(null);
    const [searchError, setSearchError] = useState<string | null>(null);
    const [searching, setSearching] = useState(false);

    const everyClassification = audience.classification_ids === null;

    function setKinds(kind: IntakeAnnouncementRecipientType, on: boolean) {
        const kinds = on ? [...audience.recipient_types, kind] : audience.recipient_types.filter((k) => k !== kind);
        onChange({ ...audience, recipient_types: ANNOUNCEMENT_KINDS.filter((k) => kinds.includes(k)) }, named);
    }

    function addPerson(person: NamedPerson) {
        if (audience.user_ids.includes(person.id) || audience.user_ids.length >= MAX_NAMED) return;
        onChange({ ...audience, user_ids: [...audience.user_ids, person.id] }, [...named, person]);
    }

    function removePerson(id: number) {
        onChange({ ...audience, user_ids: audience.user_ids.filter((u) => u !== id) }, named.filter((p) => p.id !== id));
    }

    async function search(e: FormEvent) {
        e.preventDefault();
        setSearching(true); setSearchError(null);
        try {
            setFound(await adminSearchIntakeAnnouncementUsers(query.trim()));
        } catch (err) {
            setFound(null);
            setSearchError(friendlyMessage(err, ar.generic_error));
        } finally {
            setSearching(false);
        }
    }

    return (
        <fieldset className="field" disabled={disabled} style={{ border: 0, padding: 0, margin: 0 }}>
            <label>{ar.ann_audience}</label>
            <p className="desc">{ar.ann_audience_hint}</p>

            <div className="chips" role="radiogroup" style={{ marginBlockEnd: '.5rem' }}>
                <button type="button" role="radio" aria-checked={everyClassification} className={everyClassification ? 'chip chip--active' : 'chip'}
                    onClick={() => onChange({ ...audience, classification_ids: null }, named)}>{ar.ann_scope_all}</button>
                <button type="button" role="radio" aria-checked={!everyClassification} className={!everyClassification ? 'chip chip--active' : 'chip'}
                    onClick={() => onChange({ ...audience, classification_ids: audience.classification_ids ?? [] }, named)}>{ar.ann_scope_some}</button>
            </div>
            {!everyClassification && (classifications.length === 0
                ? <p className="empty">{ar.ann_scope_none_offered}</p>
                : <MultiSelect
                    values={(audience.classification_ids ?? []).map(String)}
                    options={classifications.map((c) => ({ value: String(c.id), label: c.name }))}
                    placeholder={ar.ann_scope_pick}
                    aria-label={ar.ann_scope_pick}
                    onChange={(values) => onChange({ ...audience, classification_ids: values.map(Number) }, named)}
                />)}

            <p className="desc" style={{ marginBlockStart: '.75rem' }}>{ar.ann_kinds}</p>
            <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap' }}>
                {ANNOUNCEMENT_KINDS.map((kind) => (
                    <label key={kind} className="choice">
                        <input type="checkbox" checked={audience.recipient_types.includes(kind)} onChange={(e) => setKinds(kind, e.target.checked)} />
                        <span>{ar[`ann_kind_${kind}`]}</span>
                    </label>
                ))}
            </div>

            <p className="desc" style={{ marginBlockStart: '.75rem' }}>{ar.ann_people}</p>
            {named.length > 0 && (
                <div className="chips" style={{ marginBlockEnd: '.5rem' }}>
                    {named.map((p) => (
                        <button key={p.id} type="button" className="chip chip--active" aria-label={ar.ann_people_remove.replace(':name', p.name)} onClick={() => removePerson(p.id)}>
                            {p.name} ×
                        </button>
                    ))}
                </div>
            )}
            {audience.user_ids.length >= MAX_NAMED && <p className="desc">{ar.ann_people_max.replace(':max', String(MAX_NAMED))}</p>}
            <div style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <input style={{ flex: '2 1 240px' }} value={query} onChange={(e) => setQuery(e.target.value)} placeholder={ar.ann_people_ph}
                    onKeyDown={(e) => { if (e.key === 'Enter' && query.trim().length >= 2) void search(e); }} />
                <button type="button" className="btn btn-sm btn-secondary" disabled={searching || query.trim().length < 2} onClick={(e) => void search(e)}>
                    {ar.ann_people_search}
                </button>
            </div>
            {searchError && <p className="desc" style={{ color: 'var(--danger)' }}>{searchError}</p>}
            {found && found.users.length === 0 && <p className="empty">{ar.ann_people_none}</p>}
            {found && found.users.length > 0 && (
                <ul style={{ listStyle: 'none', padding: 0, margin: '.5rem 0 0', display: 'flex', flexDirection: 'column', gap: '.25rem' }}>
                    {found.users.map((u) => (
                        <li key={u.id} style={{ display: 'flex', gap: '.5rem', alignItems: 'center', justifyContent: 'space-between' }}>
                            <span>{u.name} <span style={{ color: 'var(--ink-soft)', fontSize: '.8rem' }}>{u.email}</span></span>
                            <button type="button" className="btn btn-sm btn-secondary" disabled={audience.user_ids.includes(u.id) || audience.user_ids.length >= MAX_NAMED}
                                onClick={() => addPerson({ id: u.id, name: u.name })}>{ar.ann_people_add}</button>
                        </li>
                    ))}
                    {found.total > found.users.length && (
                        <li className="desc">{ar.ann_people_more.replace(':shown', String(found.users.length)).replace(':total', String(found.total))}</li>
                    )}
                </ul>
            )}
        </fieldset>
    );
}
