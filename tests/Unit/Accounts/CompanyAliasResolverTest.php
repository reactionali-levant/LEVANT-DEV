<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolution;
use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolver;
use App\Modules\Accounts\ValueObjects\CompanyAlias;
use Illuminate\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two number families, never one.
 *
 * `ahmadsyria271` is account 271 and `ahmadsham271` is account M271 — two
 * different LEVANT accounts that can exist side by side. Nothing here may turn
 * one into the other, pad a number, or read a device type from the prefix.
 */
final class CompanyAliasResolverTest extends TestCase
{
    private function resolver(): CompanyAliasResolver
    {
        return new CompanyAliasResolver(new Repository(['starlink_intake' => ['activation_workflow' => ['email' => [
            'standard_prefix' => 'ahmadsyria',
            'mini_prefix' => 'ahmadsham',
            'domain' => 'shamstar.site',
        ]]]]));
    }

    /** @return array<string,array{string,string,string}> */
    public static function companyLogins(): array
    {
        return [
            'syria -> the plain number' => ['ahmadsyria271@shamstar.site', '271', CompanyAlias::FAMILY_NUMERIC],
            'sham -> the M number' => ['ahmadsham271@shamstar.site', 'M271', CompanyAlias::FAMILY_M],
            'syria 1300' => ['ahmadsyria1300@shamstar.site', '1300', CompanyAlias::FAMILY_NUMERIC],
            'sham 1300' => ['ahmadsham1300@shamstar.site', 'M1300', CompanyAlias::FAMILY_M],
            'case is not identity' => ['AhmadSham271@ShamStar.Site', 'M271', CompanyAlias::FAMILY_M],
            'surrounding whitespace' => ["  ahmadsyria271@shamstar.site \t", '271', CompanyAlias::FAMILY_NUMERIC],
            'digits kept exactly, never trimmed' => ['ahmadsham0271@shamstar.site', 'M0271', CompanyAlias::FAMILY_M],
        ];
    }

    #[DataProvider('companyLogins')]
    public function test_a_company_login_names_its_number_in_its_own_family(string $email, string $number, string $family): void
    {
        $alias = $this->resolver()->fromEmail($email);

        self::assertNotNull($alias);
        self::assertSame($number, $alias->accountNumber());
        self::assertSame($family, $alias->family);
    }

    public function test_the_same_digits_in_the_two_families_are_two_accounts(): void
    {
        $syria = $this->resolver()->fromEmail('ahmadsyria271@shamstar.site');
        $sham = $this->resolver()->fromEmail('ahmadsham271@shamstar.site');

        self::assertSame('271', $syria?->accountNumber());
        self::assertSame('M271', $sham?->accountNumber());
        self::assertNotSame($syria?->accountNumber(), $sham?->accountNumber());
    }

    public function test_no_number_is_ever_padded(): void
    {
        self::assertSame('271', $this->resolver()->fromEmail('ahmadsyria271@shamstar.site')?->accountNumber());
        self::assertSame('M271', $this->resolver()->fromEmail('ahmadsham271@shamstar.site')?->accountNumber());
    }

    /** @return array<string,array{?string}> */
    public static function notCompanyLogins(): array
    {
        return [
            'another domain' => ['ahmadsham271@gmail.com'],
            'a subdomain of ours' => ['ahmadsham271@mail.shamstar.site'],
            'a billing mailbox' => ['bg-13@shamstar.site'],
            'a personal login' => ['abdulhadi@shamstar.site'],
            'no number' => ['ahmadsham@shamstar.site'],
            'letters in the number' => ['ahmadsham27a1@shamstar.site'],
            'a suffix' => ['ahmadsham271.old@shamstar.site'],
            'a prefix before the family' => ['x.ahmadsham271@shamstar.site'],
            'two at-signs' => ['ahmadsham271@@shamstar.site'],
            'the local part alone' => ['ahmadsham271'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    #[DataProvider('notCompanyLogins')]
    public function test_anything_else_is_not_evidence_about_a_number(?string $email): void
    {
        self::assertNull($this->resolver()->fromEmail($email));
    }

    public function test_repeated_logins_for_one_number_resolve(): void
    {
        $resolution = $this->resolver()->resolve(['ahmadsham271@shamstar.site', 'AHMADSHAM271@shamstar.site']);

        self::assertTrue($resolution->isResolved());
        self::assertSame('M271', $resolution->accountNumber());
        self::assertSame('ahmadsham271', $resolution->alias?->localPart);
    }

    public function test_unrelated_emails_beside_one_company_login_are_ignored(): void
    {
        $resolution = $this->resolver()->resolve(['someone@gmail.com', 'ahmadsyria271@shamstar.site', 'bg-13@shamstar.site']);

        self::assertSame('271', $resolution->accountNumber());
    }

    public function test_no_company_login_is_missing(): void
    {
        $resolution = $this->resolver()->resolve(['someone@gmail.com', 'bg-13@shamstar.site']);

        self::assertSame(CompanyAliasResolution::MISSING, $resolution->status);
        self::assertNull($resolution->accountNumber());
    }

    public function test_two_families_for_the_same_digits_is_ambiguous_and_chooses_neither(): void
    {
        $resolution = $this->resolver()->resolve(['ahmadsham271@shamstar.site', 'ahmadsyria271@shamstar.site']);

        self::assertSame(CompanyAliasResolution::AMBIGUOUS, $resolution->status);
        self::assertNull($resolution->accountNumber());
        self::assertSame(['271', 'M271'], $resolution->candidateNumbers);
    }

    public function test_two_different_numbers_is_ambiguous(): void
    {
        $resolution = $this->resolver()->resolve(['ahmadsyria271@shamstar.site', 'ahmadsyria1300@shamstar.site']);

        self::assertSame(CompanyAliasResolution::AMBIGUOUS, $resolution->status);
    }
}
