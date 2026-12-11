<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One Distribution Place name, and whether this application treats it specially.
 *
 * ## The report
 *
 * Rows carrying the sub-entity `بتعليمات المركزية` answer 403; the same account
 * with any other sub-entity syncs. That is a content-dependent refusal, and
 * content-dependent refusals are the shape a request-body firewall makes — this
 * application has no phrase-sensitive path at all, and the previous
 * investigation established that the sync route's ONLY 403 is the token
 * ability, which cannot vary by row.
 *
 * So this file exists to eliminate the application by measurement rather than
 * by argument. It sends the exact phrase through the real HTTP stack and
 * asserts that the answer is byte-for-byte the same class of answer an
 * unremarkable Arabic name gets.
 *
 * If these tests ever fail, the assumption is wrong and there IS a phrase-
 * sensitive rule in our code. While they pass, a 403 seen in the workbook for
 * this phrase was produced above Laravel — it never reached the application.
 *
 * The phrase is built from code points, not pasted, so the test does not depend
 * on the encoding of this file and cannot drift into a near-identical string
 * that would make it pass for the wrong reason.
 */
final class ExcelSyncArabicPayloadTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/accounts/excel-sync/rows';

    /** U+0628 U+062A U+0639 U+0644 U+064A U+0645 U+0627 U+062A, space, U+0627 U+0644 U+0645 U+0631 U+0643 U+0632 U+064A U+0629 */
    private const REPORTED = [
        0x0628, 0x062A, 0x0639, 0x0644, 0x064A, 0x0645, 0x0627, 0x062A,
        0x0020,
        0x0627, 0x0644, 0x0645, 0x0631, 0x0643, 0x0632, 0x064A, 0x0629,
    ];

    private Classification $classification;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف الاختبار']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'جهة الاختبار',
        ])->save();
    }

    private static function reported(): string
    {
        return implode('', array_map(
            static fn (int $point): string => mb_chr($point, 'UTF-8'),
            self::REPORTED,
        ));
    }

    public function test_the_phrase_under_test_is_the_one_that_was_reported(): void
    {
        // The literal and the code points must be the same string. If the file
        // encoding ever mangles one, this fails rather than quietly testing a
        // different phrase.
        $this->assertSame('بتعليمات المركزية', self::reported());
        $this->assertSame(17, mb_strlen(self::reported(), 'UTF-8'));
        // 16 Arabic code points at two bytes each, plus the ASCII space.
        $this->assertSame(33, strlen(self::reported()), 'expected 33 UTF-8 bytes');
    }

    // ---- 1. it survives JSON exactly the way the workbook encodes it --------

    /**
     * The workbook's own encoder emits non-ASCII RAW and sends UTF-8 bytes.
     *
     * `LeventJson.EncodeString` escapes only the quote, the backslash and the
     * C0 controls; everything else goes out as the character itself, and
     * `LeventPostJson` sends `Utf8Bytes(...)` under
     * `Content-Type: application/json; charset=utf-8`. So the wire carries
     * literal Arabic, and this asserts that round-trips through PHP's decoder
     * unchanged — no escaping, no entity encoding, no ANSI narrowing.
     */
    public function test_the_phrase_round_trips_through_json_unchanged(): void
    {
        $phrase = self::reported();

        $encoded = json_encode(['source_distribution_place' => $phrase], JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);
        $this->assertStringContainsString($phrase, $encoded, 'the raw form the workbook sends');

        $decoded = json_decode((string) $encoded, true);
        $this->assertSame($phrase, $decoded['source_distribution_place']);

        // And the escaped form, which is what a stricter encoder would produce.
        $escaped = json_encode(['source_distribution_place' => $phrase]);
        $this->assertIsString($escaped);
        $this->assertSame($phrase, json_decode((string) $escaped, true)['source_distribution_place']);

        // No control characters, no CR/LF, nothing hidden.
        $this->assertSame(0, preg_match('/[\x00-\x1F\x7F]/u', $phrase));
        $this->assertSame(1, preg_match('/^[\p{Arabic} ]+$/u', $phrase), 'unexpected non-Arabic content');
    }

    // ---- 2 & 3 & 6. the differential ---------------------------------------

    /**
     * The reported phrase and an unremarkable one get the identical answer.
     *
     * Same actor, same token, same account, same headers, same endpoint; the
     * ONLY difference is the sub-entity text. Both name a Place that does not
     * exist, so both must be refused for the same reason — this boundary never
     * creates master data — and crucially both must be refused INSIDE a 200.
     */
    public function test_the_reported_phrase_and_an_ordinary_name_get_the_same_answer(): void
    {
        $token = $this->excelToken();
        $this->account('300');
        $this->account('301');

        $a = $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '300', 'account_name' => 'اسم',
                'source_classification' => 'تصنيف الاختبار', 'source_entity' => 'جهة الاختبار',
                'source_distribution_place' => self::reported()],
        ]]);

        $b = $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '301', 'account_name' => 'اسم',
                'source_classification' => 'تصنيف الاختبار', 'source_entity' => 'جهة الاختبار',
                'source_distribution_place' => 'اختبار عادي'],
        ]]);

        $this->assertSame(200, $a->getStatusCode(), 'the reported phrase was answered with a status, not a row result');
        $this->assertSame($b->getStatusCode(), $a->getStatusCode());
        $this->assertSame(
            $b->json('results.0.status'),
            $a->json('results.0.status'),
            'the reported phrase took a different path from an ordinary name',
        );
        $this->assertSame(
            $b->json('results.0.reason'),
            $a->json('results.0.reason'),
            'the reported phrase produced a different reason from an ordinary name',
        );
    }

    /** And when the Place genuinely exists, the phrase syncs like any other. */
    public function test_the_reported_phrase_syncs_when_the_place_exists(): void
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => self::reported()])->save();

        $token = $this->excelToken();
        $account = $this->account('302', $place);

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '302', 'account_name' => 'مقبول',
                'source_classification' => 'تصنيف الاختبار', 'source_entity' => 'جهة الاختبار',
                'source_distribution_place' => self::reported()],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('مقبول', $account->fresh()->account_name);
        $this->assertSame((int) $place->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- 4 & 5. invisible characters ---------------------------------------

    /**
     * @return array<string,array{string,string}>
     *
     * Variant => the per-row status it actually produces, measured rather than
     * predicted. What every entry has in common is the only thing this
     * investigation needs: an HTTP 200.
     */
    public static function variants(): array
    {
        $phrase = implode('', array_map(
            static fn (int $p): string => mb_chr($p, 'UTF-8'),
            self::REPORTED,
        ));

        return [
            // Normalisation folds surrounding whitespace and the bidi marks, so
            // these are the SAME name and resolve to the same Place.
            'exact' => [$phrase, 'synced'],
            'leading and trailing spaces' => ['  '.$phrase.'  ', 'synced'],
            'trailing tab' => [$phrase."\t", 'synced'],
            'non-breaking space between the words' => [str_replace(' ', "\u{00A0}", $phrase), 'synced'],
            'right-to-left mark appended' => [$phrase."\u{200F}", 'synced'],

            // A zero-width joiner is NOT folded: this is a different name, and
            // the boundary refuses rather than inventing master data. Still a
            // row result inside a 200.
            'zero-width joiner inside' => [str_replace(' ', "\u{200D} ", $phrase), 'failed'],
        ];
    }

    /**
     * Every variant is answered inside a 200, whatever it resolves to.
     *
     * This is the half that matters for the incident. Whether an invisible
     * character makes the name miss its Place is an ordinary data question with
     * an ordinary per-row answer; what is being ruled out is that any of them
     * becomes an HTTP status. None does — so a hidden character in that cell
     * cannot be the 403 either.
     */
    #[DataProvider('variants')]
    public function test_every_invisible_character_variant_is_answered_inside_a_200(string $value, string $expected): void
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => self::reported()])->save();

        $token = $this->excelToken();
        $account = $this->account('303', $place);

        $response = $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '303', 'account_name' => 'اسم',
                'source_classification' => 'تصنيف الاختبار', 'source_entity' => 'جهة الاختبار',
                'source_distribution_place' => $value],
        ]]);

        // The invariant. Everything below is detail; this is the finding.
        $response->assertOk();
        $this->assertSame($expected, $response->json('results.0.status'));

        // Refused or accepted, the account never moves to a Place nobody named.
        $this->assertSame((int) $place->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- 8. no phrase-sensitive rule exists in the request path -------------

    /**
     * A structural control: nothing in the application filters request content.
     *
     * The behavioural tests above could all pass while a deny-list sat
     * somewhere untouched by these particular fixtures. This asserts the
     * absence directly, over the code that every request crosses.
     */
    public function test_no_content_deny_list_exists_in_the_request_path(): void
    {
        $roots = [
            base_path('app/Platform/Auth/Middleware'),
            base_path('app/Modules/Accounts/Http'),
            base_path('app/Modules/Accounts/Services/ExcelSync'),
            base_path('bootstrap'),
        ];

        $suspicious = '/\b(blacklist|denylist|deny_list|banned_words|forbidden_words|SecRule|ModSecurity)\b/i';

        foreach ($roots as $root) {
            /** @var iterable<\SplFileInfo> $files */
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $this->assertSame(
                    0,
                    preg_match($suspicious, $source),
                    'a content deny-list appeared in '.$file->getPathname(),
                );
            }
        }
    }

    // ---- helpers ------------------------------------------------------------

    private function excelToken(): string
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        return $user->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay())
            ->plainTextToken;
    }

    private function account(string $number, ?DistributionPlace $place = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place?->id,
        ])->saveQuietly();

        return $account->fresh();
    }
}
