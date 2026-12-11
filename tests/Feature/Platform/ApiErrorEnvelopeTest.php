<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Support\ErrorMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * FE-04: the framework's own refusals on the API carry `{code, message}` like
 * every controller's, in Arabic — never Laravel's English defaults, and never
 * a model class name.
 *
 * The routes below exist only inside this test, to raise each kind of failure
 * exactly as the framework does; the unauthenticated case uses a real route.
 */
final class ApiErrorEnvelopeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What a 5xx cannot know. Each is a claim about the outcome — nothing was
     * saved, nothing changed, it failed — or a bare instruction to repeat it.
     */
    private const DEFINITIVE_OUTCOMES = [
        'لم يُحفظ', 'لم تُحفظ', 'لم يتم حفظ', 'لم يتغير شيء', 'لم يتغيّر شيء',
        'فشلت العملية', 'لم تتم العملية', 'حاول مرة أخرى', 'حاول مجدداً',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->prefix('api/__envelope')->group(function (): void {
            Route::post('validate', static function (Request $request): array {
                $request->validate(['type' => ['required', 'in:a,b'], 'name' => ['required', 'string']]);

                return ['ok' => true];
            });
            // A rule with no Arabic wording falls back to English.
            Route::post('validate-untranslated', static function (Request $request): array {
                $request->validate(['mac' => ['required', 'mac_address']]);

                return ['ok' => true];
            });
            Route::get('user/{user}', static fn (User $user): array => ['id' => $user->id]);
            Route::get('throttled', static fn (): array => ['ok' => true])->middleware('throttle:1,1');
            Route::get('expired-page', static function (): never {
                throw new HttpException(419, 'CSRF token mismatch.');
            });
            Route::get('broken', static function (): never {
                throw new RuntimeException('SQLSTATE[42S02]: table secret_internal_table not found');
            });
        });
    }

    public function test_an_unauthenticated_call_is_told_in_arabic_with_its_code(): void
    {
        $response = $this->getJson('/api/platform/workspace')->assertUnauthorized();

        $response->assertJsonPath('code', 'unauthenticated');
        $this->assertArabicSentence((string) $response->json('message'));
    }

    public function test_a_validation_refusal_keeps_its_errors_and_words_them_in_arabic(): void
    {
        $response = $this->postJson('/api/__envelope/validate', ['type' => 'zzz'])->assertStatus(422);

        $response->assertJsonPath('code', 'validation_error');
        $response->assertJsonValidationErrors(['type', 'name']);
        $this->assertArabicSentence((string) $response->json('message'));
        $this->assertSame('القيمة المختارة غير صالحة.', $response->json('errors.type.0'));
        $this->assertSame('هذا الحقل مطلوب.', $response->json('errors.name.0'));
    }

    /** A rule nobody worded in Arabic still never puts its English on top. */
    public function test_an_english_field_message_is_not_the_headline(): void
    {
        $response = $this->postJson('/api/__envelope/validate-untranslated', ['mac' => 'zz'])->assertStatus(422);

        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $response->json('errors.mac.0'), 'the fixture rule is translated now; pick another');
        $this->assertArabicSentence((string) $response->json('message'));
    }

    public function test_a_missing_record_names_no_model(): void
    {
        $response = $this->getJson('/api/__envelope/user/999999')->assertNotFound();

        $response->assertJsonPath('code', 'not_found');
        $this->assertStringNotContainsString('App\\Models', (string) $response->getContent());
        $this->assertStringNotContainsString('No query results', (string) $response->getContent());
    }

    public function test_an_unknown_api_route_is_not_found_in_arabic(): void
    {
        $response = $this->getJson('/api/__envelope/nothing-here')->assertNotFound();

        $response->assertJsonPath('code', 'not_found');
        $this->assertArabicSentence((string) $response->json('message'));
    }

    public function test_a_throttle_keeps_its_retry_after(): void
    {
        $this->getJson('/api/__envelope/throttled')->assertOk();
        $response = $this->getJson('/api/__envelope/throttled')->assertStatus(429);

        $response->assertJsonPath('code', 'rate_limited');
        $this->assertNotNull($response->headers->get('Retry-After'));
        $this->assertArabicSentence((string) $response->json('message'));
    }

    public function test_an_expired_page_says_so(): void
    {
        $this->getJson('/api/__envelope/expired-page')->assertStatus(419)->assertJsonPath('code', 'csrf_token_mismatch');
    }

    public function test_an_unexpected_failure_says_nothing_of_its_cause_outside_debug(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/__envelope/broken')->assertStatus(500);

        $response->assertJsonPath('code', 'internal_error');
        $this->assertArabicSentence((string) $response->json('message'));
        $this->assertStringNotContainsString('secret_internal_table', (string) $response->getContent());
    }

    /**
     * A server fault does not know what it interrupted.
     *
     * The exception may follow a commit, or a provider call that already went
     * out, and this platform verifies an uncertain write rather than repeating
     * it. So the sentence beside a 5xx — the envelope's, and the one the
     * controllers send through `ErrorMessage` — never says nothing was saved
     * and never says simply to try again. It used to say «لم تُحفظ العملية.
     * حاول مرة أخرى». It now says to check the state first.
     */
    public function test_a_server_fault_never_claims_nothing_was_saved(): void
    {
        config(['app.debug' => false]);

        $messages = [
            'the envelope' => (string) $this->getJson('/api/__envelope/broken')->assertStatus(500)->json('message'),
        ];
        foreach ([500, 502, 503] as $status) {
            $messages["ErrorMessage {$status}"] = ErrorMessage::forStatus($status);
        }

        foreach ($messages as $where => $message) {
            $this->assertArabicSentence($message);
            foreach (self::DEFINITIVE_OUTCOMES as $claim) {
                $this->assertStringNotContainsString($claim, $message, "{$where} claims «{$claim}»: {$message}");
            }
            $this->assertStringContainsString(
                'قبل إعادة المحاولة',
                $message,
                "{$where} does not say to check before retrying: {$message}",
            );
        }
    }

    /** Locally the exception is the point: debug is left to Laravel. */
    public function test_in_debug_an_unexpected_failure_is_left_to_laravel(): void
    {
        config(['app.debug' => true]);

        $response = $this->getJson('/api/__envelope/broken')->assertStatus(500);

        $this->assertNotSame('internal_error', $response->json('code'));
    }

    /** A controller's own refusal is its own: the envelope never rewrites it. */
    public function test_a_controllers_own_code_is_untouched(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_EMPLOYEE]));

        $response = $this->getJson('/api/platform/admin/users')->assertStatus(403);

        $code = $response->json('code');
        $this->assertIsString($code, 'the refusal lost its own code');
        $this->assertNotSame('forbidden', $code, 'the envelope rewrote a controller\'s own refusal');
    }

    private function assertArabicSentence(string $message): void
    {
        $this->assertNotSame('', $message);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message, "not Arabic: {$message}");
    }
}
