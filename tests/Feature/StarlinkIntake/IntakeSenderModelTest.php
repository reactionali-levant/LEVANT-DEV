<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IntakeSenderModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_and_query_active_sender(): void
    {
        IntakeSender::create([
            'telegram_id' => '12345',
            'label'       => 'Ops Partner',
            'is_active'   => true,
        ]);

        $found = IntakeSender::where('telegram_id', '12345')->where('is_active', true)->first();
        $this->assertNotNull($found);
        $this->assertSame('Ops Partner', $found->label);
        $this->assertTrue($found->is_active);
    }
}
