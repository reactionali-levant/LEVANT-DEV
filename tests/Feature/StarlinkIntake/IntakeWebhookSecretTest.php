<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Http\Middleware\IntakeWebhookSecret;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class IntakeWebhookSecretTest extends TestCase
{
    private function pass(Request $r): Response
    {
        return (new IntakeWebhookSecret())->handle($r, fn () => response()->json(['ok' => true]));
    }

    public function test_rejects_when_secret_unconfigured(): void
    {
        config()->set('starlink_intake.webhook_secret', '');
        $resp = $this->pass(Request::create('/x', 'POST'));
        $this->assertSame(503, $resp->getStatusCode());
    }

    public function test_rejects_on_token_mismatch(): void
    {
        config()->set('starlink_intake.webhook_secret', 'expected');
        $req = Request::create('/x', 'POST', server: ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'wrong']);
        $this->assertSame(403, $this->pass($req)->getStatusCode());
    }

    public function test_passes_on_match(): void
    {
        config()->set('starlink_intake.webhook_secret', 'expected');
        $req = Request::create('/x', 'POST', server: ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'expected']);
        $this->assertSame(200, $this->pass($req)->getStatusCode());
    }
}
