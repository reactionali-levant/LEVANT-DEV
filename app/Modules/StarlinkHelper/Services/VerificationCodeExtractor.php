<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

/**
 * Pure logic for deciding whether an email looks like a Starlink verification
 * email and pulling the 6-digit code out of its body. Stateless and easy to
 * unit-test without IMAP.
 */
class VerificationCodeExtractor
{
    /**
     * @param  array{
     *     sender_keywords: array<int, string>,
     *     subject_keywords: array<int, string>,
     *     code_pattern: string,
     * }  $config
     */
    public function __construct(private readonly array $config) {}

    public function isVerificationEmail(string $from, string $subject): bool
    {
        foreach ($this->config['sender_keywords'] ?? [] as $kw) {
            if ($kw !== '' && mb_stripos($from, (string) $kw) !== false) {
                return true;
            }
        }

        foreach ($this->config['subject_keywords'] ?? [] as $kw) {
            if ($kw !== '' && mb_stripos($subject, (string) $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the 6-digit code if the email body contains one, otherwise null.
     */
    public function extract(string $body): ?string
    {
        $clean = strip_tags($body);
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';

        if (preg_match($this->config['code_pattern'] ?? '/\b(\d{6})\b/', $clean, $m) === 1) {
            return $m[1];
        }

        return null;
    }
}
