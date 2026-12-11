<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\CurrentMonthDueDate;
use App\Modules\Accounts\ValueObjects\ProviderDeviceType;
use App\Modules\Accounts\ValueObjects\ProviderPlanClassification as C;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The values direct sync derives from raw provider evidence: the plan's LEVANT
 * amount, the device type, and the due date.
 */
final class ProviderEvidenceValuesTest extends TestCase
{
    // ---- plan value --------------------------------------------------------------

    /** @return array<string,array{?string,?string,?string}> */
    public static function plans(): array
    {
        return [
            'the proven 100GB id' => ['cy-consumer-subscription-roam-100', null, '65.00'],
            'the -0526 100GB id' => ['cy-consumer-subscription-roam-100-0526', null, '65.00'],
            'the -0526 100GB id wins over a description' => ['cy-consumer-subscription-roam-100-0526', 'Roam - Unlimited', '65.00'],
            'the live-verified Unlimited id' => ['cy-consumer-subscription-mini-mobile-regional-increased-0526', null, '130.00'],
            'the id wins over a description' => ['cy-consumer-subscription-roam-100', 'Roam - Unlimited', '65.00'],
            'Unlimited, English' => ['unknown-id', 'Roam - Unlimited', '130.00'],
            'Unlimited, Arabic as the live account returned it' => [null, 'التجوال - غير محدود', '130.00'],
            'Unlimited, Arabic without the space' => [null, 'التجوال - غيرمحدود', '130.00'],
            '100GB, English' => [null, 'Roam - 100 GB', '65.00'],
            '100GB, joined' => [null, 'Roam 100GB', '65.00'],
            '100GB, Arabic' => [null, 'التجوال - 100 غيغا', '65.00'],
            '100GB, Arabic-Indic digits' => [null, 'التجوال - ١٠٠ غيغابايت', '65.00'],
            'a price beside Unlimited is not a plan' => [null, 'Roam Unlimited - 100 EUR', '130.00'],
            'the price alone decides nothing' => [null, 'Roam - 45 EUR', null],
            'not a Roam plan' => [null, 'Residential - Unlimited', null],
            'both plans named' => [null, 'Roam Unlimited 100GB', null],
            'nothing' => [null, null, null],
            // M1696's gr- catalogue (read 2026-10-04), as the live account
            // returned it. Since 0.10.8 its two plan ids are in the server's
            // map (owner: a provider write needs a known id), so they name
            // their plan whatever the words say.
            'gr- 100GB, as the live account returned it' => ['gr-consumer-subscription-roam-100-0526', 'التجوال - 100 غيغابايت', '65.00'],
            'gr- Unlimited, as the live account returned it' => ['gr-consumer-subscription-mini-mobile-regional-increased-0526', 'التجوال - غير محدود', '130.00'],
            'gr- Residential is not a plan' => ['gr-consumer-subscription-residential-100-mbps-0526', 'المنازل بسرعة 100 ميغابت في الثانية', null],
            'gr- Standby is not a plan' => ['gr-standby-mode', 'وضع الاستعداد', null],
            'a gr- fee is not a plan' => ['gr-consumer-global-priority-terminal-access-fee', null, null],
            // Was 'a gr- id alone names nothing' (0.10.7), when no gr- id was
            // known: the observed ids are known now, an unseen one still is not.
            'an observed gr- id alone names its plan' => ['gr-consumer-subscription-roam-100-0526', null, '65.00'],
            'an unseen gr- id alone names nothing' => ['gr-consumer-subscription-roam-100-0626', null, null],
        ];
    }

