<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\SerialNumber;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The serial families are written once, in `SerialNumber`.
 *
 * `M1FV` reached the grammar while the bot's question, its refusal and the web
 * form still said a serial starts with `4PBA` or `M1HT` — each a hand-typed
 * copy that nothing compared with the grammar. A copy is how the next family,
 * or the next change of format, drifts again. So:
 *
 * - no PHP string under `app/` names a family except in `SerialNumber`
 *   (comments may: they are not what a person is told or what a value is
 *   checked against); messages are built from `SerialNumber::FAMILIES` and
 *   `SerialNumber::EXAMPLES`;
 * - the SPA cannot read PHP, so its one message that names the families must
 *   name every one of them, and nothing else in `resources/js` may.
 */
final class SerialFamiliesCopyTest extends TestCase
{
    private const PATTERN = '/4PBA|M1HT|M1FV/';

    /** Files that name ONE family for a rule of its own — not a copy of the list or its format. */
    private const ONE_FAMILY_RULES = [
        // #136: an already-filed M1FV request takes its derived Mini type.
        'app/Modules/StarlinkIntake/Data/ActivationSnapshot.php',
    ];

    public function test_no_php_string_outside_the_serial_grammar_names_a_family(): void
    {
        $root = dirname(__DIR__, 3);
        $copies = [];
        $seen = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (! $file->isFile() || $file->getExtension() !== 'php' || str_ends_with($path, '/ValueObjects/SerialNumber.php')) {
                continue;
            }
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match(self::PATTERN, $token[1]) === 1) {
                    $relative = substr($path, strlen($root) + 1);
                    $seen[$relative] = true;
                    if (! in_array($relative, self::ONE_FAMILY_RULES, true)) {
                        $copies[] = $relative.':'.$token[2];
                    }
                }
            }
        }

        $this->assertSame([], $copies, 'name the serial families through SerialNumber, not a copy');
        // An allowed rule that no longer names its family is a stale entry.
        foreach (self::ONE_FAMILY_RULES as $rule) {
            $this->assertArrayHasKey($rule, $seen, "{$rule} no longer names a family; drop it from the list");
        }
    }

    public function test_the_spa_names_every_family_in_its_one_serial_message_and_nowhere_else(): void
    {
        $root = dirname(__DIR__, 3);
        $lines = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/js', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match(self::PATTERN, $line) === 1) {
                    $lines[substr($file->getPathname(), strlen($root) + 1).':'.($number + 1)] = $line;
                }
            }
        }

        $this->assertCount(1, $lines, 'only the serial message may name the families: '.implode(', ', array_keys($lines)));
        $message = (string) reset($lines);
        $this->assertStringContainsString('new_request_serial_invalid', $message);
        foreach (SerialNumber::FAMILIES as $family) {
            $this->assertStringContainsString($family, $message, "the web form's serial message does not name {$family}");
        }
    }
}
