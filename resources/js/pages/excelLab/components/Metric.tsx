type Props = {
    label: string;
    value: number;
    tone?: 'ok' | 'warn' | 'error';
};

export default function Metric({ label, value, tone }: Props) {
    const cls = tone === 'ok' ? 'stat__value stat__value--ok'
              : tone === 'error' ? 'stat__value stat__value--error'
              : 'stat__value';
    const valueStyle = tone === 'warn' ? { color: 'var(--warn)' } : undefined;
    return (
        <div className="stat">
            <div className="stat__label">{label}</div>
            <div className={cls} style={valueStyle}>{value.toLocaleString('ar-EG')}</div>
        </div>
    );
}
