<?php

declare(strict_types=1);

namespace App\Platform\SystemLogs;

/**
 * Which part of LEVANT a log record came from.
 *
 * ## Built from the prefixes this application actually writes
 *
 * Every `Log::` call in `app/` was enumerated to produce this list, and the
 * result is not the set of modules the product has. There is no `billing.*`,
 * `operations.*`, `activation.*` or `excel_sync.*` log channel:
 *
 *  - activation logs under `intake.activation.*` and `intake.completion.*`,
 *    because activation is driven by the intake bot;
 *  - the only operations logging is `starlink.ops_report.*`;
 *  - Excel Sync records refusals in `audit_events`, not in the log file, so
 *    the Excel page is the place to investigate those and this one is not.
 *
 * Inventing the missing groups would produce filters that are always empty,
 * which is worse than not offering them: an operator who selects «الفوترة» and
 * sees nothing concludes the page is broken rather than that the filter has no
 * source.
 *
 * ## Presentation only
 *
 * Classification never changes a record. It is a label computed on read, so a
 * prefix added tomorrow lands in `system` and is still fully visible, searchable
 * and readable — the page degrades to "unclassified", never to "hidden".
 */
final class LogModuleClassifier
{
    public const INTAKE = 'intake';

    public const LOOKUP = 'lookup';

    public const STARLINK = 'starlink';

    public const ACCOUNTS = 'accounts';

    public const EXCEL_LAB = 'excel_lab';

    public const SYSTEM = 'system';

    /**
     * Longest prefix wins, so `intake.telegram.` could later be split out from
     * `intake.` without reordering anything.
     *
     * @var array<string,string>
     */
    private const PREFIXES = [
        'intake.' => self::INTAKE,
        'telegram_lookup.' => self::LOOKUP,
        'starlink.' => self::STARLINK,
        'telegram.' => self::STARLINK,
        'classification.' => self::ACCOUNTS,
        'accounts.' => self::ACCOUNTS,
        'excel-lab.' => self::EXCEL_LAB,
        'excel_lab.' => self::EXCEL_LAB,
        'platform.' => self::SYSTEM,
        'audit.' => self::SYSTEM,
        'api.' => self::SYSTEM,
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return [self::INTAKE, self::LOOKUP, self::STARLINK, self::ACCOUNTS, self::EXCEL_LAB, self::SYSTEM];
    }

    public static function isKnown(string $module): bool
    {
        return in_array($module, self::all(), true);
    }

    /**
     * An unhandled exception has no dotted prefix at all — it arrives as
     * `Call to a member function …` — and lands in `system`, which is where an
     * operator would look for it.
     */
    public function classify(string $message): string
    {
        $token = mb_strtolower(trim(strtok(trim($message), ' ') ?: ''));

        $best = self::SYSTEM;
        $bestLength = 0;
        foreach (self::PREFIXES as $prefix => $module) {
            if (str_starts_with($token, $prefix) && strlen($prefix) > $bestLength) {
                $best = $module;
                $bestLength = strlen($prefix);
            }
        }

        return $best;
    }
}
