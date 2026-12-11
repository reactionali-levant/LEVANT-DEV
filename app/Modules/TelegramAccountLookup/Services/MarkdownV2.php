<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

/**
 * MarkdownV2 escaping.
 *
 * The bot sends MarkdownV2 rather than plain text for one reason: `code` spans
 * render as tap-to-copy in Telegram clients, and copying an account number out
 * of the reply is most of what employees do with it. Levant Link's bot relied on
 * the same thing.
 *
 * That makes escaping mandatory, not optional. Every account field is
 * operator-entered text, so an unescaped `_` in an account name silently breaks
 * the message — Telegram rejects the whole send with a parse error — and a
 * crafted value could restyle the reply. Nothing is interpolated into a message
 * without passing through here.
 */
final class MarkdownV2
{
    /**
     * Characters Telegram requires escaping in ordinary MarkdownV2 text.
     *
     * @var list<string>
     */
    private const SPECIAL = [
        '_', '*', '[', ']', '(', ')', '~', '`', '>', '#',
        '+', '-', '=', '|', '{', '}', '.', '!', '\\',
    ];

    public static function text(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // Backslash first, or the escapes we add would themselves be escaped.
        $escaped = str_replace('\\', '\\\\', $value);
        foreach (self::SPECIAL as $char) {
            if ($char === '\\') {
                continue;
            }
            $escaped = str_replace($char, '\\'.$char, $escaped);
        }

        return $escaped;
    }

    /**
     * A tap-to-copy inline code span.
     *
     * Inside a code entity Telegram only treats a backtick and a backslash as
     * special, so escaping everything would show the backslashes to the user.
     */
    public static function code(?string $value): string
    {
        if ($value === null || $value === '') {
            return '`—`';
        }

        return '`'.str_replace(['\\', '`'], ['\\\\', '\\`'], $value).'`';
    }

    /** Bold, with its content escaped as ordinary text. */
    public static function bold(?string $value): string
    {
        return '*'.self::text($value).'*';
    }
}
