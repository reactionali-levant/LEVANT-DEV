import { Fragment, KeyboardEvent, ReactNode, useId, useState } from 'react';
import { CommercialPlan, ProviderProduct } from '../../api/commercialPlans';
import { currentPrice, formatMinor, planFormFrom } from '../../api/commercialPlanForm';
import { ar } from '../../i18n/ar';
import { DataBlockPlanPanel } from '../DataBlockPlanPanel';
import { Icon } from '../Icon';
import { PlanMappingsPanel } from './PlanMappingsPanel';
import { PlanOverview } from './PlanOverview';
import { PlanPricesPanel } from './PlanPricesPanel';
import { PlanSyncRecognitionPanel, syncRecognitionSummary } from './PlanSyncRecognitionPanel';
import { fill, text } from './planText';
import type { PlanAct } from './planAct';

type Props = { plan: CommercialPlan; providerProducts: ProviderProduct[]; busy: boolean; act: PlanAct; allowConfigCreation: boolean };

type Tab = 'overview' | 'prices' | 'mappings' | 'blocks';

const STATUS_TONE: Record<CommercialPlan['status'], string> = {
    active: 'badge-ok', draft: 'badge-soft', disabled: 'badge-warn', archived: 'badge-soft',
};

/** `50 GB`, `65.00 USD`: a left-to-right figure inside Arabic, kept whole. */
function figure(value: string): ReactNode {
    return <bdi dir="ltr">{value}</bdi>;
}

/**
 * The line that says what a plan sells and for how much, before anything is
 * opened. Figures are isolated: written into the Arabic sentence as plain
 * text, `100 GB` rendered as «GB 100» and a price's currency jumped sides.
 */
function summaryFacts(plan: CommercialPlan): Array<[string, ReactNode]> {
    const blocks = plan.data_blocks;
    if (blocks === null) {
        const price = currentPrice(plan.prices);

        return [
            ['data', plan.is_unlimited ? ar.plan_summary_unlimited : figure(`${plan.data_allowance_gb ?? '—'} GB`)],
            ['price', price === null
                ? ar.plan_summary_no_price
                : <>{figure(`${formatMinor(price.sell_price_minor, price.minor_unit_exponent)} ${price.currency}`)} {ar.plan_summary_monthly}</>],
        ];
    }
    const base = currentPrice(plan.prices);
    const published = blocks.configurations.filter((c) => c.published_new_activation || c.published_plan_change).length;

    return [
        ['data', blocks.block_rules.length === 0 ? ar.plan_summary_no_blocks : (
            <>{ar.plan_summary_blocks} {blocks.block_rules.map((rule, index) => (
                <Fragment key={rule.id}>{index > 0 && '، '}{figure(`${rule.block_size_gb} GB`)}</Fragment>
            ))}</>
        )],
        ['price', blocks.pricing_method === 'fixed'
            ? ar.plan_summary_per_configuration
            : base === null
                ? ar.plan_summary_no_price
                : <>{ar.plan_summary_base} {figure(`${formatMinor(base.sell_price_minor, base.minor_unit_exponent)} ${base.currency}`)} {ar.plan_summary_base_rest}</>],
        ['configurations', fill(ar.plan_summary_configurations, { count: blocks.configurations.length, published })],
    ];
}

/**
 * One plan: a summary row that opens into its four parts — settings and
 * status, selling prices, Starlink mappings, and (for a data-block plan) its
 * rules and configurations. One part at a time, so an open plan is a page of
 * one subject rather than every form at once.
 */
