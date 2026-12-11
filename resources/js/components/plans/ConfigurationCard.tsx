import { FormEvent, useState } from 'react';
import { addConfigurationPrice, PlanConfiguration, updatePlanConfiguration } from '../../api/commercialPlans';
import {
    BLANK_FIXED_PRICE_FORM, currentPrice, fixedPricePayload, formatMinor, previewComponents, PricingMethod, publicationPayload,
} from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { ConfirmAction } from './ConfirmAction';
import { PlanField } from './PlanFormControls';
import { fill, ltr, unavailable } from './planText';
import type { PlanAct } from './planAct';

type Props = {
    configuration: PlanConfiguration;
    method: PricingMethod;
    archived: boolean;
    busy: boolean;
    act: PlanAct;
};

/**
 * One configuration: what it sells, what it would sell for NOW in USD and why
 * (the server's own preview — this never computes a price), where it is
 * published, and its fixed final price.
 *
 * Publication was a bare checkbox in a table cell that wrote on change; a
 * stray click published a configuration. It is a labelled button that asks
 * first, naming the configuration and the request type (owner review of
 * PR #103) — the write is unchanged: one flag, through `publicationPayload`.
 */
export function ConfigurationCard({ configuration, method, archived, busy, act }: Props) {
    const [fixedForm, setFixedForm] = useState(BLANK_FIXED_PRICE_FORM);
    const preview = configuration.usd_preview;
    const lines = previewComponents(preview);
    const fixed = currentPrice(configuration.fixed_prices);

    async function submitFixed(event: FormEvent) {
        event.preventDefault();
        if (!fixedForm.sell_price.trim()) return;
        const saved = await act(() => addConfigurationPrice(configuration.id, fixedPricePayload(fixedForm)), ar.plan_done_price);
        if (saved) setFixedForm(BLANK_FIXED_PRICE_FORM);
    }

    const publication = (direction: 'published_new_activation' | 'published_plan_change', title: string, requests: string) => {
        const published = configuration[direction];

        return (
            <div className="plan-publish">
                <span className="plan-publish__title">{title}</span>
                <span className={`badge ${published ? 'badge-ok' : 'badge-soft'}`}>{published ? ar.plan_blocks_published : ar.plan_blocks_unpublished}</span>
                {!archived && (
                    <ConfirmAction
                        tone={published ? 'neutral' : 'primary'}
                        label={published ? ar.plan_blocks_unpublish : ar.plan_blocks_publish}
                        triggerLabel={fill(published ? ar.plan_blocks_unpublish_label : ar.plan_blocks_publish_label, { configuration: configuration.label, direction: requests })}
                        message={fill(published ? ar.plan_confirm_unpublish : ar.plan_confirm_publish, { configuration: ltr(configuration.label), direction: requests })}
                        disabled={busy}
                        onConfirm={() => act(() => updatePlanConfiguration(configuration.id, publicationPayload(direction, !published)), ar.plan_done_publication)}
                    />
                )}
            </div>
        );
    };

    return (
        <article className="plan-config" aria-label={configuration.label}>
            <header className="plan-config__head">
                <bdi dir="ltr" className="plan-config__label">{configuration.label}</bdi>
                <span className="plan-config__total"><bdi dir="ltr">{configuration.total_data_gb} GB</bdi></span>
            </header>

            <div className="plan-config__price">
                <span className="plan-config__caption">{ar.plan_blocks_price_now}</span>
                {preview.unavailable_reason === null ? (
                    <>
                        <bdi dir="ltr" className="plan-config__amount">{formatMinor(preview.sell_price_minor, preview.minor_unit_exponent)} {preview.currency}</bdi>
                        <span className="badge badge-soft">{preview.pricing_basis === 'fixed_price' ? ar.plan_blocks_basis_fixed : ar.plan_blocks_basis_formula}</span>
                        {lines.length > 0 && (
                            <dl className="plan-breakdown">
                                {lines.map((line, index) => (
                                    <div key={index} className="plan-breakdown__row">
                                        <dt>{line.kind === 'base' ? ar.plan_blocks_base_line : fill(ar.plan_blocks_block_line, { quantity: line.quantity, size: ltr(`${line.size ?? ''} GB`) })}</dt>
                                        <dd><bdi dir="ltr">{line.kind === 'base' ? line.line : `${line.quantity} × ${line.unit} = ${line.line}`}</bdi></dd>
                                    </div>
                                ))}
                                <div className="plan-breakdown__row plan-breakdown__row--sum">
                                    <dt>{ar.plan_blocks_sum_line}</dt>
                                    <dd><bdi dir="ltr">{formatMinor(preview.sell_price_minor, preview.minor_unit_exponent)}</bdi></dd>
                                </div>
                            </dl>
                        )}
                    </>
                ) : <span className="badge badge-warn plan-config__unavailable">{unavailable(preview.unavailable_reason)}</span>}
            </div>

            <div className="plan-config__publish">
                {publication('published_new_activation', ar.plan_blocks_for_activation, ar.plan_blocks_requests_activation)}
                {publication('published_plan_change', ar.plan_blocks_for_change, ar.plan_blocks_requests_change)}
            </div>

            <div className="plan-config__fixed">
                <span className="plan-config__caption">
                    {ar.plan_blocks_current_fixed}: {fixed === null
                        ? ar.plan_blocks_no_fixed
                        : <bdi dir="ltr">{formatMinor(fixed.sell_price_minor, fixed.minor_unit_exponent)} {fixed.currency}</bdi>}
                </span>
                {!archived && (
                    <form className="plan-config__fixed-form" onSubmit={(event) => void submitFixed(event)}>
                        <PlanField label={ar.plan_blocks_fixed_price} help={method === 'fixed' ? ar.plan_blocks_fixed_required_hint : ar.plan_blocks_fixed_override_hint}>
                            {({ id, helpId }) => (
                                <div className="plan-amount-input">
                                    <input id={id} type="text" dir="ltr" className="plan-ltr" inputMode="decimal" placeholder={ar.plan_amount_placeholder}
                                           aria-describedby={helpId} value={fixedForm.sell_price}
                                           onChange={(e) => setFixedForm({ ...fixedForm, sell_price: e.target.value })} />
                                    <input type="text" dir="ltr" className="plan-ltr plan-currency" maxLength={3} aria-label={ar.plan_admin_currency}
                                           value={fixedForm.currency} onChange={(e) => setFixedForm({ ...fixedForm, currency: e.target.value.toUpperCase() })} />
                                </div>
                            )}
                        </PlanField>
                        <button className="btn btn-secondary btn-sm" type="submit" disabled={busy || !fixedForm.sell_price.trim()}>{ar.plan_blocks_set_fixed_price}</button>
                    </form>
                )}
            </div>
        </article>
    );
}
