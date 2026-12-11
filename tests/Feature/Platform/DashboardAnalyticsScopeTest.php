<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\SeedsOperationalAnalytics;
use Tests\TestCase;

/**
 * Who sees which numbers.
 *
 * A dashboard aggregate is a read: a count over rows somebody may not open is
 * those rows, leaked one digit at a time. Every section is bounded by the
 * authority behind its own page, and each test here plants data OUTSIDE the
 * caller's scope that would change an exact number if it leaked.
 *
 * Fixture: Classification A (entities A1, A2, A3) and Classification B (B1).
 * A holds 3 accounts and 4 requests; B holds 5 accounts and 6 requests — every
 * B figure is different from every A figure, so a leak cannot hide in a sum.
 */
final class DashboardAnalyticsScopeTest extends TestCase
{
    use RefreshDatabase;
    use SeedsOperationalAnalytics;

    private Classification $a;

    private Classification $b;

    private Entity $a1;

    private Entity $a2;

    private Entity $a3;

    private Entity $b1;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-09-20 12:00:00'));

        $this->a = $this->classification('شركة الشام');
        $this->b = $this->classification('شركة الجنوب');
        $this->a1 = $this->entityIn($this->a, 'فرع أ١');
        $this->a2 = $this->entityIn($this->a, 'فرع أ٢');
        $this->a3 = $this->entityIn($this->a, 'فرع أ٣');
        $this->b1 = $this->entityIn($this->b, 'فرع ب١');

        $this->account('1300', $this->a1, 'فعال');
        $this->account('1301', $this->a2, 'إيقاف مؤقت');
        $this->account('1302', $this->a3, 'فعال');
        foreach (['2300', '2301', '2302', '2303', '2304'] as $n) {
            $this->account($n, $this->b1, 'إيقاف مؤقت');
        }

