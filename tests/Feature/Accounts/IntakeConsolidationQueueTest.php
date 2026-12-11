<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\IntakePartyConsolidationService;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The allocation queue must survive the consolidation untouched.
 *
 * `allocation_order` decides which physical account is handed to the next
 * customer. If the consolidation reordered it, activations would start going out
 * in the wrong sequence — silently, and only visible weeks later in the wrong
 * customer having the wrong hardware. So the ordered account ids are compared
 * before and after, per former party and per device type.
 */
final class IntakeConsolidationQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_production_shape_creates_one_classification_per_party(): void
    {
        // Exactly the shape the production preflight proved: no classifications,
        // four distinct active parties.
        foreach (['شركة الشام', 'شركة الفرات', 'شركة العاصي', 'شركة بردى'] as $name) {
            IntakeParty::create(['name' => $name]);
        }
        $this->assertSame(0, Classification::query()->count());

        $service = new IntakePartyConsolidationService;
        $resolved = $service->resolveMapping();
        $service->applyMapping($resolved['mapping']);

        $this->assertSame(4, $resolved['created']);
        $this->assertSame(0, $resolved['reused']);
        $this->assertSame(4, Classification::query()->count());
        // One-to-one: four distinct targets, never a collapse.
        $this->assertCount(4, array_unique($resolved['mapping']));

        foreach (IntakeParty::query()->get() as $party) {
            $classification = Classification::query()->findOrFail($party->classification_id);
            $this->assertSame($party->name, $classification->name);
            $this->assertSame((bool) $party->is_active, (bool) $classification->is_active);
        }
    }

    public function test_queue_order_is_identical_before_and_after_for_every_party_and_device_type(): void
    {
        $parties = [];
        $before = [];

        foreach (['أولى', 'ثانية'] as $name) {
            $party = IntakeParty::create(['name' => $name]);
            $parties[] = $party;

            foreach (['standard', 'mini'] as $device) {
                // Deliberately non-sequential orders, inserted out of sequence,
                // so a naive re-sort by id would produce a different list.
                foreach ([30, 10, 20] as $order) {
                    $number = ($device === 'mini' ? 'M' : '').$party->id.$order;
                    $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
                    $account->forceFill([
                        'device_type' => $device,
                        'intake_party_id' => $party->id,
                        'allocation_order' => $order,
                        'allocation_status' => AllocationStatus::Available->value,
                        'inventory_service_status' => InventoryServiceStatus::INACTIVE,
                    ])->save();
                }
                $before[$party->id][$device] = $this->queue('intake_party_id', $party->id, $device);
            }
        }

        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        foreach ($parties as $party) {
            $classificationId = (int) $party->fresh()->classification_id;
            foreach (['standard', 'mini'] as $device) {
                $this->assertSame(
                    $before[$party->id][$device],
                    $this->queue('classification_id', $classificationId, $device),
                    "queue for party #{$party->id} / {$device} changed",
                );
            }
        }
    }

    public function test_allocation_order_values_themselves_are_never_rewritten(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $account->forceFill([
            'device_type' => 'standard', 'intake_party_id' => $party->id, 'allocation_order' => 7,
        ])->save();

        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        $this->assertSame(7, (int) $account->fresh()->allocation_order);
    }

    public function test_reservation_and_activation_state_survives(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $reservedAt = now()->subDay()->startOfSecond();
        $account->forceFill([
            'device_type' => 'standard', 'intake_party_id' => $party->id, 'allocation_order' => 1,
            'allocation_status' => AllocationStatus::Reserved->value,
            'reserved_at' => $reservedAt,
            'service_status' => 'فعال',
            'notes' => 'ملاحظة تشغيلية',
            'row_color' => '#1a5276',
        ])->save();

        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        $fresh = $account->fresh();
        $this->assertSame('reserved', $fresh->allocation_status->value);
        $this->assertSame($reservedAt->toDateTimeString(), $fresh->reserved_at->toDateTimeString());
        $this->assertSame('فعال', $fresh->service_status);
        $this->assertSame('ملاحظة تشغيلية', $fresh->notes);
        $this->assertSame('#1a5276', $fresh->row_color);
    }

    public function test_a_rerun_does_not_change_queue_order(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        foreach ([3, 1, 2] as $order) {
            $account = StarlinkAccount::createWithNumber(['account_number' => '50'.$order]);
            $account->forceFill([
                'device_type' => 'standard', 'intake_party_id' => $party->id, 'allocation_order' => $order,
            ])->save();
        }

        $first = new IntakePartyConsolidationService;
        $first->applyMapping($first->resolveMapping()['mapping']);
        $classificationId = (int) $party->fresh()->classification_id;
        $after = $this->queue('classification_id', $classificationId, 'standard');

        $second = new IntakePartyConsolidationService;
        $second->applyMapping($second->resolveMapping()['mapping']);

        $this->assertSame($after, $this->queue('classification_id', $classificationId, 'standard'));
        $this->assertSame(1, Classification::query()->count());
    }

    // ---- the verifier -----------------------------------------------------

    public function test_the_verifier_passes_after_a_clean_consolidation(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);
        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        $this->assertSame(0, Artisan::call('classifications:verify-intake-consolidation'));
    }

    public function test_the_verifier_detects_a_relation_left_behind(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $sender = IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id, 'is_active' => true,
        ]);
        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        // Simulate a row the consolidation missed.
        DB::table('intake_senders')->where('id', $sender->id)->update(['classification_id' => null]);

        $exit = Artisan::call('classifications:verify-intake-consolidation', ['--json' => true]);
        $report = json_decode(substr(Artisan::output(), (int) strpos(Artisan::output(), '{')), true);

        $this->assertNotSame(0, $exit);
        $this->assertSame(1, $report['relations']['senders']['rows_without_classification']);
    }

    public function test_the_verifier_detects_an_unmapped_party(): void
    {
        IntakeParty::create(['name' => 'شركة الشام']);

        // Never consolidated.
        $this->assertNotSame(0, Artisan::call('classifications:verify-intake-consolidation'));
    }

    public function test_the_verifier_writes_nothing(): void
    {
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $service = new IntakePartyConsolidationService;
        $service->applyMapping($service->resolveMapping()['mapping']);

        $snapshot = $this->fingerprint();
        Artisan::call('classifications:verify-intake-consolidation');

        $this->assertSame($snapshot, $this->fingerprint());
    }

    /** @return list<int> ordered account ids for one bucket and device type */
    private function queue(string $column, int $id, string $device): array
    {
        return DB::table('starlink_accounts')
            ->where($column, $id)
            ->where('device_type', $device)
            ->whereNotNull('allocation_order')
            ->orderBy('allocation_order')->orderBy('id')
            ->pluck('id')->map(fn ($v): int => (int) $v)->all();
    }

    /** @return array<string,string> */
    private function fingerprint(): array
    {
        $out = [];
        foreach (['classifications', 'intake_parties', 'intake_senders', 'starlink_accounts'] as $table) {
            $rows = DB::table($table)->orderBy('id')->get();
            $out[$table] = count($rows).':'.md5((string) json_encode($rows));
        }

        return $out;
    }
}
