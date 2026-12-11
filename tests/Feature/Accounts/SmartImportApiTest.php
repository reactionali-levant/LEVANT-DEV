<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\StarlinkIntake\InteractsWithFreshAdmin;
use Tests\TestCase;

/**
 * The Smart Import endpoints.
 *
 * The property these tests exist for: **no request input may influence authority.**
 * There is no `role`, `scope`, `can_create` or `classification_id` parameter on any
 * of these routes, and the capability block in every response is computed from the
 * actor's own permissions. So the tests that matter most are the ones that send
 * those fields anyway and assert the answer does not move.
 *
 * The row endpoint is the other focus. Its path is derived from the batch reference,
 * so the ownership check on the batch is the only thing standing between a reference
 * and somebody else's rows. That is asserted, not assumed.
 */
final class SmartImportApiTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private int $emailSequence = 0;

    private Classification $mine;

    private Entity $myEntity;

    private DistributionPlace $myPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->myEntity = new Entity;
        $this->myEntity->forceFill(['classification_id' => $this->mine->id, 'name' => 'المدير محمد'])->save();
        $this->myPlace = new DistributionPlace;
        $this->myPlace->forceFill(['entity_id' => $this->myEntity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
    }

    // -- preview ---------------------------------------------------------------

    public function test_an_authorized_actor_can_create_a_preview(): void
    {
        $response = $this->as($this->admin())->post('/api/accounts/smart-imports/preview', [
            'file' => $this->file(),
            'mode' => AccountImportBatch::MODE_UPSERT,
        ]);

        $response->assertCreated()
            ->assertJsonPath('batch.status', 'pending')
            ->assertJsonPath('batch.summary.rows', 1)
            ->assertJsonPath('capabilities.can_apply', true);

        // Still a preview: nothing written.
        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_preview_response_never_carries_the_rows(): void
    {
        // The batch summary must stay compact however large the file is. Rows live
        // in the paginated artifact, and a summary that grew with row count would
        // load on every batch read.
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }

        $response = $this->as($this->admin())->post('/api/accounts/smart-imports/preview', [
            'file' => $this->file($rows),
            'mode' => AccountImportBatch::MODE_UPSERT,
        ])->assertCreated();

        $summary = $response->json('batch.summary');
        $this->assertSame(60, $summary['rows']);
        $this->assertArrayNotHasKey('rows_detail', $summary);

        // No account number from the file appears anywhere in the summary.
        $encoded = json_encode($summary, JSON_UNESCAPED_UNICODE);
        foreach (['7000', '7030', '7059'] as $number) {
            $this->assertStringNotContainsString($number, (string) $encoded);
        }
    }

    public function test_a_sender_cannot_create_a_preview(): void
    {
        $this->as($this->sender())
            ->post('/api/accounts/smart-imports/preview', [
                'file' => $this->file(),
                'mode' => AccountImportBatch::MODE_UPSERT,
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_denied');
    }

    public function test_a_billing_actor_cannot_create_a_preview(): void
    {
        $this->as($this->billing())
            ->post('/api/accounts/smart-imports/preview', [
                'file' => $this->file(),
                'mode' => AccountImportBatch::MODE_UPSERT,
            ])
            ->assertForbidden();
    }

    public function test_a_guest_cannot_reach_the_endpoint(): void
    {
        $this->postJson('/api/accounts/smart-imports/preview', [
            'mode' => AccountImportBatch::MODE_UPSERT,
        ])->assertUnauthorized();
    }

    public function test_an_unknown_mode_is_rejected(): void
    {
        $this->as($this->admin())->post('/api/accounts/smart-imports/preview', [
            'file' => $this->file(),
            'mode' => 'delete_everything',
        ])->assertStatus(422);
    }

    public function test_a_missing_file_is_rejected(): void
    {
        $this->as($this->admin())->postJson('/api/accounts/smart-imports/preview', [
            'mode' => AccountImportBatch::MODE_UPSERT,
        ])->assertStatus(422);
    }

    // -- authority cannot be asked for ----------------------------------------

    public function test_a_request_cannot_grant_itself_hierarchy_authority(): void
    {
        // An admin without the explicit classifications grant cannot propose a new
        // classification. Asking for the capability in the payload must not change
        // that — not the reported capability, and not the resolution of the row.
        $response = $this->as($this->admin())->post('/api/accounts/smart-imports/preview', [
            'file' => $this->file([['950', 'تصنيف جديد', 'جهة أخرى', 'مكان ثالث']]),
            'mode' => AccountImportBatch::MODE_UPSERT,
            'can_create_classifications' => true,
            'capabilities' => ['can_create_classifications' => true],
            'role' => 'admin',
            'scope' => 'all',
        ]);

        $response->assertCreated()
            ->assertJsonPath('capabilities.can_create_classifications', false)
            ->assertJsonPath('batch.summary.blocked', 1)
            ->assertJsonPath('batch.summary.hierarchy_creations', 0);
    }

    public function test_a_supervisor_cannot_widen_its_branch_through_the_payload(): void
    {
        $foreign = Classification::create(['name' => 'تصنيف غريب']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'جهة غريبة'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'مكان غريب'])->save();

        $response = $this->as($this->supervisor())->post('/api/accounts/smart-imports/preview', [
            'file' => $this->file([['800', 'تصنيف غريب', 'جهة غريبة', 'مكان غريب']]),
            'mode' => AccountImportBatch::MODE_UPSERT,
            'classification_id' => $foreign->id,
            'fixed_classification_id' => $foreign->id,
            'sees_all_accounts' => true,
        ]);

        $response->assertCreated()->assertJsonPath('batch.summary.blocked', 1);
    }

    // -- rows ------------------------------------------------------------------

    public function test_rows_are_paginated_server_side(): void
    {
        config(['accounts.smart_import.preview_page_size' => 10]);

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->previewFor($actor, $rows);

        $first = $this->as($actor)->getJson("/api/accounts/smart-imports/{$batch->reference}/rows")
            ->assertOk();
        $this->assertCount(10, $first->json('rows'));
        $this->assertSame(25, $first->json('total'));
        $this->assertSame(3, $first->json('last_page'));

        $last = $this->as($actor)->getJson("/api/accounts/smart-imports/{$batch->reference}/rows?page=3")
            ->assertOk();
        $this->assertCount(5, $last->json('rows'));
    }

    public function test_the_page_size_is_the_servers_choice(): void
    {
        // A client asking for the whole file in one page gets the configured page
        // size regardless — otherwise pagination is decoration.
        config(['accounts.smart_import.preview_page_size' => 10]);

        $actor = $this->admin();
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = [(string) (7000 + $i), 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'];
        }
        $batch = $this->previewFor($actor, $rows);

        $response = $this->as($actor)
            ->getJson("/api/accounts/smart-imports/{$batch->reference}/rows?page=1&per_page=1000&limit=1000")
            ->assertOk();

        $this->assertCount(10, $response->json('rows'));
    }

    public function test_another_actor_cannot_read_someone_elses_rows(): void
    {
        // The artifact path is derived from the reference, so this ownership check
        // is the only thing between knowing a reference and reading its rows.
        $owner = $this->admin();
        $batch = $this->previewFor($owner, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($this->admin())
            ->getJson("/api/accounts/smart-imports/{$batch->reference}/rows")
            ->assertNotFound()
            ->assertJsonPath('code', 'import_not_found');
    }

    public function test_a_sender_cannot_read_rows(): void
    {
        $owner = $this->admin();
        $batch = $this->previewFor($owner, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($this->sender())
            ->getJson("/api/accounts/smart-imports/{$batch->reference}/rows")
            ->assertForbidden();
    }

    public function test_a_traversal_shaped_reference_is_not_routable(): void
    {
        // Refused by the route pattern, before any handler runs.
        $this->as($this->admin())
            ->getJson('/api/accounts/smart-imports/..%2F..%2Fetc%2Fpasswd/rows')
            ->assertNotFound();
    }

    // -- show ------------------------------------------------------------------

    public function test_an_owner_can_read_their_batch(): void
    {
        $actor = $this->admin();
        $batch = $this->previewFor($actor, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($actor)->getJson("/api/accounts/smart-imports/{$batch->reference}")
            ->assertOk()
            ->assertJsonPath('batch.reference', $batch->reference)
            ->assertJsonPath('capabilities.can_apply', true);
    }

    public function test_another_actor_cannot_read_someone_elses_batch(): void
    {
        $owner = $this->admin();
        $batch = $this->previewFor($owner, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($this->admin())->getJson("/api/accounts/smart-imports/{$batch->reference}")
            ->assertNotFound();
    }

    // -- apply -----------------------------------------------------------------

    public function test_an_owner_can_apply_their_preview(): void
    {
        $actor = $this->admin();
        $batch = $this->previewFor($actor, [
            ['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور'],
            ['800', 'شركة الشام', 'المدير محمد', 'مكان جديد'],
        ]);

        /*
         * 202 and a batch, not 200 and a result.
         *
         * The apply is a worker's job now — five thousand rows is roughly
         * twenty thousand writes — so the request answers as soon as the work
         * is accepted and the page follows the batch. Under the synchronous
         * test queue the job has already run by the time this returns, which is
         * why the finished figures are assertable here at all; in production
         * they arrive from the poll.
         */
        $this->as($actor)->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")
            ->assertStatus(202)
            ->assertJsonPath('batch.status', 'completed')
            ->assertJsonPath('batch.result.status', 'completed')
            ->assertJsonPath('batch.result.accounts.inserted', 2)
            ->assertJsonPath('batch.result.hierarchy.distribution_places', 1);

        $this->assertSame(2, StarlinkAccount::query()->count());
    }

    public function test_another_actor_cannot_apply_someone_elses_preview(): void
    {
        $owner = $this->admin();
        $batch = $this->previewFor($owner, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($this->admin())->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")
            ->assertForbidden();

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_sender_cannot_apply(): void
    {
        $owner = $this->admin();
        $batch = $this->previewFor($owner, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($this->sender())
            ->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")
            ->assertForbidden();

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_an_unknown_reference_is_a_404(): void
    {
        $this->as($this->admin())
            ->postJson('/api/accounts/smart-imports/'.str_repeat('b', 40).'/apply')
            ->assertNotFound();
    }

    public function test_applying_twice_is_harmless(): void
    {
        $actor = $this->admin();
        $batch = $this->previewFor($actor, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->as($actor)->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")->assertStatus(202);
        // The second press finds a finished batch and queues nothing.
        $this->as($actor)->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")
            ->assertStatus(202)
            ->assertJsonPath('batch.status', 'completed');

        $this->assertSame(1, StarlinkAccount::query()->count());
    }

    public function test_a_stale_session_cannot_apply(): void
    {
        // The write paths sit behind fresh 2FA. A bulk rewrite of hierarchy and
        // account data should not be reachable on a session verified hours ago.
        $actor = $this->admin();
        $batch = $this->previewFor($actor, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        $this->actingAs($actor)
            ->withSession(['2fa_verified_at' => time() - 3600])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->postJson("/api/accounts/smart-imports/{$batch->reference}/apply")
            ->assertStatus(403);

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_stale_session_can_still_read(): void
    {
        // Reads are not behind fresh 2FA, so a preview stays inspectable after the
        // window closes. Asserted so the split is deliberate rather than accidental.
        $actor = $this->admin();
        $batch = $this->previewFor($actor, [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']]);

        // The Referer matters: without it the request is treated as token-based
        // rather than stateful, so it never enters the session middleware and the
        // 2FA check fails on a missing session instead of a stale one — which
        // would pass this test for entirely the wrong reason.
        $this->actingAs($actor)
            ->withSession(['2fa_verified_at' => time() - 3600])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson("/api/accounts/smart-imports/{$batch->reference}")
            ->assertOk();
    }

    // -- helpers ---------------------------------------------------------------

    /** @param list<list<string>>|null $rows */
    private function file(?array $rows = null): UploadedFile
    {
        $rows ??= [['700', 'شركة الشام', 'المدير محمد', 'مدرسة الزهور']];

        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode("\n", array_map(
            static fn (array $row): string => implode(',', $row),
            $rows,
        ))."\n";

        $path = (string) tempnam(sys_get_temp_dir(), 'si-');
        file_put_contents($path, $body);

        return new UploadedFile($path, 'accounts.csv', 'text/csv', null, true);
    }

    /** @param list<list<string>> $rows */
    private function previewFor(User $actor, array $rows): AccountImportBatch
    {
        return app(SmartImportPreviewService::class)->create(
            $actor, $this->file($rows), AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function as(User $actor): self
    {
        $this->actingAs($actor)
            ->withSession(['2fa_verified_at' => time()])
            ->withHeaders(['Referer' => 'http://localhost/']);

        return $this;
    }

    /**
     * Enrols the actor in 2FA.
     *
     * Required for every actor here, including the ones expected to be refused:
     * these routes sit behind `2fa.verified`, so an unenrolled user is rejected
     * there and never reaches the authorization the test is actually about. A
     * sender that 403s for the wrong reason proves nothing.
     */
    private function enrolled(User $user): User
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        return $user->fresh();
    }

    private function actorWith(string $role, bool $isAdmin = false): User
    {
        return $this->enrolled(User::factory()->create([
            'email' => 'si'.(++$this->emailSequence).'@example.test',
            'role' => $role,
            'is_admin' => $isAdmin,
        ]));
    }

    private function sender(): User
    {
        return $this->actorWith(User::ROLE_SENDER);
    }

    private function billing(): User
    {
        return $this->actorWith(User::ROLE_BILLING);
    }

    private function admin(): User
    {
        $user = $this->actorWith(User::ROLE_ADMIN, true);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = $this->actorWith(User::ROLE_CLASSIFICATION_SUPERVISOR);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
