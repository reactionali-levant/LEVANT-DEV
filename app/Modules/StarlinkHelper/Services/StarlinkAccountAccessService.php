<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Platform\Audit\AuditLogger;
use InvalidArgumentException;

/**
 * Owns the account-level allow-list for non-admin users.
 *
 * Three pattern shapes accepted (in priority order during normalisation):
 *
 *   1. Exact email:                 ahmadsham600@example.test
 *
 *   2. Local-prefix wildcard:       ahmadsham*@example.test
 *      (a single trailing `*` in the local-part — anchored on the left,
 *       prefix at least 2 characters)
 *   3. Domain-wide:                 @example.test
 *      (no local-part at all — every mailbox under that domain. The
 *       UI labels these explicitly, the audit row records type=domain,
 *
 *       and `*@domain.tld` is REFUSED — admins must use the explicit
 *       leading-`@` form so domain-wide grants can never sneak in via
 *       a typo or copy-paste of an old wildcard.)
 *
 * Anything else is refused.
 */
class StarlinkAccountAccessService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Pattern type discriminators surfaced to controllers / UI / audit. */
    public const TYPE_EXACT = 'exact';

    public const TYPE_WILDCARD = 'wildcard';

    public const TYPE_DOMAIN = 'domain';

    /**
     * Validate + normalise a pattern for storage.
     *
     * Returns [normalised, lowercased, type].
     *
     * @return array{0: string, 1: string, 2: 'exact'|'wildcard'|'domain'}
     *
     * @throws InvalidArgumentException
     */
    public function normalisePattern(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || mb_strlen($raw) > 200) {
            throw new InvalidArgumentException('Pattern is empty or too long.');
        }

        // 1. Domain-wide grant: `@example.test` — leading `@`, no local-part.
        //    No `*` allowed; admins type the explicit form.
        if ($raw[0] === '@') {
            $domain = substr($raw, 1);
            if (! self::isAcceptableDomain($domain)) {
                throw new InvalidArgumentException('Domain-wide pattern must be `@domain.tld` with a valid domain.');
            }
            $lc = '@'.mb_strtolower($domain);

            return [$lc, $lc, self::TYPE_DOMAIN];
        }

        // 2. Local-part-prefix wildcard: `foo*@example.test`.
        //    The `*` must appear exactly once, at the END of the local-part.
        //    Prefix must be at least 2 characters.
        if (preg_match('/^([A-Za-z0-9._\-+]+)\*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})$/', $raw, $m)) {
            $prefix = $m[1];
            $domain = $m[2];
            if (mb_strlen($prefix) < 2) {
                throw new InvalidArgumentException('Wildcard prefix must be at least 2 characters.');
            }
            if (! self::isAcceptableDomain($domain)) {
                throw new InvalidArgumentException('Domain in wildcard pattern is invalid.');
            }
            $lc = mb_strtolower($prefix.'*@'.$domain);

            return [$prefix.'*@'.$domain, $lc, self::TYPE_WILDCARD];
        }

        // No wildcard match — any `*` here means the input was a malformed
        // wildcard attempt (`fo*o@x.test`, `fo**@x.test`, `*@x.test`) which
        // we explicitly refuse rather than smuggle through filter_var.
        // `*@domain` is intentionally rejected: admins must use the
        // explicit `@domain` form for domain-wide access.
        if (str_contains($raw, '*')) {
            throw new InvalidArgumentException('Use `@domain.tld` for domain-wide access; `*@domain` is not accepted.');
        }

        // 3. Exact email — must validate as RFC 5322-ish.
        if (filter_var($raw, FILTER_VALIDATE_EMAIL) !== false) {
            $lc = mb_strtolower($raw);

            return [$raw, $lc, self::TYPE_EXACT];
        }

        throw new InvalidArgumentException('Pattern must be `email`, `prefix*@domain`, or `@domain.tld`.');
    }

    private static function isAcceptableDomain(string $domain): bool
    {
        $domain = trim($domain);
        if ($domain === '' || mb_strlen($domain) > 190) {
            return false;
        }

        // Must contain a dot, only DNS-legal characters, no leading/trailing
        // dots or hyphens, TLD at least 2 letters.
        return (bool) preg_match(
            '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i',
            $domain,
        );
    }

    /**
     * Does ANY of the user's grants match the given mailbox?
     *
     * Caller (User::canAccessAccount) handles admin bypass.
     */
    public function userCanAccess(User $user, string $email): bool
    {
        $needle = mb_strtolower(trim($email));
        if ($needle === '') {
            return false;
        }

        $rows = UserStarlinkAccount::where('user_id', $user->getKey())->get();
        foreach ($rows as $row) {
            if ($this->patternMatches($row->pattern_lc, $needle, $row->is_wildcard)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An EXACT, administrator-issued grant for one provider login. Nothing else.
     *
     * Deliberately not `userCanAccess()` and deliberately not
     * `User::canAccessAccount()`, both of which are correct for their own job
     * and wrong for this one. This exists for the Provider Billing admin-login
     * path, where the answer decides whose money is recorded, so every loose
     * match the code and reset-link flows legitimately rely on is excluded:
     *
     *  - **domain rows** (`@shamstar.site`). The billing mailboxes are composed
     *    as `bg-13@<ACCOUNTS_BILLING_EMAIL_DOMAIN>`, and that domain is the
     *    supplier's own — so one domain grant matches every billing mailbox the
     *    estate can produce and would dissolve `provider_billing_capturers`
     *    into a wildcard.
     *
     *  - **prefix wildcards** (`bg-1*@…`), which are a lexical accident over
     *    digits rather than a billing family.
     *  - **the legacy `allowed_aliases` substring list**, where a stored `sham`
     *    matches `shamstar.site@…`. Fine for fetching a code; not an identity.
     *  - **the `isAdmin()` bypass**, which is a convenience for the OTP flow and
     *    must not silently become a financial authority.
     *
     * None of that is changed for those flows — this is a second, narrower
     * question asked of the same table.
     */
    public function userHasExactGrant(User $user, string $email): bool
    {
        $needle = mb_strtolower(trim($email));
        if ($needle === '') {
            return false;
        }

        return UserStarlinkAccount::query()
            ->where('user_id', $user->getKey())
            ->where('pattern_lc', $needle)
            // The stored discriminator, so a row an administrator created as a
            // wildcard cannot be read as exact by a later matcher change.
            ->where('is_wildcard', false)
            ->exists();
    }

    public function grant(User $actor, User $target, string $rawPattern, ?string $ip = null): UserStarlinkAccount
    {
        [$pattern, $lc, $type] = $this->normalisePattern($rawPattern);
        // Storage flag: any non-exact row carries is_wildcard=true so the
        // matcher's branch can stay simple. The `type` discriminator is
        // recovered at read-time from the pattern shape.
        $isWildcard = $type !== self::TYPE_EXACT;

        $existing = UserStarlinkAccount::where('user_id', $target->getKey())
            ->where('pattern_lc', $lc)
            ->first();
        if ($existing) {
            return $existing;   // idempotent — same pattern is already granted
        }

        $row = UserStarlinkAccount::create([
            'user_id' => $target->getKey(),
            'pattern' => $pattern,
            'pattern_lc' => $lc,
            'is_wildcard' => $isWildcard,
            'granted_by_user_id' => $actor->getKey(),
            'granted_ip' => $ip,
        ]);

        $this->audit->success('starlink', 'starlink.account_access.granted', $actor, [
            'target_user_id' => $target->getKey(),
            'target_email' => $target->email,
            'pattern' => $pattern,
            'type' => $type,
            'is_wildcard' => $isWildcard,
        ]);

        return $row;
    }

    public function revoke(User $actor, User $target, int $accessId): bool
    {
        $row = UserStarlinkAccount::where('id', $accessId)
            ->where('user_id', $target->getKey())
            ->first();
        if (! $row) {
            return false;
        }

        $pattern = $row->pattern;
        $row->delete();

        $this->audit->success('starlink', 'starlink.account_access.revoked', $actor, [
            'target_user_id' => $target->getKey(),
            'target_email' => $target->email,
            'pattern' => $pattern,
        ]);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(User $user): array
    {
        return UserStarlinkAccount::where('user_id', $user->getKey())
            ->orderBy('pattern_lc')
            ->get()
            ->map(fn (UserStarlinkAccount $r) => [
                'id' => $r->id,
                'pattern' => $r->pattern,
                'type' => self::classify($r->pattern_lc),
                'is_wildcard' => $r->is_wildcard,
                'created_at' => $r->created_at?->toIso8601String(),
                'granted_by_user_id' => $r->granted_by_user_id,
            ])
            ->all();
    }

    /**
     * Internal: matches `$needle` against the stored lower-cased pattern.
     *
     *   exact:    pattern == needle
     *   wildcard: needle ends with `@domain` AND its local-part starts
     *             with `prefix`
     *   domain:   needle ends with `@domain` (any local-part)
     */
    private function patternMatches(string $patternLc, string $needleLc, bool $isWildcard): bool
    {
        if (! $isWildcard) {
            return $patternLc === $needleLc;
        }

        // Domain-wide row stored as `@domain`.
        if ($patternLc !== '' && $patternLc[0] === '@') {
            return str_ends_with($needleLc, $patternLc);
        }

        // Local-prefix wildcard: `prefix*@domain`.
        $star = strpos($patternLc, '*@');
        if ($star === false) {
            return false;
        }
        $prefix = substr($patternLc, 0, $star);
        $domain = substr($patternLc, $star + 1); // includes leading '@'

        if (! str_ends_with($needleLc, $domain)) {
            return false;
        }
        $needleLocal = substr($needleLc, 0, -strlen($domain));

        return str_starts_with($needleLocal, $prefix);
    }

    /**
     * Public helper used by the controller / UI to label a row without
     * round-tripping through normalisePattern. Stable on the stored
     *
     * `pattern_lc` shape: leading-`@` → domain, trailing `*@` → wildcard,
     * else exact.
     */
    public static function classify(string $patternLc): string
    {
        if ($patternLc !== '' && $patternLc[0] === '@') {
            return self::TYPE_DOMAIN;
        }
        if (str_contains($patternLc, '*@')) {
            return self::TYPE_WILDCARD;
        }

        return self::TYPE_EXACT;
    }
}
