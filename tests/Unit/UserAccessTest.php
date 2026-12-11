<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\TestCase;

class UserAccessTest extends TestCase
{
    public function test_admin_can_access_anything(): void
    {
        $u = new User();
        $u->is_admin = true;

        $this->assertTrue($u->canAccessAccount('anything@anywhere.test'));
    }

    public function test_user_with_empty_allowlist_is_denied(): void
    {
        $u = new User();
        $u->is_admin = false;
        $u->allowed_aliases = [];

        $this->assertFalse($u->canAccessAccount('foo@bar.test'));
    }

    public function test_user_with_null_allowlist_is_denied(): void
    {
        $u = new User();
        $u->is_admin = false;
        $u->allowed_aliases = null;

        $this->assertFalse($u->canAccessAccount('foo@bar.test'));
    }

    public function test_pattern_substring_match_allows(): void
    {
        $u = new User();
        $u->is_admin = false;
        $u->allowed_aliases = ['foo600', 'team-a'];

        $this->assertTrue($u->canAccessAccount('foo600@example.test'));
        $this->assertTrue($u->canAccessAccount('alice@team-a.example.test'));
        $this->assertFalse($u->canAccessAccount('bar600@example.test'));
    }

    public function test_match_is_case_insensitive(): void
    {
        $u = new User();
        $u->is_admin = false;
        $u->allowed_aliases = ['FOO600'];

        $this->assertTrue($u->canAccessAccount('Foo600@EXAMPLE.TEST'));
    }
}
