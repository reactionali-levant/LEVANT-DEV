<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * A filtered table and its export are the same rows.
 *
 * The export validated its own, shorter filter list, and Laravel's
 * `validate()` returns only the keys it was given rules for — so a table
 * narrowed by ownership, due date, billing day, origin or an inventory filter
 * downloaded every row in the reader's scope (found 2026-11-14, when the page
 * started offering the ownership and date filters). Both now validate one list.
 */
final class AccountFilterExportParityTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Entity $entity;

    private DistributionPlace $place;

    private DistributionPlace $otherPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = $this->entity($classification, 'جهة أ');
        $this->place = $this->place($this->entity, 'مكان أ');
        $other = $this->entity(Classification::create(['name' => 'تصنيف ب']), 'جهة ب');
        $this->otherPlace = $this->place($other, 'مكان ب');
    }

    /** @return array<string,array{0:array<string,mixed>,1:array<string,string>,2:array<string,mixed>}> */
    public static function filters(): array
    {
        return [
            'ownership' => [['ownership_type' => 'ملك الجهة'], ['ownership_type' => 'ملك الجهة'], ['ownership_type' => 'مؤجر']],
            'due date' => [['payment_due_date' => '2026-11-20'], ['payment_due_date' => '2026-11-20'], ['payment_due_date' => '2026-11-21']],
            'billing day' => [['payment_date' => '20'], ['payment_date' => '20'], ['payment_date' => '21']],
            'origin' => [['origin' => 'import'], ['origin' => 'import'], ['origin' => 'manual']],
            'service status' => [['service_status' => 'فعال'], ['service_status' => 'فعال'], ['service_status' => 'إيقاف مؤقت']],
            'with a row colour' => [['row_color' => '#C00000'], ['has_row_color' => '1'], ['row_color' => null]],
            'archived only' => [['is_active' => false], ['is_active' => '0'], ['is_active' => true]],
        ];
    }

    /**
     * @param  array<string,mixed>  $match
     * @param  array<string,string>  $query
     * @param  array<string,mixed>  $miss
     */
    #[DataProvider('filters')]
    public function test_the_export_holds_exactly_the_rows_the_filtered_table_holds(array $match, array $query, array $miss): void
    {
        $this->accountAt($this->place, 'M9101', $match);
        $this->accountAt($this->place, 'M9102', $match);
        $this->accountAt($this->place, 'M9103', $miss);
        $this->loginAs(User::ROLE_ADMIN);

        $listed = $this->listedNumbers($query);
        $this->assertSame(['M9101', 'M9102'], $listed, 'the filter did not narrow the table');
        $this->assertSame($listed, $this->exportedNumbers($query), 'the export ignored a filter the table applied');
    }

    public function test_a_scoped_reader_filters_and_exports_their_own_rows_and_is_offered_only_their_values(): void
    {
        $shared = ['ownership_type' => 'ملك الجهة', 'payment_due_date' => '2026-11-20', 'payment_date' => '20'];
        $this->accountAt($this->place, 'M9201', $shared);
        $this->accountAt($this->place, 'M9202', ['ownership_type' => 'مؤجر', 'payment_due_date' => '2026-11-22', 'payment_date' => '22']);
        // Out of scope: the same ownership, and values nobody in scope holds.
        $this->accountAt($this->otherPlace, 'M9301', $shared);
        $this->accountAt($this->otherPlace, 'M9302', ['ownership_type' => 'خارج النطاق', 'payment_due_date' => '2026-11-27', 'payment_date' => '27']);
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, $this->entity->id);

        foreach (['ownership_type' => 'ملك الجهة', 'payment_due_date' => '2026-11-20', 'payment_date' => '20'] as $key => $value) {
            $this->assertSame(['M9201'], $this->listedNumbers([$key => $value]), "{$key}: the table left its scope");
            $this->assertSame(['M9201'], $this->exportedNumbers([$key => $value]), "{$key}: the export left its scope");
        }

        $options = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk();
        $this->assertSame(['مؤجر', 'ملك الجهة'], $options->json('ownership_types'));
        $this->assertSame(['2026-11-20', '2026-11-22'], $options->json('payment_due_dates'));
        $this->assertSame(['20', '22'], $options->json('payment_dates'));
        // A restricted reader's table draws these columns, so it may filter them.
        $this->assertContains('ownership_type', $options->json('column_order'));
        $this->assertContains('payment_due_date', $options->json('column_order'));
        $this->assertContains('payment_date', $options->json('column_order'));
    }

    public function test_a_paged_table_and_its_export_count_the_same_rows(): void
    {
        foreach (range(1, 12) as $i) {
            $this->accountAt($this->place, 'M95'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), ['ownership_type' => 'ملك الجهة']);
        }
        $this->accountAt($this->place, 'M9599', ['ownership_type' => 'مؤجر']);
        $this->loginAs(User::ROLE_ADMIN);

        $first = $this->getJson('/api/accounts/starlink-accounts?'.http_build_query(['ownership_type' => 'ملك الجهة', 'per_page' => 10]))->assertOk();
        $this->assertSame([12, 2, 10], [$first->json('meta.total'), $first->json('meta.last_page'), count($first->json('items'))]);
        $second = $this->getJson('/api/accounts/starlink-accounts?'.http_build_query(['ownership_type' => 'ملك الجهة', 'per_page' => 10, 'page' => 2]))->assertOk();
        $this->assertCount(2, $second->json('items'));

        $this->assertCount(12, $this->exportedNumbers(['ownership_type' => 'ملك الجهة']));
    }

    public function test_options_are_the_values_the_filters_compare(): void
    {
        // Stored with padding: the filter compares TRIM(column), so the option
        // must be the trimmed value or it would match nothing.
        $this->accountAt($this->place, 'M9401', ['ownership_type' => ' ملك الجهة ', 'payment_date' => '18']);
        $this->accountAt($this->place, 'M9402', ['ownership_type' => 'ملك الجهة', 'payment_date' => '2']);
        $this->accountAt($this->place, 'M9403', ['payment_date' => ' 10']);
        $this->loginAs(User::ROLE_ADMIN);

        $options = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk();
        $this->assertSame(['ملك الجهة'], $options->json('ownership_types'));
        $this->assertSame(['2', '10', '18'], $options->json('payment_dates'), 'billing days are not in day order');

        $this->assertSame(['M9401', 'M9402'], $this->listedNumbers(['ownership_type' => 'ملك الجهة']));
        $this->assertSame(['M9403'], $this->listedNumbers(['payment_date' => '10']));
    }

    /**
     * @param  array<string,string>  $query
     * @return list<string>
     */
    private function listedNumbers(array $query): array
    {
        $items = $this->getJson('/api/accounts/starlink-accounts?'.http_build_query($query + ['per_page' => 100]))->assertOk()->json('items');
        $numbers = array_map(fn (array $item): string => (string) $item['account_number'], $items);
        sort($numbers);

        return $numbers;
    }

    /**
     * The account numbers in the CSV export, read from its account-number column.
     *
     * @param  array<string,string>  $query
     * @return list<string>
     */
    private function exportedNumbers(array $query): array
    {
        $csv = $this->get('/api/accounts/starlink-accounts-export?'.http_build_query($query + ['format' => 'csv']))->assertOk()->streamedContent();
        $numbers = [];
        foreach (preg_split('/\r\n|\n/', ltrim($csv, "\xEF\xBB\xBF")) as $line) {
            if (preg_match('/^"?(M9\d{3})"?(,|$)/', $line, $m) === 1) {
                $numbers[] = $m[1];
            }
        }
        sort($numbers);

        return $numbers;
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN, 'password' => 'CorrectHorse99']);
        // The export is EXPLICIT_ONLY: no role confers it, the admin included.
        app(PlatformPermissionService::class)->bootstrapGrant($user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand);
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function grantScope(User $user, int $entityId): void
    {
        $this->withdrawGlobalAccountVisibility($user);
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'entity_id' => $entityId, 'granted_at' => now()])->save();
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

    /** @param  array<string,mixed>  $attributes */
    private function accountAt(DistributionPlace $place, string $number, array $attributes): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            ...$attributes,
        ])->save();

        return $account;
    }
}
