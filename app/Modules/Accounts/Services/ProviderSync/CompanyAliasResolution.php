<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\ValueObjects\CompanyAlias;

/** The single operational number the signed-in Starlink user's logins name — or why there is none. */
final readonly class CompanyAliasResolution
{
    public const RESOLVED = 'resolved';

    public const MISSING = 'missing';

    public const AMBIGUOUS = 'ambiguous';

    /**
     * @param  list<string>  $candidateNumbers  the distinct numbers an ambiguous set named
     */
    private function __construct(
        public string $status,
        public ?CompanyAlias $alias,
        public array $candidateNumbers,
    ) {}

    public static function resolved(CompanyAlias $alias): self
    {
        return new self(self::RESOLVED, $alias, [$alias->accountNumber()]);
    }

    public static function missing(): self
    {
        return new self(self::MISSING, null, []);
    }

    /** @param list<string> $numbers */
    public static function ambiguous(array $numbers): self
    {
        sort($numbers, SORT_STRING);

        return new self(self::AMBIGUOUS, null, $numbers);
    }

    public function isResolved(): bool
    {
        return $this->status === self::RESOLVED;
    }

    public function accountNumber(): ?string
    {
        return $this->alias?->accountNumber();
    }
}
