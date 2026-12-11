<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Analytics\RequestOperationDrilldown;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\SeedsOperationalAnalytics;
use Tests\TestCase;

/**
 * The rows behind an operation card.
 *
 * The one rule every test here is a case of: the drill-down is the card's own
 * query. For one person, one type and one period, the card's count and the
 * page's row total are the same number, and nothing in the URL can move the
 * boundary those rows are drawn from.
 *
 * Fixture: Classification A (entities A1, A2) and B (B1). Every B figure
 * differs from every A figure, so a leak cannot hide in a total.
 */
final class DashboardOperationDrilldownTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOperationalAnalytics;

    private Classification $a;

    private Classification $b;

    private Entity $a1;

    private Entity $a2;

    private Entity $b1;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-09-20 12:00:00'));

        $this->a = $this->classification('شركة الشام');
        $this->b = $this->classification('شركة الجنوب');
        $this->a1 = $this->entityIn($this->a, 'فرع أ١');
        $this->a2 = $this->entityIn($this->a, 'فرع أ٢');
        $this->b1 = $this->entityIn($this->b, 'فرع ب١');

        // A: three stops on two devices, one fault.
        $this->request('device_stop', $this->a1, 'done', ['identifier_value' => '1300', 'status_updated_at' => '2026-09-03 10:00:00']);
        $this->request('device_stop', $this->a1, 'done', ['identifier_value' => '1300', 'status_updated_at' => '2026-09-08 10:00:00']);
        $this->request('device_stop', $this->a2, 'done', ['identifier_value' => '1301', 'status_updated_at' => '2026-09-06 10:00:00']);
        $this->request('fault', $this->a2, 'done', ['identifier_value' => '1301']);
        // B: five stops on five devices.
        foreach (['2300', '2301', '2302', '2303', '2304'] as $n) {
            $this->request('device_stop', $this->b1, 'done', ['identifier_value' => $n]);
        }
        // Never operations: not done, still open, refused, outside the period, deleted.
        $this->request('device_stop', $this->a1, 'not_done', ['identifier_value' => '1302']);
        $this->request('device_stop', $this->a1, 'pending', ['identifier_value' => '1303']);
        $this->request('device_stop', $this->a1, 'not_done', ['identifier_value' => '1304', 'approval_status' => IntakeSubmission::APPROVAL_REJECTED, 'status_updated_at' => null, 'rejected_at' => '2026-09-05 10:00:00']);
        $this->request('device_stop', $this->a1, 'done', ['identifier_value' => '1305', 'status_updated_at' => '2026-08-31 23:59:59']);
        $this->request('device_stop', $this->a1, 'done', ['identifier_value' => '1306', 'deleted_at' => '2026-09-06 10:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- one truth ------------------------------------------------------------------

    public function test_the_card_count_equals_the_row_total_for_every_viewer_and_type(): void
    {
        $viewers = [
            'admin' => $this->admin(),
            'supervisor A' => $this->supervisorOf($this->a),
            'operator A+B' => $this->operatorOf([$this->a, $this->b]),
            'operator B' => $this->operatorOf([$this->b]),
        ];

        foreach ($viewers as $label => $viewer) {
            $card = $this->analyticsFor($viewer)->assertOk()->json('operations.operations');
            foreach (['new_activation', 'device_stop', 'device_temporary_stop', 'stopped_device_reactivation', 'fault', 'password_change'] as $type) {
                $page = $this->drilldown($viewer, $type)->assertOk();
                $this->assertSame($card[$type]['count'], $page->json('total'), "{$label} / {$type}: count");
                $this->assertSame($card[$type]['count'], $page->json('meta.total'), "{$label} / {$type}: meta");
                $this->assertSame($card[$type]['devices'], $page->json('devices'), "{$label} / {$type}: devices");
            }
        }

        // The figures themselves, so the equalities above are not 0 = 0.
        $this->assertSame(3, $this->drilldown($viewers['supervisor A'], 'device_stop')->json('total'));
        $this->assertSame(2, $this->drilldown($viewers['supervisor A'], 'device_stop')->json('devices'));
        $this->assertSame(8, $this->drilldown($viewers['admin'], 'device_stop')->json('total'));
        $this->assertSame(5, $this->drilldown($viewers['operator B'], 'device_stop')->json('total'));
    }

    public function test_the_rows_are_the_period_s_completions_newest_first(): void
    {
        $rows = $this->drilldown($this->supervisorOf($this->a), 'device_stop')->json('items');

        $this->assertSame(['1300', '1301', '1300'], array_column($rows, 'identifier_value'));
        $this->assertSame(
            ['2026-09-08T10:00:00+00:00', '2026-09-06T10:00:00+00:00', '2026-09-03T10:00:00+00:00'],
            array_column($rows, 'completed_at'),
        );
        $this->assertSame(['تم إيقاف الجهاز'], array_values(array_unique(array_column($rows, 'final_state'))));
    }

    public function test_the_period_is_the_dashboard_s(): void
    {
        $admin = $this->admin();

        $previous = $this->drilldown($admin, 'device_stop', 'previous_month')->assertOk();
        $this->assertSame(1, $previous->json('total'));
        $this->assertSame('1305', $previous->json('items.0.identifier_value'));
        $this->assertSame('previous_month', $previous->json('period.key'));
        $this->assertSame(
            $this->analyticsFor($admin, 'previous_month')->json('operations.operations.device_stop.count'),
            $previous->json('total'),
        );
    }

    public function test_pages_are_server_side_and_stable(): void
    {
        $admin = $this->admin();
        foreach (range(1, 30) as $i) {
            $this->request('password_change', $this->a1, 'done', ['identifier_value' => (string) (1400 + $i), 'status_updated_at' => '2026-09-10 10:00:00']);
        }

        $first = $this->drilldown($admin, 'password_change')->assertOk();
        $second = $this->drilldown($admin, 'password_change', page: 2)->assertOk();

        $this->assertSame(30, $first->json('total'));
        $this->assertSame(2, $first->json('meta.last_page'));
        $this->assertCount(RequestOperationDrilldown::PER_PAGE, $first->json('items'));
        $this->assertCount(30 - RequestOperationDrilldown::PER_PAGE, $second->json('items'));
        $all = array_merge(array_column($first->json('items'), 'reference'), array_column($second->json('items'), 'reference'));
        $this->assertCount(30, array_unique($all), 'one completion time, and still no row twice');
    }

    // ---- the boundary cannot be moved from the URL -------------------------------------

    public function test_a_crafted_query_never_widens_the_scope(): void
    {
        $supervisor = $this->supervisorOf($this->a);
        $this->signInVerified($supervisor);

        $crafted = $this->getJson('/api/platform/dashboard/operations?type=device_stop'
            .'&classification_id='.$this->b->id.'&classification_ids[]='.$this->b->id
            .'&entity_id='.$this->b1->id.'&view=admin_overview&scope=global&user_id=1&global=1')
            ->assertOk();

        $this->assertSame(3, $crafted->json('total'));
        $this->assertSame('classification', $crafted->json('scope.kind'));
        $this->assertStringNotContainsString('فرع ب١', (string) $crafted->getContent());
        $this->assertStringNotContainsString('2300', (string) $crafted->getContent());
    }

    public function test_the_type_is_a_closed_list(): void
    {
        $admin = $this->admin();
        $this->signInVerified($admin);

        foreach (['', 'device_stop OR 1=1', 'unknown', 'DEVICE_STOP'] as $type) {
            $this->getJson('/api/platform/dashboard/operations?type='.urlencode($type))
                ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        }
        $this->getJson('/api/platform/dashboard/operations')
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->getJson('/api/platform/dashboard/operations?type=device_stop&period=forever')
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        // The control: a real type answers.
        $this->getJson('/api/platform/dashboard/operations?type=device_stop')->assertOk();
    }

    public function test_a_person_without_the_operations_section_is_refused(): void
    {
        foreach ([$this->billingUser(), $this->financeUser(), $this->person(User::ROLE_EMPLOYEE)] as $person) {
            $this->assertArrayNotHasKey('operations', $this->analyticsFor($person)->json());
            $this->drilldown($person, 'device_stop')->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        }
        // The control: somebody with the section gets rows.
        $this->drilldown($this->admin(), 'device_stop')->assertOk();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/api/platform/dashboard/operations?type=device_stop')->assertStatus(401);
    }

    // ---- what a row says ---------------------------------------------------------------

    public function test_the_executor_is_the_recorded_actor_and_never_the_owner(): void
    {
        $admin = $this->admin();
        $doer = $this->person(User::ROLE_EMPLOYEE);
        $doer->forceFill(['name' => 'منفذ فعلي'])->save();
        $owner = $this->operatorOf([$this->a]);
        $owner->forceFill(['name' => 'المالك'])->save();
        $ownerOperator = IntakeOperator::query()->where('user_id', $owner->id)->sole();

        $this->request('password_change', $this->a1, 'done', ['identifier_value' => '1500', 'status_updated_by_user_id' => $doer->id, 'owner_operator_id' => $ownerOperator->id, 'status_updated_at' => '2026-09-10 10:00:00']);
        $this->request('password_change', $this->a1, 'done', ['identifier_value' => '1501', 'status_updated_by_user_id' => null, 'owner_operator_id' => $ownerOperator->id, 'status_updated_at' => '2026-09-09 10:00:00']);

        $page = $this->drilldown($admin, 'password_change')->assertOk();

        $this->assertTrue($page->json('shows_executor'));
        $this->assertSame(['منفذ فعلي', null], array_column($page->json('items'), 'executor'));
        $this->assertStringNotContainsString('المالك', (string) $page->getContent());
    }

    public function test_a_sender_sees_their_own_operations_and_no_executor(): void
    {
        $sender = $this->senderOf([$this->a1]);
        $doer = $this->person(User::ROLE_EMPLOYEE);
        $doer->forceFill(['name' => 'منفذ فعلي'])->save();
        $this->request('fault', $this->a1, 'done', ['identifier_value' => '1300', 'created_by_user_id' => $sender->id, 'status_updated_by_user_id' => $doer->id]);

        $page = $this->drilldown($sender, 'fault')->assertOk();

        $this->assertSame('own', $page->json('scope.kind'));
        $this->assertSame(1, $page->json('total'), 'their own request, not the other fault in their branch');
        $this->assertFalse($page->json('shows_executor'));
        $this->assertArrayNotHasKey('executor', $page->json('items.0'));
        $this->assertStringNotContainsString('منفذ فعلي', (string) $page->getContent());
        $this->assertSame($this->analyticsFor($sender)->json('operations.operations.fault.count'), $page->json('total'));
    }

    public function test_a_row_carries_the_hierarchy_and_the_activated_account_number(): void
    {
        $admin = $this->admin();
        $account = $this->account('M777', $this->a1, 'فعال');
        $job = $this->activationJob($this->a1, 'activated', '2026-09-07 10:00:00', ['starlink_account_id' => $account->id]);
        $place = DistributionPlace::query()->where('entity_id', $this->a1->id)->sole();
        $job->submission->forceFill(['status' => 'done', 'status_updated_at' => '2026-09-07 10:00:00', 'distribution_place_id' => $place->id])->save();

        $row = $this->drilldown($admin, 'new_activation')->assertOk()->json('items.0');

        $this->assertSame('serial', $row['identifier_type']);
        $this->assertSame('M777', $row['account_number']);
        $this->assertTrue($row['hierarchy_resolved']);
        $this->assertSame('شركة الشام', $row['classification']);
        $this->assertSame('فرع أ١', $row['entity']);
        $this->assertSame('مكان فرع أ١', $row['distribution_place']);
        $stop = $this->drilldown($admin, 'device_stop')->json('items.0');
        $this->assertSame($stop['identifier_value'], $stop['account_number'], 'filed against a number: that number');
        // Filed with no «الجهة الفرعية» — no Place link and no Place text —
        // is the complete structure since 2026-10-20 (the Place is optional
        // metadata): resolved, with no Place. It used to be "two of three
        // links" and flagged as historical text.
        $this->assertTrue($stop['hierarchy_resolved']);
        $this->assertSame('فرع أ١', $stop['entity']);
        $this->assertNull($stop['distribution_place']);
    }

    public function test_a_place_link_that_is_gone_still_reads_as_historical_text(): void
    {
        // The partial case `hierarchySnapshot()` still flags: the request
        // recorded a Place by name and its link is gone. That is not "filed
        // with no Place", and the current structure cannot be shown for it.
        $admin = $this->admin();
        IntakeSubmission::query()->where('command', 'device_stop')->update(['distribution_place' => 'مكان محذوف']);

        $stop = $this->drilldown($admin, 'device_stop')->json('items.0');

        $this->assertFalse($stop['hierarchy_resolved']);
        $this->assertSame('مكان محذوف', $stop['distribution_place']);
    }

    private function drilldown(User $user, string $type, ?string $period = null, ?int $page = null): TestResponse
    {
        $this->signInVerified($user);

        return $this->getJson('/api/platform/dashboard/operations?type='.$type
            .($period === null ? '' : '&period='.$period)
            .($page === null ? '' : '&page='.$page));
    }
}
