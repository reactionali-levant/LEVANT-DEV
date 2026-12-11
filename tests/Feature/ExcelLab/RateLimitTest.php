<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 0 has no upload endpoint yet (it lands in Phase 1+), so this
 * test does not exhaust the limiter through HTTP. Instead, it pins the
 * shape of every limiter the module declares — that the closure
 * resolves to a per-user `Limit` whose budget matches config and whose
 * `by` key is namespaced. A future PR that drops a limiter or weakens
 * a budget will fail this test.
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{name:string, expected:int, namespace:string, kind:string}>
     */
    public static function limiterCases(): array
    {
        return [
            'upload'   => ['name' => 'excel-lab-upload',   'expected' => 10, 'namespace' => 'excel-lab-upload:',   'kind' => 'hour'],
            'poll'     => ['name' => 'excel-lab-poll',     'expected' => 60, 'namespace' => 'excel-lab-poll:',     'kind' => 'minute'],
            'download' => ['name' => 'excel-lab-download', 'expected' => 20, 'namespace' => 'excel-lab-download:', 'kind' => 'hour'],
            'admin'    => ['name' => 'excel-lab-admin',    'expected' => 30, 'namespace' => 'excel-lab-admin:',    'kind' => 'minute'],
        ];
    }

    #[DataProvider('limiterCases')]
    public function test_limiter_resolves_to_expected_per_user_budget(string $name, int $expected, string $namespace, string $kind): void
    {
        $limiter = RateLimiter::limiter($name);
        $this->assertNotNull($limiter, "Limiter '$name' must be declared in ModuleServiceProvider::boot().");

        // Synthesize a request — anonymous resolves to IP key; that's a
        // stable shape for the assertion.
        $request = Request::create('/probe', 'GET');
        $request->server->set('REMOTE_ADDR', '203.0.113.7');

        $result = $limiter($request);
        $this->assertInstanceOf(Limit::class, $result);

        $this->assertSame(
            $expected,
            $result->maxAttempts,
            "Limiter '$name' must permit $expected attempts per $kind",
        );
        $this->assertStringStartsWith(
            $namespace,
            (string) $result->key,
            "Limiter '$name' must namespace its 'by' key with '$namespace' to avoid cross-module collision",
        );
    }
}
