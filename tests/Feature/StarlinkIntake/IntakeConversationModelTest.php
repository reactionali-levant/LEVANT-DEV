<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IntakeConversationModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_collected_is_cast_to_array_and_expiry_is_a_date(): void
    {
        $c = IntakeConversation::create([
            'telegram_id' => '999',
            'command'     => 'new_activation',
            'step'        => 'ask_identifier',
            'collected'   => ['foo' => 'bar'],
            'expires_at'  => now()->addMinutes(15),
        ]);

        $c->refresh();
        $this->assertSame(['foo' => 'bar'], $c->collected);
        $this->assertTrue($c->expires_at->isFuture());
    }
}