    /**
     * How LEVANT knows a plan is part of the answer (owner, 2026-10-04): a
     * provider WRITE may act only on an id the server knows; Starlink's words
     * name a plan for display, comparison and a sync, and never for a write.
     *
     * @return array<string,array{?string,?string,?string,string}>
     */
    public static function classifications(): array
    {
        return [
            'a known cy- id' => ['cy-consumer-subscription-roam-100-0526', null, '100gb', C::SOURCE_KNOWN_PRODUCT_ID],
            'a known id beats contrary words' => ['cy-consumer-subscription-mini-mobile-regional-increased-0526', 'Roam - 100 GB', 'unlimited', C::SOURCE_KNOWN_PRODUCT_ID],
            'the observed gr- 100GB id' => ['gr-consumer-subscription-roam-100-0526', 'التجوال - 100 غيغابايت', '100gb', C::SOURCE_KNOWN_PRODUCT_ID],
            'the observed gr- Unlimited id' => ['gr-consumer-subscription-mini-mobile-regional-increased-0526', 'التجوال - غير محدود', 'unlimited', C::SOURCE_KNOWN_PRODUCT_ID],
            // Recognised once normalised — and NOT trusted: a write needs the
            // id exactly as it was captured (review of 0.10.8).
            'a known id in another case or spacing is recognised, not trusted' => [' GR-Consumer-Subscription-Roam-100-0526 ', null, '100gb', C::SOURCE_DESCRIPTION],
            'a known id with a look-alike dash is recognised, not trusted' => ["gr-consumer-subscription-roam-100\u{2010}0526", null, '100gb', C::SOURCE_DESCRIPTION],
            'an unseen id read as Unlimited from its words' => ['xx-consumer-subscription-roam-unlimited-0726', 'Roam - Unlimited', 'unlimited', C::SOURCE_DESCRIPTION],
            'an unseen gr- id read as 100GB from its words' => ['gr-consumer-subscription-roam-100-0626', 'التجوال - 100 غيغابايت', '100gb', C::SOURCE_DESCRIPTION],
            'words with no id at all' => [null, 'Roam - Unlimited', 'unlimited', C::SOURCE_DESCRIPTION],
            'Residential words are no plan' => ['xx-consumer-subscription-residential-0726', 'Residential - Unlimited', null, C::SOURCE_UNKNOWN],
            'Residential in Arabic is no plan' => ['gr-consumer-subscription-residential-max-0526', 'المنازل', null, C::SOURCE_UNKNOWN],
            'Standby is no plan' => ['gr-standby-mode', 'وضع الاستعداد', null, C::SOURCE_UNKNOWN],
            'both plans named is no plan' => ['xx-1', 'Roam Unlimited 100GB', null, C::SOURCE_UNKNOWN],
            'an unseen id alone' => ['gr-consumer-subscription-roam-100-0626', null, null, C::SOURCE_UNKNOWN],
            'nothing' => [null, null, null, C::SOURCE_UNKNOWN],
        ];
    }

    #[DataProvider('classifications')]
    public function test_a_classification_says_how_the_plan_is_known(?string $id, ?string $description, ?string $package, string $source): void
    {
        $classification = ProviderPlanValue::classify($id, $description);

        self::assertSame(['package' => $package, 'source' => $source], $classification->toArray());
        // Recognised for display by either source; trusted for a write by a known id alone.
        self::assertSame($package !== null, $classification->isRecognized());
        self::assertSame($source === C::SOURCE_KNOWN_PRODUCT_ID, $classification->isTrustedForProviderWrite());
        // The simple answers are the same decision, read back.
        self::assertSame($package, ProviderPlanValue::packageForSubscription($id, $description));
        self::assertSame($classification->amount, ProviderPlanValue::fromSubscription($id, $description));
    }

    public function test_a_description_never_makes_a_product_trusted_for_a_write(): void
    {
        // The words of both observed gr- plans, under an id nobody has seen:
        // recognised, and still not a write target — only the id makes it one.
        foreach (['التجوال - 100 غيغابايت', 'التجوال - غير محدود', 'Roam - Unlimited', 'Roam - 100 GB'] as $words) {
            $byWords = ProviderPlanValue::classify('gr-consumer-subscription-roam-x-0726', $words);
            self::assertTrue($byWords->isRecognized(), $words);
            self::assertFalse($byWords->isTrustedForProviderWrite(), $words);
            self::assertSame(C::SOURCE_DESCRIPTION, $byWords->source);
        }
        self::assertSame(C::SOURCES, [C::SOURCE_KNOWN_PRODUCT_ID, C::SOURCE_DESCRIPTION, C::SOURCE_UNKNOWN]);
    }

    #[DataProvider('plans')]
    public function test_the_plan_decides_the_amount_and_the_price_never_does(?string $id, ?string $description, ?string $expected): void
    {
        self::assertSame($expected, ProviderPlanValue::fromSubscription($id, $description));
    }

