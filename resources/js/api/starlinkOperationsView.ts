/**
 * How one «سجل عمليات Starlink» row reads to a person.
 *
 * Two different kinds of row share the table, and the page used to render
 * them the same way: an operation a LEVANT employee PERFORMED (a button of
 * the Extension, or Starlink's own page while the Extension watched), and a
 * change made OUTSIDE LEVANT, directly in Starlink, that a later sync found
 * by comparing Starlink with LEVANT. For the second kind LEVANT does not know
 * who acted; the person on the row only DETECTED it, through their sync. An
 * empty performer cell next to that person's name read as though they had
 * done it — so the view says «unknown, outside LEVANT» in so many words, and
 * names the person as who detected it.
 *
 * A third kind is neither: a READING (`service_stop_observed`), Starlink's
 * state as a live sync found it — the line was stopped then. Nobody did
 * anything, so there is no performer, and it must never read as a change
 * made outside LEVANT; the person is who read it.
 *
 * Before/after values are explicit «from» and «to», never an arrow: in a
 * right-to-left page `a ← b` reads either way.
 *
 * Pure — no strings, no DOM — so `tests/js/starlinkOperationsView.test.ts`
 * can hold it to that.
 */

/** Structural, so this module needs nothing else to run under Node. */
export type OperationPerson = { id: number; name: string };

export type PerformerView =
    | { kind: 'person'; person: OperationPerson }
    /** Changed outside LEVANT: nobody LEVANT can name did it. */
    | { kind: 'unknown_external' }
    /** A reading of Starlink's state: nothing was done, by anybody. */
    | { kind: 'provider_reading' }
    | { kind: 'none' };

export type ChangeView =
    /** A financial value the reader may not see: neither side is shown. */
    | { kind: 'hidden' }
    | { kind: 'values'; from: string | null; to: string | null }
    | { kind: 'none' };

export type OperationRowView = {
    external: boolean;
    reading: boolean;
    performer: PerformerView;
    /** Who DETECTED an external change, or READ the state — never on an operation somebody performed. */
    detectedBy: OperationPerson | null;
    change: ChangeView;
};

/** The facts of a `StarlinkOperationEvent` this reading depends on. */
type RowFacts = {
    external_change: boolean;
    provider_reading?: boolean;
    performed_by: OperationPerson | null;
    observed_by: OperationPerson | null;
    previous_value: string | null;
    new_value: string | null;
    values_hidden: boolean;
};

export function describeOperationRow(row: RowFacts): OperationRowView {
    const external = row.external_change === true;
    const reading = !external && row.provider_reading === true;

    let performer: PerformerView;
    if (external) {
        // Never the observer: they found the change, they did not make it.
        performer = { kind: 'unknown_external' };
    } else if (reading) {
        // Nothing was done: the observer read Starlink's state.
        performer = { kind: 'provider_reading' };
    } else if (row.performed_by) {
        performer = { kind: 'person', person: row.performed_by };
    } else {
        performer = { kind: 'none' };
    }

    let change: ChangeView;
    if (row.values_hidden) {
        change = { kind: 'hidden' };
    } else if (row.previous_value === null && row.new_value === null) {
        change = { kind: 'none' };
    } else {
        change = { kind: 'values', from: row.previous_value, to: row.new_value };
    }

    return {
        external,
        reading,
        performer,
        detectedBy: external || reading ? row.observed_by : null,
        change,
    };
}
