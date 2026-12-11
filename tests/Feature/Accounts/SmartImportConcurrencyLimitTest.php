<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * How many imports may run at once.
 *
 * `throttle:5,1` on the route limits how often an actor may *ask*, not how many
 * imports are running, and the existing claim is per-batch — it stops two workers
 * fighting over one import, not one operator starting several. So one actor could
 * begin five applies against five different batches inside a minute and every one
 * would be admitted.
 *
 * An apply is the heaviest thing the platform does inside a request. Five
 * concurrent ones is how a single well-meaning user saturates the database.
 *
 * The subtle requirement is the other direction: a crashed worker must not lock
 * its owner out for ever. The budget counts live claims only, so a batch stranded
 * past the processing timeout stops competing.
 */
final class SmartImportConcurrencyLimitTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('account_imports');

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'المدير محمد',
        ])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
    }

    public function test_one_actor_cannot_run_two_applies_at_once(): void
    {
        $actor = $this->importer();
        $running = $this->preview($actor, '700');
        $second = $this->preview($actor, '800');

        $this->markRunning($running, $actor);

        try {
            app(SmartImportApplyService::class)->apply($actor, $second->reference);
            $this->fail('a second concurrent apply was admitted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportApplyService::ERR_ACTOR_BUSY, $e->getMessage());
        }

        $this->assertSame(0, StarlinkAccount::query()->where('account_number', '800')->count());
    }

    public function test_a_different_actor_is_not_blocked_by_someone_elses_import(): void
    {
        // The limit is per actor. One operator's long import must not stop another
        // operator working — that would turn a budget into an outage.
        $busy = $this->importer();
        $other = $this->importer();

        $this->markRunning($this->preview($busy, '700'), $busy);
        $mine = $this->preview($other, '800');

        $result = app(SmartImportApplyService::class)->apply($other, $mine->reference);

        $this->assertSame('completed', $result['status']);
    }

    public function test_the_global_ceiling_refuses_a_saturating_apply(): void
    {
        config(['accounts.smart_import.max_active_applies_global' => 2]);

        $a = $this->importer();
        $b = $this->importer();
        $c = $this->importer();

        $this->markRunning($this->preview($a, '700'), $a);
        $this->markRunning($this->preview($b, '800'), $b);
        $third = $this->preview($c, '900');

        try {
            app(SmartImportApplyService::class)->apply($c, $third->reference);
            $this->fail('the global ceiling did not hold');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportApplyService::ERR_SYSTEM_BUSY, $e->getMessage());
        }
    }

    public function test_a_crashed_worker_does_not_lock_its_owner_out_for_ever(): void
    {
        // The failure mode that makes a naive limit worse than none. A batch
        // stranded in `processing` by a dead worker must stop competing once it
        // passes the processing timeout, or one crash costs the operator their
        // ability to import at all and they have no way to clear it themselves.
        $actor = $this->importer();
        $stale = $this->preview($actor, '700');
        $stale->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDays(2),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();

        $fresh = $this->preview($actor, '800');
        $result = app(SmartImportApplyService::class)->apply($actor, $fresh->reference);

        $this->assertSame('completed', $result['status']);
    }

    public function test_retrying_the_same_batch_is_not_blocked_by_its_own_stale_claim(): void
    {
        // A batch is not competition with itself. Without this, a batch whose own
        // claim went stale could never be retried.
        $actor = $this->importer();
        $batch = $this->preview($actor, '700');
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subDays(2),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();

        $result = app(SmartImportApplyService::class)->apply($actor, $batch->reference);

        $this->assertSame('completed', $result['status']);
    }

    public function test_the_limit_can_be_lifted_by_configuration(): void
    {
        // Zero disables the ceiling, so an operator with a genuine need is not
        // stuck waiting for a code change.
        config(['accounts.smart_import.max_active_applies_per_actor' => 0]);

        $actor = $this->importer();
        $this->markRunning($this->preview($actor, '700'), $actor);
        $second = $this->preview($actor, '800');

        $this->assertSame('completed', app(SmartImportApplyService::class)->apply($actor, $second->reference)['status']);
    }

    public function test_a_refusal_is_audited_with_a_reason_and_no_file_detail(): void
    {
        $actor = $this->importer();
        $this->markRunning($this->preview($actor, '700'), $actor);
        $second = $this->preview($actor, '800');

        try {
            app(SmartImportApplyService::class)->apply($actor, $second->reference);
        } catch (InvalidArgumentException) {
            // expected
        }

        $entry = DB::table('audit_events')
            ->where('action', 'smart_import.apply_denied')
            ->orderByDesc('id')->first();

        $this->assertNotNull($entry);
        $metadata = json_decode((string) $entry->metadata, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(SmartImportApplyService::ERR_ACTOR_BUSY, $metadata['reason']);
        // The batch, why, and how many were running — nothing from the file.
        // This compared the raw JSON against '800', the file's account number,
        // and failed now and then when the random batch reference happened to
        // contain those digits; the keys are the actual promise.
        $keys = array_keys($metadata);
        sort($keys);
        $this->assertSame(['active', 'batch_reference', 'reason'], $keys);
        $this->assertSame($second->reference, $metadata['batch_reference']);
    }

    // -- helpers ---------------------------------------------------------------

    private function markRunning(AccountImportBatch $batch, User $actor): void
    {
        $batch->forceFill([
            'status' => 'processing',
            'processing_started_at' => now(),
            'processing_by_user_id' => $actor->getKey(),
            'processing_claim_id' => bin2hex(random_bytes(16)),
        ])->save();
    }

    private function preview(User $actor, string $number): AccountImportBatch
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cc-');
        file_put_contents(
            $path,
            "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n"
            ."{$number},شركة الشام,المدير محمد,مدرسة الزهور\n",
        );

        return app(SmartImportPreviewService::class)->create(
            $actor,
            new UploadedFile($path, 'x.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function importer(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
