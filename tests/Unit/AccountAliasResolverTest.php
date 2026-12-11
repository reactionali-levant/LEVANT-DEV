<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\StarlinkHelper\Services\AccountAliasResolver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The resolver itself is generic; these tests use placeholder patterns that
 * have no relationship to the real production alias scheme. The real
 * patterns are configured per-environment via ACCOUNT_ALIAS_PATTERNS.
 */
class AccountAliasResolverTest extends TestCase
{
    private function resolver(): AccountAliasResolver
    {
        return new AccountAliasResolver([
            'default_domain'   => 'example.test',
            'patterns'         => [
                ['regex' => '/^m(\d+)$/', 'template' => 'foo{1}@{domain}'],
                ['regex' => '/^a(\d+)$/', 'template' => 'bar{1}@{domain}'],
            ],
            'default_template' => '{0}@{domain}',
        ]);
    }

    public function test_first_prefix_resolves_using_its_template(): void
    {
        $this->assertSame('foo600@example.test', $this->resolver()->resolve('m600'));
    }

    public function test_second_prefix_resolves_using_its_template(): void
    {
        $this->assertSame('bar600@example.test', $this->resolver()->resolve('a600'));
    }

    public function test_custom_username_falls_back_to_default_template(): void
    {
        $this->assertSame('bg-25@example.test', $this->resolver()->resolve('bg-25'));
    }

    public function test_input_is_lowercased_and_trimmed(): void
    {
        $this->assertSame('foo600@example.test', $this->resolver()->resolve('  M600  '));
    }

    public function test_strips_disallowed_characters(): void
    {
        // Spaces, slashes, quotes, etc. must not survive.
        $this->assertSame('bg25@example.test', $this->resolver()->resolve("bg 2'5\"\n"));
    }

    public function test_empty_input_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve('   ');
    }

    public function test_resolve_any_passes_through_existing_email(): void
    {
        $this->assertSame('foo@bar.test', $this->resolver()->resolveAny('FOO@bar.test'));
    }

    public function test_resolve_any_resolves_short_alias(): void
    {
        $this->assertSame('foo42@example.test', $this->resolver()->resolveAny('m42'));
    }
}
