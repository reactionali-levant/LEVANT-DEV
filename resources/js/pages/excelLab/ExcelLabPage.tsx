import { ReactNode } from 'react';
import { Link } from 'react-router-dom';

import { ar } from '../../i18n/ar';

/**
 * Excel Lab — Tool Hub.
 *
 * Landing page for the Excel Lab module. Presents the available
 * tools as cards (each focused on one workflow) plus a planned-
 * tools section for roadmap visibility. The hub itself has no
 * backend calls — it is a navigation surface.
 */
export default function ExcelLabPage() {
    return (
        <div className="page">
            <header className="page-header">
                <h1>{ar.excel_lab_hub_title}</h1>
                <p className="sub">{ar.excel_lab_hub_subtitle}</p>
            </header>
            <div className="gold-rule" />

            <section className="card excel-hub__intro">
                <h2>{ar.excel_lab_hub_what_title}</h2>
                <p>{ar.excel_lab_hub_what_body}</p>
                <ul className="excel-hub__guarantees">
                    <li>{ar.excel_lab_hub_guarantee_1}</li>
                    <li>{ar.excel_lab_hub_guarantee_2}</li>
                    <li>{ar.excel_lab_hub_guarantee_3}</li>
                    <li>{ar.excel_lab_hub_guarantee_4}</li>
                </ul>
                <p className="excel-hub__history-link">
                    <Link to="/tools/excel-lab/history">{ar.excel_lab_hub_history_link}</Link>
                </p>
            </section>

            <section className="excel-hub__section">
                <header className="excel-hub__section-head">
                    <h2>{ar.excel_lab_hub_ready_title}</h2>
                    <p className="excel-hub__section-sub">{ar.excel_lab_hub_ready_sub}</p>
                </header>
                <div className="ext-grid">
                    <ReadyToolCard
                        title={ar.excel_lab_card_inv_title}
                        description={ar.excel_lab_card_inv_desc}
                        inputs={ar.excel_lab_card_inv_inputs}
                        output={ar.excel_lab_card_inv_output}
                        previewSupport
                        href="/tools/excel-lab/inventory-update"
                        statusLabel={ar.excel_lab_hub_status_ready}
                    />
                    <ReadyToolCard
                        title={ar.excel_lab_card_price_title}
                        description={ar.excel_lab_card_price_desc}
                        inputs={ar.excel_lab_card_price_inputs}
                        output={ar.excel_lab_card_price_output}
                        previewSupport
                        href="/tools/excel-lab/bulk-price-update"
                        statusLabel={ar.excel_lab_hub_status_ready}
                    />
                    <ReadyToolCard
                        title={ar.excel_lab_card_inspect_title}
                        description={ar.excel_lab_card_inspect_desc}
                        inputs={ar.excel_lab_card_inspect_inputs}
                        output={ar.excel_lab_card_inspect_output}
                        href="/tools/excel-lab/inspect"
                        statusLabel={ar.excel_lab_hub_status_ready}
                    />
                </div>
            </section>

            <section className="excel-hub__section">
                <header className="excel-hub__section-head">
                    <h2>{ar.excel_lab_hub_planned_title}</h2>
                    <p className="excel-hub__section-sub">{ar.excel_lab_hub_planned_sub}</p>
                </header>
                <div className="ext-grid">
                    <PlannedToolCard
                        title={ar.excel_lab_planned_merge_title}
                        description={ar.excel_lab_planned_merge_desc}
                    />
                    <PlannedToolCard
                        title={ar.excel_lab_planned_reconcile_title}
                        description={ar.excel_lab_planned_reconcile_desc}
                    />
                    <PlannedToolCard
                        title={ar.excel_lab_planned_dupes_title}
                        description={ar.excel_lab_planned_dupes_desc}
                    />
                    <PlannedToolCard
                        title={ar.excel_lab_planned_import_title}
                        description={ar.excel_lab_planned_import_desc}
                    />
                    <PlannedToolCard
                        title={ar.excel_lab_planned_clean_title}
                        description={ar.excel_lab_planned_clean_desc}
                    />
                    <PlannedToolCard
                        title={ar.excel_lab_planned_sync_title}
                        description={ar.excel_lab_planned_sync_desc}
                    />
                </div>
            </section>
        </div>
    );
}

interface ReadyToolCardProps {
    title: string;
    description: string;
    inputs: string;
    output: string;
    previewSupport?: boolean;
    href: string;
    statusLabel: string;
}

function ReadyToolCard({ title, description, inputs, output, previewSupport, href, statusLabel }: ReadyToolCardProps) {
    return (
        <article className="ext-card excel-tool-card">
            <header className="excel-tool-card__head">
                <h3>{title}</h3>
                <span className="badge badge-ok">{statusLabel}</span>
            </header>
            <p className="excel-tool-card__desc">{description}</p>
            <ToolMeta
                items={[
                    { label: ar.excel_lab_hub_meta_input, value: inputs },
                    { label: ar.excel_lab_hub_meta_output, value: output },
                    { label: ar.excel_lab_hub_meta_preview, value: previewSupport ? ar.excel_lab_hub_preview_supported : ar.excel_lab_hub_preview_readonly },
                ]}
            />
            <footer className="excel-tool-card__footer">
                <Link to={href} className="btn btn-block">{ar.excel_lab_hub_open_tool}</Link>
            </footer>
        </article>
    );
}

interface PlannedToolCardProps {
    title: string;
    description: string;
}

function PlannedToolCard({ title, description }: PlannedToolCardProps) {
    return (
        <article className="ext-card excel-tool-card excel-tool-card--planned" aria-disabled="true">
            <header className="excel-tool-card__head">
                <h3>{title}</h3>
                <span className="badge badge-soft">{ar.excel_lab_hub_status_planned}</span>
            </header>
            <p className="excel-tool-card__desc">{description}</p>
            <footer className="excel-tool-card__footer">
                <button type="button" className="btn btn-block" disabled>{ar.excel_lab_hub_not_available}</button>
            </footer>
        </article>
    );
}

function ToolMeta({ items }: { items: { label: string; value: ReactNode }[] }) {
    return (
        <dl className="excel-tool-card__meta">
            {items.map((it) => (
                <div key={it.label} className="excel-tool-card__meta-row">
                    <dt>{it.label}</dt>
                    <dd>{it.value}</dd>
                </div>
            ))}
        </dl>
    );
}