export function PlanCard({ plan, providerProducts, busy, act, allowConfigCreation }: Props) {
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState<Tab>('overview');
    const id = useId();
    const blocks = plan.configuration_kind === 'data_blocks';
    const tabs: Array<[Tab, string]> = [
        ['overview', ar.plan_tab_overview],
        ['prices', ar.plan_tab_prices],
        ['mappings', ar.plan_tab_mappings],
        ...(blocks ? [['blocks', ar.plan_tab_blocks] as [Tab, string]] : []),
    ];
    const visibleIn = [
        plan.visible_in_new_activation ? ar.plan_direction_new_activation : null,
        plan.visible_in_plan_change ? ar.plan_direction_plan_change : null,
    ].filter((label): label is string => label !== null);

    // Arrow keys move between tabs, as a tablist is expected to; in a
    // right-to-left list the next tab is to the LEFT.
    const onTabKey = (event: KeyboardEvent<HTMLButtonElement>) => {
        const step = event.key === 'ArrowLeft' ? 1 : event.key === 'ArrowRight' ? -1 : 0;
        if (step === 0) return;
        event.preventDefault();
        const index = tabs.findIndex(([key]) => key === tab);
        const next = tabs[(index + step + tabs.length) % tabs.length][0];
        setTab(next);
        document.getElementById(`${id}-tab-${next}`)?.focus();
    };

    return (
        <article className={`plan-card${open ? ' is-open' : ''}${plan.status === 'archived' ? ' is-archived' : ''}`}>
            <button
                type="button"
                className="plan-card__summary"
                data-plan-toggle
                aria-expanded={open}
                aria-controls={open ? `${id}-body` : undefined}
                onClick={() => setOpen((was) => !was)}
            >
                <span className="plan-card__identity">
                    <span className="plan-card__name">{plan.name_ar}</span>
                    <span className="plan-card__badges">
                        <span className={`badge ${STATUS_TONE[plan.status]}`}>{text(`plan_status_${plan.status}`)}</span>
                        <span className="badge badge-soft">{blocks ? ar.plan_kind_data_blocks_short : ar.plan_kind_fixed_short}</span>
                    </span>
                </span>
                <span className="plan-card__facts">
                    <bdi dir="ltr" className="plan-code">{plan.key}</bdi>
                    {summaryFacts(plan).map(([key, fact]) => <span key={key}>{fact}</span>)}
                    <span>{visibleIn.length === 0 ? ar.plan_summary_hidden : `${ar.plan_admin_visibility_group}: ${visibleIn.join('، ')}`}</span>
                    {blocks
                        // A data-block plan's base mapping IS what its block rules attach to.
                        ? (plan.mappings.length === 0
                            ? <span className="plan-card__warn">{ar.plan_summary_unmapped}</span>
                            : <span>{fill(ar.plan_summary_mapped, { count: plan.mappings.length })}</span>)
                        : syncRecognitionSummary(plan)}
                </span>
                <span className="plan-card__toggle">
                    {open ? ar.plan_summary_close : ar.plan_summary_manage}
                    <Icon name="chevron" size={14} className="plan-card__chevron" />
                </span>
            </button>

            {open && (
                <div id={`${id}-body`} className="plan-card__body">
                    <div className="tabs plan-tabs" role="tablist" aria-label={ar.plan_tabs_label}>
                        {tabs.map(([key, label]) => (
                            <button
                                key={key}
                                id={`${id}-tab-${key}`}
                                type="button"
                                role="tab"
                                aria-selected={tab === key}
                                aria-controls={`${id}-panel`}
                                tabIndex={tab === key ? 0 : -1}
                                className={`tab${tab === key ? ' tab--active' : ''}`}
                                onClick={() => setTab(key)}
                                onKeyDown={onTabKey}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    <div id={`${id}-panel`} role="tabpanel" aria-labelledby={`${id}-tab-${tab}`} className="plan-card__panel">
                        {tab === 'overview' && <PlanOverview key={JSON.stringify(planFormFrom(plan))} plan={plan} busy={busy} act={act} />}
                        {tab === 'prices' && <PlanPricesPanel plan={plan} busy={busy} act={act} />}
                        {tab === 'mappings' && <>
                            {!blocks && <PlanSyncRecognitionPanel plan={plan} />}
                            <PlanMappingsPanel plan={plan} providerProducts={providerProducts} busy={busy} act={act} />
                        </>}
                        {tab === 'blocks' && <DataBlockPlanPanel plan={plan} providerProducts={providerProducts} busy={busy} act={act} allowConfigCreation={allowConfigCreation} />}
                    </div>
                </div>
            )}
        </article>
    );
}
