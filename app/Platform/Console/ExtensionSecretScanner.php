<?php

declare(strict_types=1);

namespace App\Platform\Console;

/**
 * Refuses to ship a browser extension that carries a credential.
 *
 * `BuildExtensionReleaseCommand`'s deny-list is FILENAME-based — `.env`,
 * `.pem`, the substring `secret` in the path. A live Telegram bot token sat in
 * `levant-ops-report/content.js` and passed it without comment, because a
 * secret does not announce itself in its filename. Every employee who installed
 * that package had the credential in plaintext on disk, and anyone with a copy
 * could post to the operations group as the bot.
 *
 * ## Shapes, not keywords
 *
 * The patterns match STRUCTURE that only a credential has: a Telegram token's
 * `<digits>:AA<base64ish>`, a Sanctum token's `<id>|<40+ hex-ish>`, a literal
 * bearer value. Keyword matching on "token" or "key" would fire on
 * `chrome.storage.local.get(['levant_token'])` — which is the CORRECT pattern,
 * the one the mail helper uses — and a check that flags correct code is a check
 * somebody turns off. It has to be able to be a hard failure to be worth
 * anything.
 *
 * A pairing token fetched at runtime is fine and always was. What cannot exist
 * is a value baked into a folder fifty people unzipped.
 *
 * ## Findings never carry the value
 *
 * A build log is a place things get copied out of, and a scanner that prints
 * the secret it found has moved it somewhere new. Findings name the file and
 * the shape.
 */
final class ExtensionSecretScanner
{
    /**
     * @var array<string,non-empty-string>
     */
    private const PATTERNS = [
        // 8-10 digit bot id, a colon, then the 35-char secret half.
        'telegram bot token' => '/\b\d{8,10}:AA[A-Za-z0-9_-]{30,}/',

        // Sanctum personal access token: `<id>|<40 chars>`.
        'sanctum token' => '/\b\d+\|[A-Za-z0-9]{40,}\b/',

        // A bearer value written out rather than read from storage.
        'bearer literal' => '/Bearer\s+[A-Za-z0-9._-]{20,}/',

        // AWS access key id, in case an extension ever reaches an S3 bucket.
        'aws access key id' => '/\bAKIA[0-9A-Z]{16}\b/',

        // A PEM private key pasted into a source file rather than shipped as
        // a `.pem` the filename deny-list would already catch.
        'private key block' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    ];

    /**
     * @param  array<string,string>  $files  relative path => contents
     * @return list<array{file:string,kind:string}>
     */
    public static function scan(array $files): array
    {
        $findings = [];

        foreach ($files as $relative => $contents) {
            foreach (self::PATTERNS as $kind => $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $findings[] = ['file' => (string) $relative, 'kind' => $kind];
                }
            }
        }

        return $findings;
    }
}
