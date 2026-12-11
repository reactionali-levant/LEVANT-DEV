<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every button the customer wizard draws must be routed back to it.
 *
 * `CustomerCallback` is an allow-list of prefixes, and it is the only thing
 * standing between a tapped button and its handler. A callback whose family is
 * missing from it does not error: it falls through to the operator handler,
 * which does not recognise it either, and the tap does nothing at all. The
 * conversation stays on the step it was on and the sender gets silence.
 *
 * That is not hypothetical. A note step was added with the callback `nt:skip`,
 * the prefix was not registered, and the whole flow stalled — the step was
 * entered correctly and the button was inert, which reads exactly like a broken
 * state machine and is not one.
 *
 * ## Why a source scan, and what stops it lying
 *
 * The failure is visible in the text of a keyboard builder long before any flow
 * reaches it, so this reads the sources. A scan can fail in two silent ways and
 * both are closed here: a declared file that no longer exists fails the test
 * rather than being skipped — an earlier version of this scan pointed at a
 * moved file and quietly checked half of what it claimed — and the file list
 * itself is derived from the modules that actually draw customer keyboards, so
 * a new one has to be added deliberately.
 *
 * The scan is the wide net, not the only one. `WizardCallbackRevisionTest`
 * drives real flows and asserts what the drawn buttons carry, which is the part
 * a text scan cannot see.
 */
final class CustomerCallbackRoutingTest extends TestCase
{
    /**
     * Prefixes emitted on this surface that are deliberately handled elsewhere.
     *
     * `ap:`/`apkg:` are the supervisor approval buttons and `ia:` the activation
     * ones; all three are dispatched before the customer check and must not be
     * routed to it.
     *
     * @var list<string>
     */
    private const HANDLED_ELSEWHERE = ['ap:', 'apkg:', 'ia:'];

    /**
     * The files that draw customer keyboards.
     *
     * Every one must exist. A missing entry here is a file whose buttons are
     * unchecked, and the loudest possible failure is the point.
     *
     * @var list<string>
     */
    private const SOURCES = [
        'app/Modules/StarlinkIntake/Services/IntakeBotService.php',
        'app/Modules/StarlinkIntake/Services/Commands/RoutesRequestDestination.php',
        'app/Modules/StarlinkIntake/Services/EntityBound/CommercialPlanChoice.php',
    ];

    public function test_every_declared_source_exists(): void
    {
        foreach (self::SOURCES as $relative) {
            $this->assertFileExists(
                base_path($relative),
                'a keyboard source moved: the scan below would have skipped it and passed',
            );
        }
    }

    public function test_every_emitted_customer_callback_is_routed_to_the_customer_handler(): void
    {
        $unrouted = [];

        foreach ($this->emittedCallbacks() as $callback) {
            if ($this->handledElsewhere($callback)) {
                continue;
            }
            if (! $this->isCustomerCallback($callback)) {
                $unrouted[] = $callback;
            }
        }

        $this->assertSame([], $unrouted,
            'these callbacks are drawn on a customer keyboard but the routing allow-list does not cover them, '
            .'so tapping them does nothing: '.implode(', ', $unrouted));
    }

    public function test_the_dispatcher_and_the_registry_are_the_same_authority(): void
    {
        // The bot used to keep its own copy of this list. Two lists is one list
        // that is wrong, and the one that would be wrong is whichever the next
        // feature forgot.
        foreach ([...CustomerCallback::ENTRY_FAMILIES, ...CustomerCallback::CONVERSATION_FAMILIES] as $family) {
            $this->assertTrue($this->isCustomerCallback($family.'x'), "{$family} is declared but the dispatcher does not route it");
        }
    }

    public function test_the_guard_would_catch_an_unregistered_prefix(): void
    {
        // The control. Without this the tests above pass just as happily if the
        // allow-list started returning true for everything, or if the scan found
        // nothing at all.
        $this->assertNotSame([], $this->emittedCallbacks(), 'the scan found no callbacks to check');
        $this->assertFalse($this->isCustomerCallback('zz:whatever'), 'an unregistered prefix must not be routed');
        $this->assertTrue($this->isCustomerCallback('rv:send'), 'a registered prefix must be routed');
    }

