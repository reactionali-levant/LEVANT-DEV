<?php

declare(strict_types=1);

namespace App\Platform\Telegram;

use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;

/**
 * The server's own maintenance switch for a bot: the per-bot and global
 * environment variables, read through config. The emergency authority — the
 * administrator's runtime switch (`BotRuntimeMaintenance`) can add maintenance
 * on top of it, never lift it.
 *
 * Its own class so both `BotMaintenanceGuard` (which combines the two) and
 * `BotRuntimeMaintenance` (which audits the state a change leaves) read the one
 * rule, without either depending on the other.
 */
final readonly class ServerBotMaintenance
{
    /** Per-bot config key holding the RAW, unparsed environment value. */
    private const BOT_CONFIG_KEYS = [
        BotMaintenanceGuard::BOT_INTAKE => 'starlink_intake.maintenance.enabled',
        BotMaintenanceGuard::BOT_LOOKUP => 'telegram_account_lookup.maintenance.enabled',
    ];

    private const GLOBAL_CONFIG_KEY = 'platform.telegram.maintenance.enabled';

    /** @var list<string> */
    private const TRUE_VALUES = ['true', '1', 'yes', 'on'];

    /** @var list<string> */
    private const FALSE_VALUES = ['false', '0', 'no', 'off'];

    public function __construct(private Config $config) {}

    /**
     * Do the server's own variables put this bot in maintenance?
     *
     * Resolution order, and the reason it reads the raw value rather than a
     * pre-cast boolean: an explicitly-set-but-empty per-bot variable has to be
     * distinguishable from an unset one. `env()` returns `''` for `FOO=` and
     * `null` for a variable that is not there at all, and only the raw value
     * carries that difference through `config:cache`.
     *
     *   1. per-bot variable present  -> use its parsed value (empty means off)
     *   2. otherwise                 -> use the parsed global value
     *   3. neither present           -> off
     */
    public function isEnforced(string $bot): bool
    {
        $perBot = $this->parse($this->config->get($this->keyFor($bot)));
        if ($perBot !== null) {
            return $perBot;
        }

        return $this->parse($this->config->get(self::GLOBAL_CONFIG_KEY)) ?? false;
    }

    /** Which server variable decides it: `bot`, `global`, or `default` (neither is set). */
    public function source(string $bot): string
    {
        if ($this->parse($this->config->get($this->keyFor($bot))) !== null) {
            return 'bot';
        }

        return $this->parse($this->config->get(self::GLOBAL_CONFIG_KEY)) !== null ? 'global' : 'default';
    }

    private function keyFor(string $bot): string
    {
        $key = self::BOT_CONFIG_KEYS[$bot] ?? null;
        if ($key === null) {
            throw new InvalidArgumentException('unknown_bot');
        }

        return $key;
    }

    /**
     * Parses one configured value.
     *
     * Returns null for "not present", so the caller can fall through to the
     * next level. Everything else resolves to a definite boolean — there is no
     * PHP truthiness here, because `"false"` and `"off"` are both truthy
     * strings and either one would switch maintenance on by accident.
     *
     * An unrecognised value resolves to false rather than true: a typo in an
     * environment variable must not take both bots off the air.
     */
    private function parse(mixed $raw): ?bool
    {
        if ($raw === null) {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw)) {
            return $raw === 1;
        }
        if (! is_string($raw)) {
            return false;
        }

        $value = mb_strtolower(trim($raw));
        if (in_array($value, self::TRUE_VALUES, true)) {
            return true;
        }
        if (in_array($value, self::FALSE_VALUES, true) || $value === '') {
            return false;
        }

        return false;
    }
}