        $this->request('device_stop', $this->a1, 'done', ['identifier_value' => '1300']);
        $this->request('fault', $this->a2, 'done', ['identifier_value' => '1301']);
        $this->request('fault', $this->a3, 'pending', ['identifier_value' => '1302']);
        $this->request('device_stop', $this->a1, 'pending', ['identifier_value' => '1300', 'approval_status' => IntakeSubmission::APPROVAL_PENDING, 'approval_requested_at' => '2026-09-19 12:00:00']);
        foreach (['2300', '2301', '2302', '2303'] as $n) {
            $this->request('device_stop', $this->b1, 'done', ['identifier_value' => $n]);
        }
        $this->request('fault', $this->b1, 'pending', ['identifier_value' => '2304']);
        $this->request('device_stop', $this->b1, 'pending', ['identifier_value' => '2304', 'approval_status' => IntakeSubmission::APPROVAL_PENDING, 'approval_requested_at' => '2026-09-10 12:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- K: the administrator sees the whole estate -----------------------------------

    public function test_an_administrator_sees_every_classification(): void
    {
        $data = $this->analyticsFor($this->admin())->assertOk()->json();

        $this->assertSame('global', $data['scope']['kind']);
        $this->assertSame(8, $data['inventory']['total']);
        $this->assertSame(6, $data['operations']['total']);
        $this->assertSame(4, $data['requests']['outcomes']['open_now']);
        $this->assertSame(2, $data['approvals']['pending_now']);
        $this->assertSame(['inventory', 'operations', 'requests', 'approvals', 'activations', 'breakdowns', 'health'], $data['sections']);
        $rows = collect($data['breakdowns']['by_classification'])->keyBy('name');
        $this->assertSame(['accounts' => 3, 'active' => 2, 'suspended' => 1], array_intersect_key($rows['شركة الشام'], ['accounts' => 0, 'active' => 0, 'suspended' => 0]));
        $this->assertSame(4, $rows['شركة الجنوب']['done']);
    }

    // ---- H: a Supervisor sees their one Classification --------------------------------

    public function test_a_supervisor_sees_only_their_classification_in_every_aggregate(): void
    {
        $data = $this->analyticsFor($this->supervisorOf($this->a))->assertOk()->json();

        $this->assertSame('classification', $data['scope']['kind']);
        $this->assertSame([['id' => $this->a->id, 'name' => 'شركة الشام']], $data['scope']['classifications']);
        $this->assertSame(3, $data['inventory']['total']);
        $this->assertSame(1, $data['inventory']['suspended_now']);
        $this->assertSame(2, $data['operations']['total']);
        $this->assertSame(1, $data['operations']['operations']['device_stop']['count']);
        $this->assertSame(2, $data['requests']['outcomes']['open_now']);
        $this->assertSame(1, $data['approvals']['pending_now']);
        $this->assertEquals(24.0, $data['approvals']['oldest_pending_hours']);
        foreach (['activations', 'finance', 'health'] as $section) {
            $this->assertArrayNotHasKey($section, $data);
        }
        $this->assertArrayNotHasKey('by_classification', $data['breakdowns'] ?? []);
        $this->assertStringNotContainsString('شركة الجنوب', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('فرع ب١', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_package_split_counts_only_the_accounts_in_scope(): void
    {
        StarlinkAccount::query()->where('account_number', '1300')->update(['financial_value_amount' => '65.00']);
        StarlinkAccount::query()->where('account_number', '1301')->update(['financial_value_amount' => '130.00']);
        // Classification B's five, every one priced: a leak moves every bucket.
        StarlinkAccount::query()->whereIn('account_number', ['2300', '2301', '2302'])->update(['financial_value_amount' => '65.00']);
        StarlinkAccount::query()->whereIn('account_number', ['2303', '2304'])->update(['financial_value_amount' => '130.00']);

        $this->assertSame(
            ['100gb' => 1, 'unlimited' => 1, 'unknown' => 1],
            $this->analyticsFor($this->supervisorOf($this->a))->json('inventory.by_package'),
        );
        $this->assertSame(
            ['100gb' => 4, 'unlimited' => 3, 'unknown' => 1],
            $this->analyticsFor($this->admin())->json('inventory.by_package'),
        );
    }

    /**
     * A Supervisor is exactly one Classification, whatever else they hold.
     *
     * This asserted the opposite until 2026-09-25 — "the Operator assignment
     * widens the request numbers" — because the resolver unioned a Supervisor's
     * Classification with any Operator assignment beside it. The owner ruled
     * that out: multi-Classification is an Operator's shape only, and a
     * Supervisor must not become a multi-Classification viewer through a second
     * row. The Supervisor identity now wins, and the Operator assignment itself
     * is left untouched.
     *
     * The strong form of the check: the whole response is IDENTICAL before and
     * after the assignment, even with fresh work — including a conversion this
     * very person made as an Operator — landing in the other Classification.
     */
    public function test_a_supervisor_with_an_operator_assignment_elsewhere_still_sees_only_their_classification(): void
    {
        $supervisor = $this->supervisorOf($this->a);
        $alone = $this->analyticsFor($supervisor)->assertOk()->json();

        $this->operatorOf([$this->b], $supervisor);
        $workInB = $this->request('fault', $this->b1, 'done', ['identifier_value' => '2304']);
        $this->conversion($workInB, 'fault', 'stopped_device_reactivation', '2026-09-08 10:00:00', $supervisor);

        $both = $this->analyticsFor($supervisor->fresh())->assertOk()->json();

        $this->assertSame($alone, $both, 'an Operator assignment changed what a Supervisor\'s dashboard covers');
        $this->assertSame('classification', $both['scope']['kind']);
        $this->assertSame([['id' => $this->a->id, 'name' => 'شركة الشام']], $both['scope']['classifications']);
        $this->assertSame(2, $both['operations']['total']);
        $this->assertSame(2, $both['requests']['outcomes']['open_now']);
        $this->assertSame(4, $both['requests']['outcomes']['filed']);
        $this->assertSame(0, $both['requests']['conversions']['total']);
        $this->assertNull($both['requests']['conversions']['by_you']);
        $this->assertSame(1, $both['approvals']['pending_now'], 'approvals stay the one supervised Classification');
        $this->assertSame(3, $both['inventory']['total']);
        $this->assertArrayNotHasKey('by_classification', $both['breakdowns'] ?? []);
        $json = json_encode($both, JSON_UNESCAPED_UNICODE);
        foreach (['شركة الجنوب', 'فرع ب١', '2304'] as $foreign) {
            $this->assertStringNotContainsString($foreign, $json);
        }
        // Analytics precedence only: the assignment itself is exactly as it was.
        $this->assertTrue(DB::table('intake_operator_party')->where('classification_id', $this->b->id)->exists());
    }

    public function test_a_classification_with_no_data_is_all_zeros(): void
    {
        $empty = $this->classification('تصنيف فارغ');
        $this->entityIn($empty, 'فرع فارغ');

        $data = $this->analyticsFor($this->supervisorOf($empty))->assertOk()->json();

        $this->assertSame(0, $data['inventory']['total']);
        $this->assertSame(0, $data['inventory']['active_now']);
        $this->assertSame(0, $data['operations']['total']);
        $this->assertSame(0, $data['requests']['outcomes']['open_now']);
        $this->assertSame(0, $data['approvals']['pending_now']);
        $this->assertNull($data['approvals']['oldest_pending_hours']);
        $this->assertNull($data['requests']['performance']['lead_time']['median_hours']);
        $this->assertCount(20, $data['operations']['trend']);
    }

    // ---- I: an Operator sees their assigned Classifications ----------------------------

    public function test_an_operator_sees_only_their_assigned_classification(): void
    {
        // An Operator assignment confers no account visibility. This person's
        // platform role gives them none either, so there is no inventory.
        $person = $this->person(User::ROLE_EMPLOYEE);
        $person->forceFill(['account_scope_mode' => 'restricted'])->save();

        $data = $this->analyticsFor($this->operatorOf([$this->a], $person->fresh()))->assertOk()->json();

        $this->assertSame('classifications', $data['scope']['kind']);
        $this->assertSame(2, $data['operations']['total']);
        $this->assertSame(2, $data['requests']['outcomes']['open_now']);
        $this->assertArrayNotHasKey('inventory', $data);
        $this->assertArrayNotHasKey('approvals', $data);
        $this->assertArrayNotHasKey('by_classification', $data['breakdowns'] ?? []);
    }

    public function test_an_operator_of_several_classifications_gets_their_aggregate_and_a_breakdown(): void
    {
        $operator = $this->operatorOf([$this->a, $this->b]);
        $other = $this->operatorOf([$this->a]);
        $converted = $this->request('fault', $this->a1, 'pending', ['identifier_value' => '1300']);
        $this->conversion($converted, 'fault', 'device_stop', '2026-09-08 10:00:00', $operator);
        $this->conversion($this->request('fault', $this->a1, 'pending'), 'fault', 'device_temporary_stop', '2026-09-09 10:00:00', $other);

        $data = $this->analyticsFor($operator)->json();

        $this->assertSame(6, $data['operations']['total']);
        $this->assertSame(2, $data['requests']['conversions']['total']);
        $this->assertSame(1, $data['requests']['conversions']['by_you']);
        $names = collect($data['breakdowns']['by_classification'])->pluck('name')->sort()->values()->all();
        $this->assertSame(['شركة الجنوب', 'شركة الشام'], $names);
    }

    public function test_a_revoked_operator_assignment_stops_counting_immediately(): void
    {
        $operator = $this->operatorOf([$this->a, $this->b]);
        DB::table('intake_operator_party')->where('classification_id', $this->b->id)->delete();

        $this->assertSame(2, $this->analyticsFor($operator)->json('operations.total'));
    }

    // ---- J: a Sender sees their own requests and their Entities' accounts ------------

    public function test_a_sender_sees_their_own_requests_and_the_accounts_of_all_their_entities(): void
    {
        $sender = $this->senderOf([$this->a1, $this->a2]);
        $neighbour = $this->senderOf([$this->a1]);
        $this->request('fault', $this->a1, 'done', ['created_by_user_id' => $sender->id, 'identifier_value' => '1300']);
        $this->request('device_stop', $this->a1, 'pending', ['created_by_user_id' => $sender->id, 'identifier_value' => '1300']);
        $this->request('fault', $this->a1, 'done', ['created_by_user_id' => $neighbour->id, 'identifier_value' => '1300']);

        $data = $this->analyticsFor($sender)->assertOk()->json();

        $this->assertSame('own', $data['scope']['kind']);
        $this->assertSame(1, $data['operations']['total']);
        $this->assertSame(1, $data['requests']['outcomes']['open_now']);
        $this->assertSame(2, $data['requests']['outcomes']['filed']);
        // Both their Entities' accounts, not A3 in the same Classification, not B.
        $this->assertSame(2, $data['inventory']['total']);
        foreach (['approvals', 'activations', 'finance', 'health'] as $section) {
            $this->assertArrayNotHasKey($section, $data);
        }
        $this->assertStringNotContainsString('فرع أ٣', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_senders_legacy_telegram_request_is_theirs_by_exact_chat(): void
    {
        $sender = $this->senderOf([$this->a1]);
        $sender->forceFill(['telegram_chat_id' => '555777', 'telegram_linked_at' => now()])->save();
        $this->request('fault', $this->a1, 'done', ['created_by_user_id' => null, 'sender_telegram_id' => '555777']);
        // An unlinked web row stores '' and must not match every such sender.
        $this->request('fault', $this->a1, 'done', ['created_by_user_id' => null, 'sender_telegram_id' => '']);

        $this->assertSame(1, $this->analyticsFor($sender->fresh())->json('operations.total'));
    }

    // ---- Billing, Finance, and everybody else -------------------------------------------

    public function test_billing_sees_activation_processing_and_nothing_else(): void
    {
        $this->activationJob($this->b1, 'activated', '2026-09-05 10:00:00');

        $data = $this->analyticsFor($this->billingUser())->assertOk()->json();

        $this->assertSame(['activations'], $data['sections']);
        $this->assertSame(1, $data['activations']['activated']);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        foreach (['شركة الشام', 'شركة الجنوب', 'فرع'] as $name) {
            $this->assertStringNotContainsString($name, $json);
        }
    }

    public function test_finance_sees_the_supplier_ledger_and_nothing_else(): void
    {
        $data = $this->analyticsFor($this->financeUser())->assertOk()->json();

        $this->assertSame(['finance'], $data['sections']);
        $this->assertSame('finance', $data['scope']['kind']);
    }

    public function test_an_employee_with_no_scope_gets_an_empty_dashboard_not_an_error(): void
    {
        $employee = $this->person(User::ROLE_EMPLOYEE);
        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();

        $data = $this->analyticsFor($employee->fresh())->assertOk()->json();

        $this->assertSame([], $data['sections']);
        $this->assertSame('none', $data['scope']['kind']);
    }

    public function test_a_restricted_employee_sees_the_accounts_of_their_grants_only(): void
    {
        $employee = $this->person(User::ROLE_EMPLOYEE);
        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $employee->id, 'scope_key' => 'e:'.$this->b1->id, 'entity_id' => $this->b1->id, 'granted_at' => now()])->save();

        $data = $this->analyticsFor($employee->fresh())->json();

        $this->assertSame(['inventory'], $data['sections']);
        $this->assertSame(5, $data['inventory']['total']);
    }

    public function test_a_named_ledger_grant_adds_the_finance_section_to_an_administrator(): void
    {
        $admin = $this->admin();
        $this->allow($admin, PlatformPermissionService::PROVIDER_BILLING_VIEW);

        $this->assertContains('finance', $this->analyticsFor($admin->fresh())->json('sections'));
    }

    // ---- health ----------------------------------------------------------------------------

    public function test_health_names_classifications_without_a_usable_group_or_operator(): void
    {
        $this->group($this->a, '-100111', true);
        $this->group($this->b, '-100222', false);
        $c = $this->classification('بلا مجموعة');
        $d = $this->classification('معرف خاطئ');
        $this->group($d, 'not-a-chat', true);
        $this->operatorOf([$this->a]);

        $health = $this->analyticsFor($this->admin())->json('health');

        $this->assertSame(4, $health['classifications_active']);
        $this->assertSame(1, $health['classifications_with_group']);
        $this->assertSame(3, $health['classifications_without_group']);
        $reasons = collect($health['classifications_without_group_list'])->pluck('reason', 'name')->all();
        $this->assertSame(['inactive', 'missing', 'invalid_chat_id'], [$reasons['شركة الجنوب'], $reasons[$c->name], $reasons[$d->name]]);
        $this->assertArrayNotHasKey('شركة الشام', $reasons);
        $this->assertSame(3, $health['classifications_without_operator']);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_classifications(): void
    {
        $admin = $this->admin();
        // Every relation the page eager-loads already has a row, so the second
        // measurement differs from the first ONLY in how many there are.
        $this->group($this->a, '-100111', true);
        $this->operatorOf([$this->a]);
        $this->activationJob($this->a1, 'activated', '2026-09-05 10:00:00');
        $this->conversion($this->request('fault', $this->a1, 'done'), 'fault', 'device_stop', '2026-09-04 10:00:00');
        $this->analyticsFor($admin)->assertOk();
        $small = $this->queriesFor($admin);

        foreach (range(1, 10) as $i) {
            $classification = $this->classification('إضافي '.$i);
            $entity = $this->entityIn($classification, 'فرع إضافي '.$i);
            $this->group($classification, '-10090'.$i, true);
            $this->operatorOf([$classification]);
            $this->account('9'.$i.'00', $entity, 'فعال');
            $this->request('device_stop', $entity, 'done', ['identifier_value' => '9'.$i.'00']);
        }
        $large = $this->queriesFor($admin);

        $this->assertSame($small, $large, 'a per-classification query crept in');
    }

    private function queriesFor(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->analyticsFor($user)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function group(Classification $classification, string $chatId, bool $active): void
    {
        $group = IntakeGroup::create(['name' => 'مجموعة '.$classification->id, 'telegram_chat_id' => $chatId, 'is_active' => $active]);
        $classification->forceFill(['intake_group_id' => $group->id])->save();
    }
}
