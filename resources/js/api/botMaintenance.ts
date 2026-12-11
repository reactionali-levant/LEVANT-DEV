import { api } from './client';
import { normalizeBotMaintenance, type BotMaintenance } from './botMaintenanceContract';

export { botMaintenanceView, normalizeBotMaintenance } from './botMaintenanceContract';
export type { BotMaintenance, BotMaintenanceAction, BotMaintenanceView } from './botMaintenanceContract';

/** The Intake bot's key on the server (`BotMaintenanceGuard::BOT_INTAKE`). */
export const INTAKE_BOT = 'starlink-intake';

function expectState(raw: unknown): BotMaintenance {
    const state = normalizeBotMaintenance(raw);
    if (state === null) {
        // A success that does not say the bot's state is a contract break,
        // not a running bot.
        throw new Error('invalid_bot_maintenance_payload');
    }

    return state;
}

export async function getBotMaintenance(bot: string): Promise<BotMaintenance> {
    const { data } = await api.get(`/api/platform/admin/telegram/bots/${encodeURIComponent(bot)}/maintenance`);
    return expectState(data?.maintenance);
}

/** Fresh 2FA on the server; the caller maps `2fa_fresh_required` to the challenge. */
export async function setBotMaintenance(bot: string, enabled: boolean): Promise<BotMaintenance> {
    const { data } = await api.put(`/api/platform/admin/telegram/bots/${encodeURIComponent(bot)}/maintenance`, { enabled });
    return expectState(data?.maintenance);
}