    /** @return iterable<string,array{0:?string,1:?string}> */
    public static function storedAmounts(): iterable
    {
        yield '65.00 is 100GB' => ['65.00', '100gb'];
        yield '65 as a driver may return it' => ['65', '100gb'];
        yield '65.0 as SQLite may return it' => ['65.0', '100gb'];
        yield '130.00 is Unlimited' => ['130.00', 'unlimited'];
        yield '130' => ['130', 'unlimited'];
        yield 'null is unknown' => [null, null];
        yield 'blank is unknown' => ['  ', null];
        yield 'zero is unknown' => ['0.00', null];
        yield 'a provider price is not a plan' => ['95.00', null];
        yield '65.50 is not 65' => ['65.50', null];
        yield '130.01 is not 130' => ['130.01', null];
        yield 'a negative amount is not a plan' => ['-65.00', null];
    }

    #[DataProvider('storedAmounts')]
    public function test_a_stored_amount_names_its_plan_and_nothing_else_does(?string $amount, ?string $expected): void
    {
        self::assertSame($expected, ProviderPlanValue::packageFor($amount));
    }

    public function test_the_inverse_agrees_with_the_forward_table(): void
    {
        self::assertSame('100gb', ProviderPlanValue::packageFor(ProviderPlanValue::ONE_HUNDRED_GB));
        self::assertSame('unlimited', ProviderPlanValue::packageFor(ProviderPlanValue::UNLIMITED));
    }

    // ---- device type -------------------------------------------------------------

    /**
     * The live line's package is the forward table read back — the plan a
     * sync would record — so the panel's comparison agrees exactly when a
     * sync would change nothing. No third table.
     */
    #[DataProvider('plans')]
    public function test_a_live_product_names_the_package_a_sync_would_record(?string $id, ?string $description, ?string $expected): void
    {
        self::assertSame(
            ProviderPlanValue::packageFor(ProviderPlanValue::fromSubscription($id, $description)),
            ProviderPlanValue::packageForSubscription($id, $description),
        );
        self::assertSame($expected === null ? null : ProviderPlanValue::packageFor($expected), ProviderPlanValue::packageForSubscription($id, $description));
    }

    public function test_the_dish_serial_decides_the_device_type(): void
    {
        self::assertSame(DeviceType::Mini, ProviderDeviceType::fromDishSerial('M1HT12349632'));
        self::assertSame(DeviceType::Mini, ProviderDeviceType::fromDishSerial(' m1ht12349632 '));
        self::assertSame(DeviceType::Standard, ProviderDeviceType::fromDishSerial('4PBA068083778CT'));
        // Anything else is standard under the approved rule.
        self::assertSame(DeviceType::Standard, ProviderDeviceType::fromDishSerial('2XYZ00000000'));
        self::assertNull(ProviderDeviceType::fromDishSerial(null));
        self::assertNull(ProviderDeviceType::fromDishSerial('   '));
    }

    // ---- due date ----------------------------------------------------------------

    /** @return array<string,array{mixed,string,?string}> */
    public static function dueDates(): array
    {
        return [
            'the live account: 13, on 26 September' => [13, '2026-09-26 12:00:00', '2026-09-13'],
            'a passed day is NOT rolled into next month' => [19, '2026-09-20 09:00:00', '2026-09-19'],
            'a day still to come this month' => [28, '2026-09-20 09:00:00', '2026-09-28'],
            '31 in a 30-day month is its last day' => [31, '2026-09-10 09:00:00', '2026-09-30'],
            '30 in February' => [30, '2026-02-10 09:00:00', '2026-02-28'],
            'a numeric string' => ['13', '2026-09-26 12:00:00', '2026-09-13'],
            'zero' => [0, '2026-09-26 12:00:00', null],
            'thirty-two' => [32, '2026-09-26 12:00:00', null],
            'not a day' => ['x', '2026-09-26 12:00:00', null],
            'nothing' => [null, '2026-09-26 12:00:00', null],
        ];
    }

    #[DataProvider('dueDates')]
    public function test_the_due_date_is_the_billing_day_of_the_current_month(mixed $day, string $now, ?string $expected): void
    {
        config(['app.timezone' => 'Asia/Damascus']);

        self::assertSame($expected, CurrentMonthDueDate::for($day, CarbonImmutable::parse($now, 'Asia/Damascus')));
    }

    public function test_the_month_is_the_application_timezones_not_the_instants(): void
    {
        // 23:30 UTC on 30 September is already 1 October in Damascus: the
        // current month there is October, and the date must not shift back.
        config(['app.timezone' => 'Asia/Damascus']);

        self::assertSame('2026-10-13', CurrentMonthDueDate::for(13, CarbonImmutable::parse('2026-09-30 23:30:00', 'UTC')));
    }
}
