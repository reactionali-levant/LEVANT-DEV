<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;
use ZipArchive;

/**
 * The day's invoice images: who may write them, who may read them, and what
 * counts as an image.
 *
 * Every fixture here is generated rather than committed. A repository of
 * "malicious" sample files is a liability of its own, and generating them means
 * the spoofing tests describe exactly what they are spoofing instead of
 * pointing at an opaque blob.
 */
final class ProviderInvoiceEvidenceTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const UPLOAD = '/api/starlink/provider-billing/evidence';

    /** September's day-18 family. `bg.18`, `bg.18.01` and `bg.18.02` share it. */
    private const DATE = '2026-09-18';

    private User $supplier;

    private string $token;

    private User $finance;

    /**
     * The instant every test here runs at, frozen before anything is created.
     *
     * The fixtures are dated August–October 2026 and the capture and evidence
     * windows are measured back from today, so on the real clock these tests
     * start failing once those dates fall outside the window (from 2028),
     * whatever the code does. 12:00 UTC is 15:00 in Istanbul: one day on both
     * calendars.
     */
    private const NOW = '2026-09-20 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-pb:1');
        RateLimiter::clear('starlink-pb:2');
        Cache::flush();

        // A real local disk under the test's own root, so the private-storage
        // behaviour under test is the behaviour that ships.
        Storage::fake(ProviderInvoiceEvidence::DISK);

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->supplier->id, 'billing_account' => 'bg.18', 'is_active' => true,
        ]);
        $this->token = $this->supplier->createToken('s', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- 1. the happy path -------------------------------------------------

    public function test_an_authorized_supplier_uploads_several_images_at_once(): void
    {
        $response = $this->upload([
            $this->jpeg('one.jpg'),
            $this->png('two.png'),
            $this->webp('three.webp'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('outcome', 'uploaded')
            ->assertJsonPath('stored', 3)
            ->assertJsonPath('total_for_date', 3)
            ->assertJsonPath('evidence_date', self::DATE);

        $this->assertSame(3, ProviderInvoiceEvidence::query()->count());

        foreach (ProviderInvoiceEvidence::query()->get() as $row) {
            $this->assertSame(18, $row->billing_day, 'the day comes from the authorised mailbox');
            $this->assertSame(self::DATE, $row->evidence_date->toDateString());
            $this->assertSame($this->supplier->id, $row->uploaded_by_user_id);
            $this->assertSame(64, strlen($row->sha256));
            $this->assertTrue(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
        }
    }

    /** The evidence is the DAY's, not an account's — one upload covers the sitting. */
    public function test_one_upload_serves_the_whole_days_work(): void
    {
        $this->upload([$this->jpeg('day.jpg')])->assertStatus(201);

        // Three mailboxes of the same family, seventy-odd accounts between them,
        // and exactly one image row.
        $this->assertSame(1, ProviderInvoiceEvidence::query()->count());
    }

    // ---- 2, 3. who may upload ----------------------------------------------

    public function test_a_mailbox_the_capturer_is_not_assigned_is_refused(): void
    {
        $this->upload([$this->jpeg('x.jpg')], ['provider_billing_email' => 'bg-9@example.test'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'billing_account_not_assigned');

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    /**
     * A date outside the caller's billing family is refused.
     *
     * `bg.18` bills on the 18th. Letting a day-18 supplier open an evidence set
     * dated the 6th would file one family's screenshots under another family's
     * money, and finance would have no way to tell which was which.
     */
    public function test_a_date_outside_the_callers_billing_day_is_refused(): void
    {
        $this->upload([$this->jpeg('x.jpg')], ['evidence_date' => '2026-09-06'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'evidence_date_outside_billing_day');

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_an_unrelated_employee_is_refused(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $token = $other->createToken('x', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->upload([$this->jpeg('x.jpg')], token: $token)->assertStatus(403);
        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_a_client_supplied_billing_day_is_refused_not_ignored(): void
    {
        $this->upload([$this->jpeg('x.jpg')], ['billing_day' => 6])->assertStatus(422);
        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_a_client_supplied_storage_path_is_refused(): void
    {
        foreach (['disk_path', 'path', 'sha256', 'public_id'] as $key) {
            $this->upload([$this->jpeg('x.jpg')], [$key => '../../etc/passwd'])->assertStatus(422);
        }
        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    // ---- 4, 5, 6, 7. what counts as an image -------------------------------

    public function test_an_svg_is_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        // Named and typed as a PNG, which is the whole point: the name and the
        // declared type are the client's, and neither decides anything.
        $this->upload([UploadedFile::fake()->createWithContent('logo.png', $svg)])
            ->assertStatus(422);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_an_html_document_is_refused(): void
    {
        $this->upload([UploadedFile::fake()->createWithContent(
            'invoice.jpg', '<html><body><script>fetch("/x")</script></body></html>',
        )])->assertStatus(422);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    /**
     * A real PNG header with a payload behind it, named `.jpg`.
     *
     * `finfo` reports PNG, `getimagesize()` reports PNG, and the two agree — so
     * this one is stored, and stored AS a PNG. The assertion is that the
     * extension never decided anything: the stored MIME follows the bytes.
     */
    public function test_the_stored_type_follows_the_bytes_not_the_filename(): void
    {
        $png = $this->png('actually-a-png.jpg');

        $this->upload([$png])->assertStatus(201);

        $row = ProviderInvoiceEvidence::query()->sole();
        $this->assertSame('image/png', $row->mime);
        $this->assertStringEndsWith('.png', $row->disk_path);
    }

    /** Magic bytes alone are not an image: a truncated header must not pass. */
    public function test_a_spoofed_header_with_no_image_behind_it_is_refused(): void
    {
        // A valid JPEG SOI marker, then nothing that parses.
        $spoof = "\xFF\xD8\xFF\xE0".str_repeat('A', 512);

        $this->upload([UploadedFile::fake()->createWithContent('spoof.jpg', $spoof)])
            ->assertStatus(422);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_an_oversized_file_is_refused(): void
    {
        config()->set('accounts.provider_billing.evidence.max_bytes', 1024);

        $this->upload([$this->jpeg('big.jpg', 400)])->assertStatus(422);
        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_the_daily_ceiling_counts_the_day_not_the_request(): void
    {
        config()->set('accounts.provider_billing.evidence.max_files_per_day', 2);

        $this->upload([$this->jpeg('a.jpg'), $this->jpeg('b.jpg')])->assertStatus(201);

        // A second request, under the per-request limit and over the day's.
        $this->upload([$this->jpeg('c.jpg')])->assertStatus(422);
        $this->assertSame(2, ProviderInvoiceEvidence::query()->count());
    }

    // ---- 13. deterministic duplicates --------------------------------------

    public function test_the_same_image_twice_in_one_day_is_one_row(): void
    {
        $bytes = file_get_contents($this->jpeg('same.jpg')->getRealPath());

        $this->upload([UploadedFile::fake()->createWithContent('same.jpg', $bytes)])->assertStatus(201);
        $again = $this->upload([UploadedFile::fake()->createWithContent('same-again.jpg', $bytes)]);

        $again->assertStatus(201)
            ->assertJsonPath('stored', 0)
            ->assertJsonPath('duplicates', 1)
            ->assertJsonPath('total_for_date', 1);

        $this->assertSame(1, ProviderInvoiceEvidence::query()->count());
    }

    /** The same bytes on a DIFFERENT day are a different day's evidence. */
    public function test_the_same_image_on_another_date_is_its_own_row(): void
    {
        $bytes = file_get_contents($this->jpeg('same.jpg')->getRealPath());

        $this->upload([UploadedFile::fake()->createWithContent('a.jpg', $bytes)])->assertStatus(201);
        $this->upload(
            [UploadedFile::fake()->createWithContent('a.jpg', $bytes)],
            ['evidence_date' => '2026-08-18'],
        )->assertStatus(201);

        $this->assertSame(2, ProviderInvoiceEvidence::query()->count());
    }

    /** One bad file in a selection must not cost the good ones. */
    public function test_a_mixed_selection_stores_what_it_can_and_names_what_it_could_not(): void
    {
        $response = $this->upload([
            $this->jpeg('good-one.jpg'),
            UploadedFile::fake()->createWithContent('bad.jpg', '<html></html>'),
            $this->png('good-two.png'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('stored', 2)
            ->assertJsonPath('failed.0.index', 1);

        $this->assertSame(2, ProviderInvoiceEvidence::query()->count());
    }

    // ---- 8. private storage ------------------------------------------------

    /**
     * Asserted against the SHIPPED configuration, not the faked disk.
     *
     * An earlier version called `Storage::disk(...)->url()` inside the test and
     * expected it to throw. It did not — `Storage::fake()` installs a
     * substitute disk that has a URL — so the test was describing the fake and
     * would have stayed green after somebody published these files for real.
     * The thing that must be true in production is a property of the config.
     */
    public function test_the_evidence_disk_is_configured_with_no_public_url(): void
    {
        $disk = config('filesystems.disks.'.ProviderInvoiceEvidence::DISK);

        $this->assertIsArray($disk);
        $this->assertArrayNotHasKey('url', $disk, 'a url key would give these files a public address');
        $this->assertFalse($disk['serve'] ?? true);
        $this->assertArrayNotHasKey('visibility', $disk);
        $this->assertStringContainsString('private', $disk['root']);
        $this->assertStringNotContainsString('app'.DIRECTORY_SEPARATOR.'public', $disk['root']);

        /*
         * `Storage::url()` on a local disk does not throw — it returns a
         * NOMINAL `/storage/...` string whether or not anything serves it. That
         * is a trap worth pinning down rather than asserting away: the string
         * exists, and what makes it harmless is that `/storage` resolves to the
         * PUBLIC disk's root through the `public/storage` symlink, and this
         * disk's root is somewhere else entirely.
         *
         * So the guarantee is directory separation, not an exception.
         */
        $publicRoot = realpath(dirname((string) config('filesystems.disks.public.root'))) ?: '';
        $privateRoot = dirname((string) $disk['root']);

        $this->assertNotSame(
            rtrim((string) config('filesystems.disks.public.root'), '/\\'),
            rtrim($privateRoot, '/\\'),
            'evidence must not live under the disk the storage symlink publishes',
        );
        $this->assertStringNotContainsString(
            rtrim((string) config('filesystems.disks.public.root'), '/\\'),
            (string) $disk['root'],
            'evidence must not live inside the published tree',
        );
        $this->assertNotSame('', $publicRoot);
    }

    public function test_no_route_serves_the_evidence_directory(): void
    {
        // Laravel's `local` driver can expose a disk through `storage/{path}`
        // when `serve` is true. This one is false, so no such route exists for
        // it — and nothing else may add one.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringNotContainsString('provider-invoices', $route->uri());
        }
    }

    public function test_nothing_is_written_to_the_public_disk(): void
    {
        Storage::fake('public');
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_stored_path_contains_no_client_supplied_string(): void
    {
        $this->upload([$this->jpeg('../../evil name.jpg')])->assertStatus(201);

        $row = ProviderInvoiceEvidence::query()->sole();
        $this->assertMatchesRegularExpression(
            '#^provider-invoices/2026/09/2026-09-18/[0-9A-HJKMNP-TV-Z]{26}\.jpg$#',
            $row->disk_path,
        );
        $this->assertStringNotContainsString('..', $row->original_name);
        $this->assertStringNotContainsString('/', $row->original_name);
    }

    // ---- 9, 10, 11. downloads ----------------------------------------------

    public function test_authorized_finance_downloads_one_image(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $id = ProviderInvoiceEvidence::query()->sole()->public_id;

        $this->signInVerified($this->finance);
        $response = $this->get("/api/accounts/provider-billing/evidence/{$id}/file");

        $response->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * The supplier reads back their OWN day; a stranger reads nothing.
     *
     * This asserted that the supplier who uploaded an image could not download
     * it — correct while فواتير المورد was a Finance-only page, and wrong once
     * the supplier reconciles their own invoices on it. Their scope is the
     * mailboxes `provider_billing_capturers` assigns them, and this date is in
     * it, so they may read it.
     *
     * The half that has not changed is the one that mattered: somebody with
     * neither the Finance permission nor an assignment still gets nothing, and
     * capture alone is still not a file-read authority — it is capture PLUS an
     * active assignment covering the date.
     */
    public function test_the_supplier_reads_their_own_day_and_a_stranger_reads_nothing(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $id = ProviderInvoiceEvidence::query()->sole()->public_id;

        $this->signInVerified($this->supplier);
        $this->get("/api/accounts/provider-billing/evidence/{$id}/file")->assertOk();

        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->signInVerified($stranger);
        $this->get("/api/accounts/provider-billing/evidence/{$id}/file")->assertStatus(403);
    }

    /** @return list<array{0:string}> */
    public static function hostileIds(): array
    {
        return [
            ['../../../.env'],
            ['..%2F..%2F.env'],
            ['00000000000000000000000000'],
            ['not-a-ulid'],
            ['%2e%2e%2f'],
        ];
    }

    #[DataProvider('hostileIds')]
    public function test_a_hostile_evidence_id_reaches_no_file(string $id): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);

        $this->signInVerified($this->finance);
        $response = $this->get('/api/accounts/provider-billing/evidence/'.$id.'/file');

        // 404 from the route pattern or 404 from the lookup — never a file, and
        // never a 200. The id is a database key, not a path fragment.
        $this->assertContains($response->getStatusCode(), [404, 405]);
    }

    public function test_a_withdrawn_image_answers_the_same_as_one_that_never_existed(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
        $this->signInVerified($this->finance);
        $this->withSession(['2fa_verified_at' => time(), '2fa_last_verified_at' => time()]);

        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'صورة خاطئة',
        ])->assertOk();

        $this->get("/api/accounts/provider-billing/evidence/{$row->public_id}/file")->assertStatus(404);

        // The record survives; only the bytes go.
        $row->refresh();
        $this->assertNotNull($row->withdrawn_at);
        $this->assertSame('صورة خاطئة', $row->withdrawal_reason);
        $this->assertSame(64, strlen($row->sha256));
        $this->assertFalse(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
    }

    public function test_a_supplier_cannot_withdraw(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $this->signInVerified($this->supplier);
        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'oops',
        ])->assertStatus(403);

        $this->assertNull($row->fresh()->withdrawn_at);
    }

    /**
     * The test above signs in an EMPLOYEE holding capture, which never held
     * `provider-billing.correct`, so it passed whatever the endpoint decided.
     * The real supplier is the `billing` role, and that role carries `.correct`
     * by default (scope-bounded, for ledger rows). The endpoint asked only for
     * `.correct` and then looked the image up by its id with no scope at all,
     * so a supplier could delete the bytes of any image whose id they held —
     * their own day's from the listing they are shown, or another billing
     * family's if they ever learned the id.
     */
    public function test_the_real_billing_role_supplier_cannot_withdraw_even_on_their_own_day(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $supplier = $this->billingRoleSupplier('bg.18');
        $this->assertTrue(
            app(ProviderBillingAuthorizer::class)->mayCorrect($supplier),
            'precondition: the billing role holds provider-billing.correct by default',
        );

        $this->signInVerified($supplier);
        $this->withSession(['2fa_verified_at' => time(), '2fa_last_verified_at' => time()]);

        // Their own day: listed to them, and still not theirs to unsend.
        $this->getJson('/api/accounts/provider-billing/evidence?date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('evidence.0.evidence_id', $row->public_id);

        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'oops',
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertNull($row->fresh()->withdrawn_at);
        $this->assertTrue(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
    }

    public function test_a_supplier_cannot_withdraw_another_billing_familys_image(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $other = $this->billingRoleSupplier('bg.6');
        $this->signInVerified($other);
        $this->withSession(['2fa_verified_at' => time(), '2fa_last_verified_at' => time()]);

        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'not mine',
        ])->assertStatus(403);

        $this->assertNull($row->fresh()->withdrawn_at);
        $this->assertTrue(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
    }

    /**
     * `.correct` without a named `.view` reaches no rows — the rule the ledger
     * already follows for an administrator who holds `.correct` by role.
     */
    public function test_correct_without_the_finance_view_withdraws_nothing(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $corrector = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($corrector, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
        $this->signInVerified($corrector);
        $this->withSession(['2fa_verified_at' => time(), '2fa_last_verified_at' => time()]);

        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'oops',
        ])->assertStatus(403);

        $this->assertNull($row->fresh()->withdrawn_at);
    }

    // ---- 12. the archive ---------------------------------------------------

    public function test_the_zip_holds_only_the_requested_dates_evidence(): void
    {
        $this->upload([$this->jpeg('sept-a.jpg'), $this->png('sept-b.png')])->assertStatus(201);
        $this->upload([$this->jpeg('aug.jpg')], ['evidence_date' => '2026-08-18'])->assertStatus(201);

        $this->signInVerified($this->finance);
        $response = $this->get('/api/accounts/provider-billing/evidence-archive?date='.self::DATE);
        $response->assertOk();
        $this->assertStringContainsString(
            'provider-invoices-2026-09-18.zip',
            (string) $response->headers->get('Content-Disposition'),
        );

        $names = $this->zipEntryNames($response->streamedContent());

        $this->assertCount(2, $names, 'August must not be in September\'s archive');
        foreach ($names as $name) {
            $this->assertStringNotContainsString('aug', $name);
            $this->assertDoesNotMatchRegularExpression('#[/\\\\]#', $name, 'no separators in a zip entry');
            $this->assertDoesNotMatchRegularExpression('#\.\.#', $name);
        }
    }

    public function test_a_hostile_filename_cannot_escape_the_archive(): void
    {
        $this->upload([$this->jpeg("../../../etc/pa\nsswd.jpg")])->assertStatus(201);

        $this->signInVerified($this->finance);
        $names = $this->zipEntryNames(
            $this->get('/api/accounts/provider-billing/evidence-archive?date='.self::DATE)
                ->assertOk()->streamedContent(),
        );

        $this->assertCount(1, $names);
        $this->assertMatchesRegularExpression('/^\d{2}-[A-Za-z0-9._-]+$/', $names[0]);
    }

    /**
     * The ZIP follows the images: the supplier's own day, and nobody else's.
     *
     * This required the Finance permission outright. A ZIP is only a bulk
     * version of the files beside it, so it now follows the same scope — the
     * supplier gets their own date, and someone with no assignment still gets
     * nothing.
     */
    public function test_the_archive_follows_the_same_scope_as_the_images(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);

        $this->signInVerified($this->supplier);
        $this->get('/api/accounts/provider-billing/evidence-archive?date='.self::DATE)->assertOk();

        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->signInVerified($stranger);
        $this->get('/api/accounts/provider-billing/evidence-archive?date='.self::DATE)
            ->assertStatus(403);
    }

    public function test_a_date_with_no_evidence_answers_not_found(): void
    {
        $this->signInVerified($this->finance);
        $this->get('/api/accounts/provider-billing/evidence-archive?date=2026-09-18')->assertStatus(404);
    }

    /** @return list<array{0:string}> */
    public static function badDates(): array
    {
        return [['2026-13-01'], ['2026-02-31'], ['nonsense'], ['../etc'], ['2026-09-18; DROP TABLE'], ['']];
    }

    #[DataProvider('badDates')]
    public function test_a_date_that_is_not_a_date_is_refused_everywhere(string $date): void
    {
        $this->signInVerified($this->finance);

        $this->getJson('/api/accounts/provider-billing/evidence?date='.urlencode($date))->assertStatus(422);
        $this->get('/api/accounts/provider-billing/evidence-archive?date='.urlencode($date))->assertStatus(422);
    }

    // ---- cross-family evidence disclosure ----------------------------------

    /**
     * A supplier may not observe another billing family's invoice activity.
     *
     * `upload()` gates the date against the caller's billing family; the daily
     * summary computed the same check and used it only to populate a display
     * flag, returning `evidence.count` for whatever date was asked. Because an
     * upload can only ever land on its own family's date, every row sharing an
     * `evidence_date` belongs to one family — so the count was, in full, another
     * supplier's data.
     *
     * One integer per date, enumerable across the eighteen-month window: an
     * upload-activity calendar for a business this caller has no relationship
     * with. Fail closed, and answer identically to a date nobody used.
     */
    public function test_a_supplier_cannot_see_another_billing_familys_evidence_count(): void
    {
        // The day-18 family uploads three invoices.
        $this->upload([$this->jpeg('a.jpg'), $this->jpeg('b.jpg'), $this->jpeg('c.jpg')])
            ->assertStatus(201);

        // A different supplier, assigned only to the day-6 family.
        $outsider = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($outsider, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $outsider->id, 'billing_account' => 'bg.6', 'is_active' => true,
        ]);
        $token = $outsider->createToken('o', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $foreign = $this->withToken($token)->postJson('/api/starlink/provider-billing/daily-summary', [
            'due_date' => self::DATE,                      // the day-18 family's date
            'provider_billing_email' => 'bg-6@example.test',
        ])->assertOk();

        $foreign->assertJsonPath('evidence.count', 0)
            ->assertJsonPath('evidence.uploadable', false);

        /*
         * Indistinguishable from a date nobody has ever uploaded to. If the two
         * answers differed, the refusal would itself be the oracle.
         */
        $unused = $this->withToken($token)->postJson('/api/starlink/provider-billing/daily-summary', [
            'due_date' => '2026-09-19',
            'provider_billing_email' => 'bg-6@example.test',
        ])->assertOk();

        $this->assertSame($unused->json('evidence'), $foreign->json('evidence'));
    }

    /** The control: the family that owns the date still sees its own count. */
    public function test_the_owning_family_still_sees_its_evidence_count(): void
    {
        $this->upload([$this->jpeg('a.jpg'), $this->jpeg('b.jpg')])->assertStatus(201);

        $this->withToken($this->token)->postJson('/api/starlink/provider-billing/daily-summary', [
            'due_date' => self::DATE,
            'provider_billing_email' => 'bg-18@example.test',
        ])->assertOk()
            ->assertJsonPath('evidence.count', 2)
            ->assertJsonPath('evidence.uploadable', true);
    }

    /** The response shape is unchanged whichever way the gate falls. */
    public function test_the_summary_shape_is_identical_either_way(): void
    {
        $this->upload([$this->jpeg('a.jpg')])->assertStatus(201);

        $owning = $this->withToken($this->token)->postJson('/api/starlink/provider-billing/daily-summary', [
            'due_date' => self::DATE,
            'provider_billing_email' => 'bg-18@example.test',
        ])->assertOk()->json();

        $foreignDate = $this->withToken($this->token)->postJson('/api/starlink/provider-billing/daily-summary', [
            'due_date' => '2026-09-06',
            'provider_billing_email' => 'bg-18@example.test',
        ])->assertOk()->json();

        $this->assertSame(array_keys($owning), array_keys($foreignDate));
        $this->assertSame(array_keys($owning['evidence']), array_keys($foreignDate['evidence']));
    }

    // ---- 14. audit ---------------------------------------------------------

    public function test_an_upload_is_audited_without_leaking_the_image(): void
    {
        $this->upload([$this->jpeg('receipt.jpg')])->assertStatus(201);

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.evidence.uploaded')->latest('id')->first();

        $this->assertNotNull($row);
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame(self::DATE, $meta['evidence_date']);
        $this->assertSame(18, $meta['billing_day']);
        $this->assertSame('image/jpeg', $meta['mime']);
        $this->assertSame(64, strlen($meta['sha256']));
        $this->assertSame($this->supplier->id, (int) $row->actor_user_id);

        // The metadata is a description of a file, never the file — and never a
        // provider session, cookie or header.
        $blob = json_encode($meta);
        $this->assertStringNotContainsString('cookie', mb_strtolower((string) $blob));
        $this->assertStringNotContainsString('authorization', mb_strtolower((string) $blob));
        $this->assertLessThan(1024, strlen((string) $blob));
    }

    public function test_a_withdrawal_is_audited(): void
    {
        $this->upload([$this->jpeg('x.jpg')])->assertStatus(201);
        $row = ProviderInvoiceEvidence::query()->sole();

        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
        $this->signInVerified($this->finance);
        $this->postJson("/api/accounts/provider-billing/evidence/{$row->public_id}/withdraw", [
            'reason' => 'wrong day',
        ])->assertOk();

        $audit = DB::table('audit_events')
            ->where('action', 'provider_billing.evidence.withdrawn')->latest('id')->first();

        $this->assertNotNull($audit);
        $this->assertSame($this->finance->id, (int) $audit->actor_user_id);
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * The supplier as production has them: the `billing` role (which carries
     * `.correct` and `.delete` by default), capture held by name, and an active
     * assignment to one mailbox.
     */
    private function billingRoleSupplier(string $mailbox): User
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => $mailbox, 'is_active' => true,
        ]);

        return $supplier;
    }

    /**
     * @param  list<UploadedFile>  $images
     * @param  array<string,mixed>  $overrides
     */
    private function upload(array $images, array $overrides = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->post(self::UPLOAD, array_merge([
            'evidence_date' => self::DATE,
            'provider_billing_email' => 'bg-18@example.test',
            'images' => $images,
        ], $overrides), ['Accept' => 'application/json']);
    }

    private function jpeg(string $name, int $size = 40): UploadedFile
    {
        return $this->image($name, $size, static fn ($im, $path) => imagejpeg($im, $path, 90));
    }

    private function png(string $name, int $size = 40): UploadedFile
    {
        return $this->image($name, $size, static fn ($im, $path) => imagepng($im, $path));
    }

    private function webp(string $name, int $size = 40): UploadedFile
    {
        return $this->image($name, $size, static fn ($im, $path) => imagewebp($im, $path));
    }

    /**
     * A genuine image of the requested type.
     *
     * Real encoded bytes rather than `UploadedFile::fake()->image()`, because
     * the validator reads the file with `finfo` and `getimagesize()` and a
     * placeholder would be testing the placeholder.
     */
    private function image(string $name, int $size, callable $encode): UploadedFile
    {
        $im = imagecreatetruecolor($size, $size);
        imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        $path = tempnam(sys_get_temp_dir(), 'pbimg');
        $encode($im, $path);
        imagedestroy($im);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return list<string> */
    private function zipEntryNames(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'pbzipread').'.zip';
        file_put_contents($path, $binary);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'the response is not a readable zip');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $names;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
