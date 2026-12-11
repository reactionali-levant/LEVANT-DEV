<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use InvalidArgumentException;

/**
 * Converts a short alias ("m600", "a600", "bg-25") into a fully-qualified
 * mailbox email using configurable patterns. Configuration lives in
 * config/starlink_helper.php so adding a new prefix never requires a code edit.
 */
class AccountAliasResolver
{
    /**
     * @param  array{
     *     default_domain: string,
     *     patterns: array<int, array{regex:string, template:string}>,
     *     default_template: string,
     * }  $config
     */
    public function __construct(private readonly array $config) {}

    /**
     * Resolve a sanitized alias to an email address.
     *
     * @throws InvalidArgumentException when input is empty or the resolved
     *         address is not a valid email.
     */
    public function resolve(string $input): string
    {
        $sanitized = $this->sanitize($input);

        if ($sanitized === '') {
            throw new InvalidArgumentException('Alias is empty after sanitization.');
        }

        foreach ($this->config['patterns'] ?? [] as $pattern) {
            if (preg_match($pattern['regex'], $sanitized, $matches) === 1) {
                return $this->validate($this->fill($pattern['template'], $matches));
            }
        }

        $template = $this->config['default_template'] ?? '{0}@{domain}';

        return $this->validate($this->fill($template, [$sanitized]));
    }

    /**
     * Returns true if the input already looks like a complete email address.
     * Always lower-cased — IMAP usernames are case-insensitive in practice
     * but storing/logging a single canonical form keeps audit logs consistent.
     */
    public function looksLikeEmail(string $input): bool
    {
        $candidate = strtolower(trim($input));

        return filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Normalize an already-valid email or resolve an alias.
     *
     * @throws InvalidArgumentException
     */
    public function resolveAny(string $input): string
    {
        return $this->looksLikeEmail($input)
            ? strtolower(trim($input))
            : $this->resolve($input);
    }

    /**
     * Strip whitespace, lowercase, and reject characters that have no place in
     * a mailbox local-part. We deliberately don't allow @ here — emails go
     * through looksLikeEmail() / resolveAny() instead.
     */
    private function sanitize(string $input): string
    {
        $input = strtolower(trim($input));
        $input = preg_replace('/[^a-z0-9._\-+]/', '', $input) ?? '';

        return $input;
    }

    /**
     * @param  array<int|string, string>  $matches
     */
    private function fill(string $template, array $matches): string
    {
        $result = str_replace('{domain}', (string) ($this->config['default_domain'] ?? ''), $template);

        foreach ($matches as $i => $value) {
            if (is_int($i)) {
                $result = str_replace('{' . $i . '}', $value, $result);
            }
        }

        return $result;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validate(string $email): string
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Resolved address is not a valid email.');
        }

        return $email;
    }
}
