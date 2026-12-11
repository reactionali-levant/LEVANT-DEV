import { ANALYTICS_PERIODS, type AnalyticsPeriodKey } from '../../api/dashboardAnalyticsContract';
import { ar } from '../../i18n/ar';

type Props = {
    value: AnalyticsPeriodKey;
    onChange: (period: AnalyticsPeriodKey) => void;
    disabled?: boolean;
};

/**
 * The period presets, as one segmented row above everything they scope.
 *
 * Only named presets: the server turns each into exact boundaries in the
 * application's timezone and returns them, so the page never computes "this
 * month" in the browser's timezone.
 */
export function AnalyticsPeriodPicker({ value, onChange, disabled = false }: Props) {
    return (
        <div className="segmented dash-period" role="radiogroup" aria-label={ar.dashboard_period_label}>
            {ANALYTICS_PERIODS.map((period) => (
                <button
                    key={period}
                    type="button"
                    role="radio"
                    aria-checked={value === period}
                    className={`segmented__item${value === period ? ' is-active' : ''}`}
                    disabled={disabled}
                    onClick={() => onChange(period)}
                >
                    {ar[`dashboard_period_${period}`]}
                </button>
            ))}
        </div>
    );
}
