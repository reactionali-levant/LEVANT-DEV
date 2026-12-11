<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MakeAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_new_admin_with_temp_password(): void
    {
        $exit = $this->artisan('platform:make-admin', ['email' => 'boss@example.test'])
            ->expectsOutputToContain('Admin created.')
            ->run();

        $this->assertSame(0, $exit);

        $u = User::where('email', 'boss@example.test')->first();
        $this->assertNotNull($u);
        $this->assertSame(User::ROLE_ADMIN, $u->role);
        $this->assertTrue($u->is_admin);
    }

    public function test_promotes_existing_user_without_changing_password(): void
    {
        $u = User::factory()->create([
            'email'    => 'oldpal@example.test',
            'password' => 'OriginalPass99',
            'role'     => User::ROLE_EMPLOYEE,
            'is_admin' => false,
        ]);

        $this->artisan('platform:make-admin', ['email' => 'oldpal@example.test'])
            ->expectsOutputToContain('User promoted to admin.')
            ->assertSuccessful();

        $u->refresh();
        $this->assertSame(User::ROLE_ADMIN, $u->role);
        $this->assertTrue($u->is_admin);
        $this->assertTrue(\Hash::check('OriginalPass99', $u->password));
    }

    public function test_invalid_email_fails(): void
    {
        $this->artisan('platform:make-admin', ['email' => 'not-an-email'])
            ->expectsOutputToContain('Invalid email.')
            ->assertFailed();
    }
}
