<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\ValueObjects\CompanyAlias;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;

/**
 * The one reader of company-controlled Starlink logins.
 *
 * The prefixes and the domain come from `starlink_intake.activation_workflow.email`
 * — the same configuration the activation workflow builds these logins from —
 * so the code that CREATES a login and the code that READS one cannot drift.
 * The data-entry `KunyaResolver` reads through here too.
 *
 * ## Evidence, not authority
 *
 * The extension sends the emails Starlink reported for the signed-in user,
 * exactly as it saw them. It never sends a LEVANT number. This class decides
 * which of those emails are company logins at all — anything outside the
 * configured domain, or not shaped `<prefix><digits>`, is simply not evidence
 * about an operational number — and what number the accepted ones name.
 */
final readonly class CompanyAliasResolver
{
    /** The local part starts with neither company prefix. Kept as the data-entry code. */
    public const ERR_UNKNOWN_PREFIX = 'kunya_unknown_prefix';

    /** A company prefix followed by something that is not a number. */
    public const ERR_MALFORMED = 'kunya_malformed';

    /**
     * Digits after the prefix. 31 so the `M`-family number still fits the
     * 32-character `account_number` column the whole estate shares.
     */
    private const DIGITS = '/^\d{1,31}$/';

    public function __construct(private Config $config) {}

    /**
     * A full email, or null when it is not a company-controlled login.
     *
     * Case-insensitive and whitespace-tolerant, and nothing looser: the domain
     * must be the configured one exactly, and the local part must be exactly a
     * prefix and digits. `ahmadsham271.old@…`, `x.ahmadsham271@…` and
     * `ahmadsham271@gmail.com` are all "not a company login".
     */
    public function fromEmail(?string $email): ?CompanyAlias
    {
        $normalized = strtolower(trim((string) $email));
        if (substr_count($normalized, '@') !== 1) {
            return null;
        }

        [$local, $domain] = explode('@', $normalized, 2);
        if ($domain === '' || $domain !== $this->domain()) {
            return null;
        }

        try {
            return $this->fromLocalPart($local);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A bare local part — `ahmadsyria1300` — as the legacy data-entry block
     * carries it.
     *
     * @throws InvalidArgumentException ERR_UNKNOWN_PREFIX | ERR_MALFORMED
     */
    public function fromLocalPart(string $raw): CompanyAlias
    {
        $normalized = strtolower(trim($raw));
        if ($normalized === '') {
            throw new InvalidArgumentException(self::ERR_MALFORMED);
        }

        foreach ($this->prefixes() as $prefix => $family) {
            if (! str_starts_with($normalized, $prefix)) {
                continue;
            }

            $digits = substr($normalized, strlen($prefix));
            // Digits only, and at least one. `ahmadsyria` alone names nothing,
            // and `ahmadsyria13a0` is not a number with a typo — it is a string
            // this resolver has no defined answer for.
            if (preg_match(self::DIGITS, $digits) !== 1) {
                throw new InvalidArgumentException(self::ERR_MALFORMED);
            }

            return new CompanyAlias($normalized, $family, $digits);
        }

        throw new InvalidArgumentException(self::ERR_UNKNOWN_PREFIX);
    }

    /**
     * Every email Starlink reported, reduced to one answer.
     *
     * Emails that are not company logins are ignored rather than counted
     * against anything. Among the accepted ones, one operational number is the
     * answer; none is `missing`; two different numbers — `ahmadsham271` beside
     * `ahmadsyria271`, which are `M271` and `271` — is `ambiguous`, and neither
     * is chosen.
     *
     * @param  list<string|null>  $emails
     */
    public function resolve(array $emails): CompanyAliasResolution
    {
        $accepted = [];
        foreach ($emails as $email) {
            $alias = $this->fromEmail($email);
            if ($alias !== null) {
                $accepted[$alias->accountNumber()] ??= $alias;
            }
        }

        return match (count($accepted)) {
            0 => CompanyAliasResolution::missing(),
            1 => CompanyAliasResolution::resolved(array_values($accepted)[0]),
            // `(string)`: PHP turns the key `271` into an integer, and 271 must
            // stay the string it is — the same identity as the account column.
            default => CompanyAliasResolution::ambiguous(array_map('strval', array_keys($accepted))),
        };
    }

    /**
     * Prefix => family, longest first so a prefix that happened to extend
     * another could never be shadowed by it.
     *
     * @return array<string,string>
     */
    private function prefixes(): array
    {
        $email = (array) $this->config->get('starlink_intake.activation_workflow.email', []);

        $prefixes = [];
        foreach ([
            'mini_prefix' => CompanyAlias::FAMILY_M,
            'standard_prefix' => CompanyAlias::FAMILY_NUMERIC,
        ] as $key => $family) {
            $prefix = strtolower(trim((string) ($email[$key] ?? '')));
            if ($prefix !== '') {
                $prefixes[$prefix] = $family;
            }
        }

        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $prefixes;
    }

    private function domain(): string
    {
        $email = (array) $this->config->get('starlink_intake.activation_workflow.email', []);

        return strtolower(trim((string) ($email['domain'] ?? '')));
    }
}
