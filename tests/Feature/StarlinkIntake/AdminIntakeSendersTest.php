<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The second Sender administration is retired (2026-10-16).
 *
 * `/admin/intake/senders` wrote Senders by a typed chat id, with no Platform
 * User behind them and a classification dropdown that sent a party id, beside
 * «المرسلون» (`/senders`), which manages the person, their branches and their
 * chat together. Two writable flows for one record drift apart, so the old
 * endpoints are gone and the SPA's old URL redirects to «المرسلون».
 *
 * These were its tests: list, create, toggle, delete, a duplicate chat and the
 * audit row. They now pin that none of it answers any more — for an
 * administrator too — and that the canonical endpoint does.
 */
final class AdminIntakeSendersTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFreshAdmin;

    public function test_the_retired_endpoints_answer_nobody(): void
    {
        $this->freshAdmin();
        $sender = IntakeSender::create(['telegram_id' => '12345', 'label' => 'A', 'is_active' => true]);

        $this->getJson('/api/platform/admin/intake/senders')->assertNotFound();
        $this->postJson('/api/platform/admin/intake/senders', ['telegram_id' => '999', 'label' => 'X'])->assertNotFound();
        $this->patchJson("/api/platform/admin/intake/senders/{$sender->id}", ['is_active' => false])->assertNotFound();
        $this->deleteJson("/api/platform/admin/intake/senders/{$sender->id}")->assertNotFound();

        $this->assertSame(1, IntakeSender::count());
        $this->assertTrue((bool) $sender->fresh()->is_active);
        $this->assertDatabaseMissing('audit_events', ['action' => 'intake.sender.added']);

        // The control: the one Sender administration answers the same session.
        $this->getJson('/api/platform/intake/senders')->assertOk();
    }
}
