<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which change an account's «تغيير الباقة» means — the owner's source order
 * (2026-10-03): the synced 65/130 first, the activation-written `package`
 * only when the amount is absent, anything else unsupported.
 */
final class PlanChangeIntentTest extends TestCase
{
    /** @return array<string,array{0:?string,1:?string,2:?array{current_package:string,target_package:string}}> */
    public static function accounts(): array
    {
        $up = ['current_package' => '100gb', 'target_package' => 'unlimited'];
        $down = ['current_package' => 'unlimited', 'target_package' => '100gb'];

        return [
            '65 is 100 GB' => ['65.00', null, $up],
            '65 without decimals' => ['65', null, $up],
            '130 is the open package' => ['130.00', null, $down],
            'the amount outranks the column' => ['65.00', 'unlimited', $up],
            'no amount: the column' => [null, '100gb', $up],
            'no amount: the column, any case' => [null, ' Unlimited ', $down],
            'a blank amount is no amount' => ['  ', 'unlimited', $down],
            'an unknown amount is not rescued by the column' => ['95.00', '100gb', null],
            'zero is an amount, and unknown' => ['0.00', '100gb', null],
            'nothing recorded' => [null, null, null],
            'an unknown column value' => [null, '200gb', null],
        ];
    }

    /** @param ?array{current_package:string,target_package:string} $expected */
    #[DataProvider('accounts')]
    public function test_the_source_order(?string $amount, ?string $package, ?array $expected): void
    {
        $account = new StarlinkAccount;
        $account->setRawAttributes(['financial_value_amount' => $amount, 'package' => $package]);

        $this->assertSame($expected, app(PlanChangeIntentResolver::class)->resolve($account)?->payload());
    }

    public function test_commercial_payloads_use_distinct_ids_and_do_not_infer_allowances(): void
    {
        $payload = ['current_plan_id' => 4, 'target_plan_id' => 7,
            'current_plan_name' => 'باقة 50', 'target_plan_name' => 'باقة 200'];
        $intent = PlanChangeIntent::fromPayload($payload);
        $this->assertTrue($intent->isCommercial());
        $this->assertSame($payload, $intent->payload());
        $this->assertSame('باقة 200', $intent->targetLabel());
        foreach ([
            ['target_plan_id' => 4], ['target_plan_id' => '7'], ['current_plan_name' => ''],
            ['target_package' => 'unlimited'], ['commercial_selection' => ['plan_id' => 8]],
        ] as $invalid) {
            $this->assertNull(PlanChangeIntent::fromPayload(array_replace($payload, $invalid)));
        }
    }

    public function test_a_stored_payload_is_read_only_when_it_is_the_one_move_its_package_has(): void
    {
        $this->assertSame('unlimited', PlanChangeIntent::fromPayload(['current_package' => '100gb', 'target_package' => 'unlimited'])?->targetPackage);
        $this->assertSame('100gb', PlanChangeIntent::fromPayload(['current_package' => 'unlimited', 'target_package' => '100gb'])?->targetPackage);

        foreach ([
            ['current_package' => '100gb', 'target_package' => '100gb'],
            ['current_package' => '100gb'],
            ['current_package' => '200gb', 'target_package' => 'unlimited'],
            ['current_package' => 'UNLIMITED', 'target_package' => '100gb'],
            ['current_package' => 1, 'target_package' => 2],
            'unlimited',
            null,
        ] as $payload) {
            $this->assertNull(PlanChangeIntent::fromPayload($payload), json_encode($payload).' read as a plan change');
        }
    }

    public function test_the_words_are_the_bots_package_words_and_nothing_else(): void
    {
        $this->assertSame('باقة 100 GB', PlanChangeIntent::labelOf('100gb'));
        $this->assertSame('الباقة المفتوحة', PlanChangeIntent::labelOf('unlimited'));
        $this->assertNull(PlanChangeIntent::labelOf('cy-consumer-subscription-roam-100'));
        $this->assertNull(PlanChangeIntent::labelOf(null));
    }
}