    public function test_no_customer_callback_can_outgrow_telegrams_limit(): void
    {
        /*
         * Worst case, measured rather than assumed: the longest payload any
         * builder emits, plus the widest revision token base36 can produce for
         * an unsigned 32-bit column.
         */
        $longest = '';
        foreach ($this->emittedCallbacks() as $callback) {
            if (! $this->handledElsewhere($callback) && strlen($callback) > strlen($longest)) {
                $longest = $callback;
            }
        }

        // Entity buttons append a six-character public code to their prefix, and
        // the pager appends a page number; neither literal appears in the source.
        $longest = max(
            strlen($longest),
            strlen(EntityChoice::CALLBACK_PREFIX) + 6,
            strlen(EntityChoice::PAGE_CALLBACK_PREFIX) + 6,
        );

        $widestRevision = strlen(CustomerCallback::REVISION_SEPARATOR.base_convert((string) 4294967295, 10, 36));

        $this->assertLessThanOrEqual(
            CustomerCallback::MAX_BYTES,
            $longest + $widestRevision,
            'a stamped callback can exceed the 64-byte Telegram limit, which Telegram rejects when the keyboard is sent',
        );
    }

    /**
     * The literal callback values these sources write into keyboards.
     *
     * @return list<string>
     */
    private function emittedCallbacks(): array
    {
        $found = [];

        foreach (self::SOURCES as $relative) {
            $source = (string) file_get_contents(base_path($relative));

            // 'callback_data' => 'literal'
            preg_match_all("/'callback_data'\s*=>\s*'([^']+)'/u", $source, $literals);
            foreach ($literals[1] as $value) {
                $found[$value] = true;
            }

            // 'callback_data' => self::SOMETHING or Class::CONST — resolved to
            // the constant's value so a prefix held in a constant is covered.
            preg_match_all("/'callback_data'\s*=>\s*([A-Za-z_\\\\]+)::([A-Z_]+)/u", $source, $constants, PREG_SET_ORDER);
            foreach ($constants as $match) {
                $value = $this->constantValue($match[1], $match[2]);
                if ($value !== null) {
                    $found[$value] = true;
                }
            }

            // 'callback_data' => Class::PREFIX.<anything> — the prefix alone is
            // what routing depends on, so the concatenated tail does not matter.
            preg_match_all("/'callback_data'\s*=>\s*([A-Za-z_\\\\]+)::([A-Z_]+)\s*\./u", $source, $prefixes, PREG_SET_ORDER);
            foreach ($prefixes as $match) {
                $value = $this->constantValue($match[1], $match[2]);
                if ($value !== null) {
                    $found[$value.'0'] = true;
                }
            }

            // 'callback_data' => "literal:{$interpolated}"
            preg_match_all('/\'callback_data\'\s*=>\s*"([^"$]+)\$/u', $source, $interpolated);
            foreach ($interpolated[1] as $value) {
                $found[$value] = true;
            }
        }

        return array_values(array_keys($found));
    }

    private function constantValue(string $class, string $constant): ?string
    {
        foreach ([
            $class,
            'App\\Modules\\StarlinkIntake\\Services\\EntityBound\\'.$class,
            'App\\Modules\\StarlinkIntake\\Services\\Telegram\\'.$class,
            'App\\Modules\\StarlinkIntake\\Services\\'.$class,
        ] as $candidate) {
            if (defined($candidate.'::'.$constant)) {
                $value = constant($candidate.'::'.$constant);

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }

    private function handledElsewhere(string $callback): bool
    {
        foreach (self::HANDLED_ELSEWHERE as $prefix) {
            if (str_starts_with($callback, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isCustomerCallback(string $data): bool
    {
        $method = new ReflectionMethod(IntakeBotService::class, 'isCustomerCallback');

        return (bool) $method->invoke($this->app->make(IntakeBotService::class), $data);
    }
}
