/**
 * The bot-status card on «إعدادات البوت» (2026-10-22): what the server says
 * about a bot's maintenance, and what the card may offer.
 *
 * Import-free, like the other contract modules, so `npm run test:contract`
 * runs it with no axios and no DOM.
 *
 * The rule it holds: the status shown is what the bot is doing (`enabled`, the
 * webhook's own decision), never the administrator's switch alone. While the
 * server's variables force maintenance the card says «متوقف للصيانة» and offers
 * no way to "restart" it — the switch here cannot lift what the server imposes.
 */

export type BotMaintenance = {
    bot: string;
    /** What the bot is doing now: the server's variables OR the switch here. */
    enabled: boolean;
    /** The administrator's switch on this page. */
    runtimeEnabled: boolean;
    /** The server's variables put the bot in maintenance; not liftable here. */
    serverEnforced: boolean;
    changedAt: string | null;
    changedBy: string | null;
};

export type BotMaintenanceAction = 'pause' | 'resume';

export type BotMaintenanceView = {
    status: 'running' | 'maintenance';
    /** The one button the card draws, or null for none. */
    action: BotMaintenanceAction | null;
    /** Say that the server keeps the bot paused whatever this page does. */
    serverEnforced: boolean;
};

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function stringOrNull(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null;
}

/**
 * The server's answer, or null when it is not one. Only real booleans count:
 * a state the page cannot read is shown as an error, never guessed as
 * «يعمل بشكل طبيعي».
 */
export function normalizeBotMaintenance(raw: unknown): BotMaintenance | null {
    if (!isRecord(raw)) return null;
    const { bot, enabled, runtime_enabled: runtimeEnabled, server_enforced: serverEnforced } = raw;
    if (typeof bot !== 'string' || typeof enabled !== 'boolean'
        || typeof runtimeEnabled !== 'boolean' || typeof serverEnforced !== 'boolean') {
        return null;
    }

    return {
        bot,
        enabled,
        runtimeEnabled,
        serverEnforced,
        changedAt: stringOrNull(raw.changed_at),
        changedBy: stringOrNull(raw.changed_by),
    };
}

/**
 * What the card shows and offers.
 *
 * - Running: «إيقاف البوت مؤقتًا».
 * - Paused by this page: «إعادة تشغيل البوت».
 * - While the server forces maintenance: no button at all, whether or not
 *   this page paused it too — «إعادة تشغيل البوت» would not restart it, and
 *   the card says the server keeps it paused.
 */
export function botMaintenanceView(state: BotMaintenance): BotMaintenanceView {
    const status = state.enabled ? 'maintenance' : 'running';
    const action: BotMaintenanceAction | null = state.serverEnforced
        ? null
        : state.runtimeEnabled ? 'resume' : 'pause';

    return { status, action, serverEnforced: state.serverEnforced };
}
