<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountListFilters;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * A filter discloses the fields its predicate reads, so a person may supply
 * only the filters their account projection can read (review of #144,
 * 2026-11-14).
 *
 * Two accounts in the reader's own scope are identical in everything the
 * restricted projection shows and differ in everything it hides. A filter on a
 * hidden field must be refused — the same refusal whichever value is asked, on
 * the list, the CSV and the XLSX alike — because any answer that depended on
 * the value would tell the two accounts apart. The sender and the supervisor
 * both hold the explicit export grant, so the export's refusal is the filter's
 * and not the permission's. Controls prove the filters they may read still
 * work, through the same three surfaces.
 */
final class AccountFilterAuthorizationTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const HASH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private Classification $mine;

    private Entity $myEntity;

    protected function setUp(): void
    {
        parent::setUp();
        // The export's six-a-minute limit is a data-egress brake, not the rule
        // under test, and these cases ask it far more than six times.
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->mine = Classification::create(['name' => 'تصنيف الفحص']);
        $this->myEntity = $this->entity($this->mine, 'جهة الفحص');
        $place = $this->place($this->myEntity, 'مكان الفحص');
        $other = $this->entity(Classification::create(['name' => 'تصنيف آخر']), 'جهة أخرى');

        $visible = [
            'type' => 'عادي', 'account_name' => 'عميل', 'service_status' => 'فعال',
            'ownership_type' => 'ملك الجهة', 'payment_due_date' => '2026-11-20', 'payment_date' => '20',
            'notes' => 'ملاحظة', 'is_active' => true,
        ];
        // Same in every restricted field; different in every hidden one.
        $this->accountAt($place, 'M8001', $visible + [
            'origin' => 'import', 'device_type' => 'mini', 'allocation_status' => 'activated',
            'availability_status' => 'available', 'row_color' => '#C00000', 'allocation_order' => 7,
            'pending_classification_name' => 'اسم معلّق سري', 'pending_classification_hash' => self::HASH_A,
            'financial_status' => 'FIN-A',
        ]);
        $this->accountAt($place, 'M8002', $visible + [
            'origin' => 'manual', 'device_type' => 'standard', 'allocation_status' => 'reserved',
            'availability_status' => 'unavailable', 'row_color' => null, 'allocation_order' => null,
            'pending_classification_name' => null, 'pending_classification_hash' => null,
            'financial_status' => 'FIN-B',
        ]);
        $this->activeJob('M8001');
        // In scope and different in what IS visible: the controls' other side.
        $this->accountAt($place, 'M8003', [
            'type' => 'عادي', 'account_name' => 'عميل', 'service_status' => 'إيقاف مؤقت',
            'ownership_type' => 'مؤجر', 'payment_due_date' => '2026-11-25', 'payment_date' => '25',
            'notes' => null, 'is_active' => true, 'allocation_status' => 'activated',
        ]);
        // Out of scope, matching every allowed control.
        $this->accountAt($this->place($other, 'مكان آخر'), 'M8900', $visible + ['allocation_status' => 'activated']);
    }

    /** @return array<string,array{0:string}> */
    public static function restrictedRoles(): array
    {
        return ['sender' => [User::ROLE_SENDER], 'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR]];
    }

    /**
     * Every hidden predicate, with a value that would select M8001 and one that
     * would select M8002.
     *
     * @return array<string,array{0:string,1:string}>
     */
    private static function hiddenFilters(): array
    {
        return [
            'origin' => ['import', 'manual'],
            'device_type' => ['mini', 'standard'],
            'allocation_status' => ['activated', 'reserved'],
            'availability_status' => ['available', 'unavailable'],
            'is_active' => ['1', '0'],
            'has_unresolved_hierarchy' => ['1', '0'],
            'has_row_color' => ['1', '0'],
            'has_active_job' => ['1', '0'],
            'missing_inventory_data' => ['1', '0'],
            'missing_allocation_order' => ['1', '0'],
            'missing_device_type' => ['1', '0'],
            'pending_classification_key' => [self::HASH_A, self::HASH_B],
            'financial_status' => ['FIN-A', 'FIN-B'],
        ];
    }

    #[DataProvider('restrictedRoles')]
    public function test_every_hidden_predicate_is_refused_alike_on_the_list_and_both_exports(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: true));

        foreach (self::hiddenFilters() as $key => [$first, $second]) {
            $answers = [];
            foreach ([$first, $second] as $value) {
                foreach ($this->surfaces() as $surface => [$url, $extra]) {
                    $response = $this->getJson($url.'?'.http_build_query($extra + [$key => $value]));
                    $this->assertSame(422, $response->status(), "{$key}={$value} on {$surface}: not refused");
                    $response->assertJsonPath('code', 'validation_error');
                    $this->assertSame([$key], array_keys($response->json('errors')), "{$key} on {$surface}: not refused by name");
                    $answers[$surface][] = $response->getContent();
                }
            }
            foreach ($answers as $surface => [$a, $b]) {
                $this->assertSame($a, $b, "{$key} on {$surface}: the refusal differs with the hidden value");
            }
        }
    }

    #[DataProvider('restrictedRoles')]
    public function test_an_empty_hidden_value_narrows_nothing(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: false));

        // `prohibited` accepts an empty value; it must then be no predicate at
        // all — `is_active=` used to read as false and narrow to archived rows.
        foreach (['is_active', 'has_active_job'] as $key) {
            $this->assertSame(['M8001', 'M8002', 'M8003'], $this->listed([$key => '']), "{$key}=: narrowed the table");
            $this->assertSame(['M8001', 'M8002', 'M8003'], $this->exported('csv', [$key => '']), "{$key}=: narrowed the CSV");
        }
    }

    /** @return array<string,array{string,string,string}> */
    public static function emptyArrayCases(): array
    {
        $cases = [];
        foreach (self::restrictedRoles() as $roleName => [$role]) {
            foreach (['is_active', 'has_active_job'] as $key) {
                foreach (['list', 'csv', 'xlsx'] as $surface) {
                    $cases["{$roleName}/{$key}/{$surface}"] = [$role, $key, $surface];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('emptyArrayCases')]
    public function test_hidden_empty_array_cannot_become_a_false_predicate(string $role, string $key, string $surface): void
    {
        $this->signInVerified($this->restricted($role, sensitive: false));
        [$url, $extra] = $this->surfaces()[$surface];
        // A GET JSON body preserves [] unlike http_build_query, which omits it.
        // prohibited alone accepts [], but applyFilters casts it to false.
        $this->json('GET', $url, $extra + [$key => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$key]);
    }

    public function test_full_projection_false_filters_still_work_on_every_surface(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grantExport($employee);
        $this->signInVerified($employee);
        StarlinkAccount::where('account_number', 'M8003')->update(['is_active' => false]);

        foreach (['is_active' => ['M8003'], 'has_active_job' => ['M8002', 'M8003', 'M8900']] as $key => $expected) {
            foreach ([false, 0, '0'] as $value) {
                foreach ($this->surfaces() as $surface => [$url, $extra]) {
                    $response = $this->json('GET', $url, $extra + [$key => $value])->assertOk();
                    $actual = $surface === 'list'
                        ? array_column($response->json('items'), 'account_number')
                        : $this->exportNumbers($surface, $response->streamedContent());
                    sort($actual);
                    $this->assertSame($expected, $actual, "{$key} on {$surface}");
                }
            }
        }
    }

    #[DataProvider('restrictedRoles')]
    public function test_hidden_null_is_a_noop_in_json_on_every_surface(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: false));
        foreach (['is_active', 'has_active_job'] as $key) {
            foreach ($this->surfaces() as $surface => [$url, $extra]) {
                $response = $this->json('GET', $url, $extra + [$key => null])->assertOk();
                $actual = $surface === 'list'
                    ? array_column($response->json('items'), 'account_number')
                    : $this->exportNumbers($surface, $response->streamedContent());
                sort($actual);
                $this->assertSame(['M8001', 'M8002', 'M8003'], $actual, "{$key} null on {$surface}");
            }
        }
    }

    #[DataProvider('restrictedRoles')]
    public function test_the_filters_they_can_read_still_work_on_every_surface(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: true));

        foreach ([
            ['ownership_type' => 'ملك الجهة'],
            ['payment_due_date' => '2026-11-20'],
            ['payment_date' => '20'],
            ['service_status' => 'فعال'],
            ['has_notes' => '1'],
            ['entity_id' => (string) $this->myEntity->id, 'service_status' => 'فعال'],
        ] as $query) {
            $label = (string) json_encode($query, JSON_UNESCAPED_UNICODE);
            $this->assertSame(['M8001', 'M8002'], $this->listed($query), "{$label}: list");
            $this->assertSame(['M8001', 'M8002'], $this->exported('csv', $query), "{$label}: CSV");
            $this->assertSame(['M8001', 'M8002'], $this->exported('xlsx', $query), "{$label}: XLSX");
        }
        $this->assertSame(['M8003'], $this->listed(['ownership_type' => 'مؤجر']));
        $this->assertSame(['M8003'], $this->exported('xlsx', ['ownership_type' => 'مؤجر']));

        // Paging keeps the same membership: two pages of one row, then the file.
        $first = $this->getJson('/api/accounts/starlink-accounts?'.http_build_query(['service_status' => 'فعال', 'per_page' => 10]))->assertOk();
        $this->assertSame([2, 1], [$first->json('meta.total'), $first->json('meta.last_page')]);
    }

    #[DataProvider('restrictedRoles')]
    public function test_options_offer_only_their_own_values_and_filters(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: true));
        $options = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk();

        $this->assertSame(['مؤجر', 'ملك الجهة'], $options->json('ownership_types'));
        $this->assertSame(['2026-11-20', '2026-11-25'], $options->json('payment_due_dates'));
        $this->assertSame(['20', '25'], $options->json('payment_dates'));
        // Their projection carries no financial field, whatever grant they hold.
        $this->assertSame([], $options->json('financial_statuses'));
        $this->assertSame([], $options->json('origins'));

        $filters = $options->json('filters');
        foreach (array_keys(self::hiddenFilters()) as $hidden) {
            $this->assertNotContains($hidden, $filters, "{$hidden} offered to a restricted reader");
        }
        foreach (['search', 'classification_id', 'entity_id', 'distribution_place_id', 'commercial_plan_id', 'service_status', 'type', 'has_notes', 'missing_classification', 'ownership_type', 'payment_due_date', 'payment_date'] as $allowed) {
            $this->assertContains($allowed, $filters, "{$allowed} withheld from a restricted reader");
        }
    }

    #[DataProvider('restrictedRoles')]
    public function test_they_cannot_order_by_a_hidden_column_or_search_a_hidden_name(string $role): void
    {
        $this->signInVerified($this->restricted($role, sensitive: true));

        foreach (['origin', 'device_type', 'created_at', 'financial_status', 'financial_value'] as $sort) {
            $this->getJson('/api/accounts/starlink-accounts?sort='.$sort)->assertStatus(422)->assertJsonValidationErrors(['sort']);
        }
        $this->getJson('/api/accounts/starlink-accounts?sort=ownership_type')->assertOk();
        $this->assertNotContains('origin', $this->getJson('/api/accounts/starlink-accounts/filters')->json('sortable_columns'));

        // The pending import name is in no restricted field: searching it must
        // not single out the row that carries it.
        $this->assertSame([], $this->listed(['search' => 'معلّق سري']));
        $this->assertSame([], $this->exported('csv', ['search' => 'معلّق سري']));
        $this->assertSame(['M8001', 'M8002', 'M8003'], $this->listed(['search' => 'عميل']), 'search lost a visible field');
    }

    public function test_the_full_projection_keeps_every_non_sensitive_filter_and_needs_the_grant_for_money(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grantExport($employee);
        $this->signInVerified($employee);

        // Unchanged for the full projection: hidden-from-restricted is not hidden here.
        $this->assertSame(['M8001'], $this->listed(['origin' => 'import']));
        $this->assertSame(['M8001'], $this->exported('csv', ['origin' => 'import']));
        $this->assertSame(['M8001'], $this->listed(['pending_classification_key' => self::HASH_A]));
        $this->assertSame(['M8001'], $this->listed(['has_active_job' => '1']));
        $this->assertSame(['M8002', 'M8003', 'M8900'], $this->listed(['has_active_job' => '0']), 'an employee sees the whole estate');
        $this->assertSame(['M8001'], $this->listed(['search' => 'معلّق سري']));
        $this->getJson('/api/accounts/starlink-accounts?sort=origin')->assertOk();

        // Without sensitive-view the money filter is refused by name; it used
        // to be skipped, which answered every row in scope.
        $this->getJson('/api/accounts/starlink-accounts?financial_status=FIN-A')->assertStatus(422)->assertJsonValidationErrors(['financial_status']);
        $this->getJson('/api/accounts/starlink-accounts-export?format=csv&financial_status=FIN-A')->assertStatus(422)->assertJsonValidationErrors(['financial_status']);
        $this->assertNotContains('financial_status', $this->getJson('/api/accounts/starlink-accounts/filters')->json('filters'));

        $this->grantSensitive($employee);
        $this->signInVerified($employee->fresh());
        $this->assertSame(['M8001'], $this->listed(['financial_status' => 'FIN-A']));
        $this->assertSame(['M8001'], $this->exported('xlsx', ['financial_status' => 'FIN-A']));
        $this->assertContains('financial_status', $this->getJson('/api/accounts/starlink-accounts/filters')->json('filters'));
    }

    public function test_every_filter_names_the_fields_it_reads(): void
    {
        // A filter added to the rules without a READS entry would be offered to
        // everybody; one in READS without a rule would never be validated.
        $rules = app(AccountListFilters::class)->rulesFor(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]));
        $this->assertEqualsCanonicalizing(array_keys(AccountListFilters::READS), array_values(array_diff(array_keys($rules), ['search'])));
    }

    /** @return array<string,array{0:string,1:array<string,string>}> */
    private function surfaces(): array
    {
        return [
            'list' => ['/api/accounts/starlink-accounts', []],
            'csv' => ['/api/accounts/starlink-accounts-export', ['format' => 'csv']],
            'xlsx' => ['/api/accounts/starlink-accounts-export', ['format' => 'xlsx']],
        ];
    }

    /**
     * @param  array<string,string>  $query
     * @return list<string>
     */
    private function listed(array $query): array
    {
        $items = $this->getJson('/api/accounts/starlink-accounts?'.http_build_query($query + ['per_page' => 100]))->assertOk()->json('items');
        $numbers = array_map(fn (array $item): string => (string) $item['account_number'], $items);
        sort($numbers);

        return $numbers;
    }

    /**
     * @param  array<string,string>  $query
     * @return list<string>
     */
    private function exported(string $format, array $query): array
    {
        $body = $this->get('/api/accounts/starlink-accounts-export?'.http_build_query($query + ['format' => $format]))->assertOk()->streamedContent();

        return $this->exportNumbers($format, $body);
    }

    /** @return list<string> */
    private function exportNumbers(string $format, string $body): array
    {
        if ($format === 'csv') {
            $first = array_map(fn (string $line): string => trim((string) (str_getcsv($line)[0] ?? ''), "'\""), preg_split('/\r\n|\n/', ltrim($body, "\xEF\xBB\xBF")) ?: []);
        } else {
            $path = (string) tempnam(sys_get_temp_dir(), 'acc-xlsx');
            file_put_contents($path, $body);
            $first = array_map(fn (array $row): string => (string) ($row[0] ?? ''), IOFactory::load($path)->getActiveSheet()->toArray());
            @unlink($path);
        }
        $numbers = array_values(array_filter($first, fn (string $cell): bool => preg_match('/^M8\d{3}$/', $cell) === 1));
        sort($numbers);

        return $numbers;
    }

    private function restricted(string $role, bool $sensitive): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_admin' => false])->save();
        $column = User::ROLE_ASSIGNMENT_COLUMN[$role];
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            $column => $column === 'entity_id' ? $this->myEntity->id : $this->mine->id,
            'granted_at' => now(),
        ])->save();
        $this->grantExport($user);
        if ($sensitive) {
            $this->grantSensitive($user);
        }

        return $user->fresh();
    }

    private function grantExport(User $user): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant($user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand);
        $this->assertTrue(
            app(PlatformPermissionService::class)->allows($user->fresh(), PlatformPermissionService::ACCOUNTS_EXPORT),
            'the export grant did not land, so a refused export would prove nothing',
        );
    }

    private function grantSensitive(User $user): void
    {
        DB::table('platform_user_permissions')->insert([
            'user_id' => $user->id,
            'permission_id' => DB::table('platform_permissions')->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id'),
            'effect' => 'allow', 'granted_by_user_id' => $user->id, 'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue(
            app(PlatformPermissionService::class)->allows($user->fresh(), PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW),
            'the sensitive grant did not land, so its refusal would prove nothing',
        );
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    /** A live activation attempt on one account — hidden from the restricted projection. */
    private function activeJob(string $number): void
    {
        $account = StarlinkAccount::query()->where('account_number', $number)->firstOrFail();
        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.substr(md5($number), 0, 5), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => sprintf('4PBA%08d', $account->id),
            'holder_name' => 'عميل', 'device_type' => 'mini', 'sender_telegram_id' => '500',
            'classification_id' => $this->mine->id, 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'classification_id' => $this->mine->id, 'classification_name_snapshot' => $this->mine->name,
            'device_type' => 'mini', 'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => sprintf('4PBA%08d', $account->id), 'customer_name' => 'عميل',
            'entity' => 'جهة الفحص', 'distribution_place' => 'مكان الفحص', 'status' => ActivationStatus::Pending,
        ]);
        $this->assertNotNull($account->fresh()->activeActivationJob, 'the job is not active, so has_active_job would prove nothing');
    }

    /** @param  array<string,mixed>  $attributes */
    private function accountAt(DistributionPlace $place, string $number, array $attributes): void
    {
        StarlinkAccount::createWithNumber(['account_number' => $number])->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            ...$attributes,
        ])->save();
    }
}
