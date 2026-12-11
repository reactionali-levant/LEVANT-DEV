<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\ValueObjects\ProviderServiceState;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The owner's simplification of Starlink's service state: active is `فعال`,
 * and every non-active state is `إيقاف مؤقت`. Nothing else, and never the
 * provider's own word.
 */
final class ProviderServiceStateTest extends TestCase
{
    #[DataProvider('activeWords')]
    public function test_active_is_faal(string $word): void
    {
        self::assertSame(ServiceStatus::Active, ProviderServiceState::fromReportedWord($word));
    }

    /** @return array<string,array{string}> */
    public static function activeWords(): array
    {
        return [
            'the ops report' => ['فعال'],
            'with tatweel and padding' => ['  فعـال '],
            'english' => ['Active'],
        ];
    }

    #[DataProvider('notActiveWords')]
    public function test_every_non_active_state_is_temporarily_stopped(string $word): void
    {
        self::assertSame(ServiceStatus::Suspended, ProviderServiceState::fromReportedWord($word));
    }

    /** @return array<string,array{string}> */
    public static function notActiveWords(): array
    {
        // The four words `extension/ops/ops.js` writes, and the provider's own
        // English names for the same states.
        return [
            'suspended, as the ops report spells it' => ['موقوف'],
            'paused' => ['إيقاف مؤقت'],
            'paused without the hamza' => ['ايقاف مؤقت'],
            'inactive (the retired LEVANT word)' => ['غير فعال'],
            'english inactive' => ['inactive'],
            'english suspended' => ['SUSPENDED'],
            'english paused' => ['Paused'],
            'english stopped' => ['stopped'],
        ];
    }

    #[DataProvider('refusedWords')]
    public function test_a_word_on_neither_list_is_refused_not_guessed(string $word): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ProviderServiceState::ERR_UNRECOGNISED);

        ProviderServiceState::fromReportedWord($word);
    }

    /** @return array<string,array{string}> */
    public static function refusedWords(): array
    {
        return [
            // LEVANT's own statuses are decisions, never provider readings.
            'the ready pool' => ['جاهز للتفعيل'],
            'not yet activated' => ['غير مفعل بعد'],
            'one word short of it' => ['غير مفعل'],
            'blocked' => ['محظور'],
            'a typo' => ['فعالة'],
            'blank' => ['   '],
        ];
    }

    public function test_the_boolean_flag_maps_the_same_way(): void
    {
        self::assertSame(ServiceStatus::Active, ProviderServiceState::fromActive(true));
        self::assertSame(ServiceStatus::Suspended, ProviderServiceState::fromActive(false));
    }

    public function test_a_provider_can_produce_exactly_two_statuses(): void
    {
        self::assertSame([ServiceStatus::Active, ServiceStatus::Suspended], ProviderServiceState::producible());
    }
}
