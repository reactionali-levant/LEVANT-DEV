<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use Tests\TestCase;

/**
 * Nothing routes a private conversation by configuration any more.
 *
 * The behavioural rule is held by `RelayDestinationRoutingTest`. This is the
 * structural half, and it exists because the defect was a *reachable line*
 * rather than a wrong decision: as long as a runtime path can read a group id
 * out of the environment, one edit re-creates the incident, and it will look
 * reasonable in review — "fall back to the configured group" reads like
 * robustness.
 *
 * The key itself stays: a 2026-07 migration reads it to backfill mappings that
 * predate per-operator groups, and removing it would change what that migration
 * does on a fresh install. What must not come back is a RUNTIME reader.
 */
final class RelayEnvFallbackRetiredTest extends TestCase
{
    /** Runtime code. Migrations are deliberately excluded — see the class note. */
    private const RUNTIME_ROOTS = [
        'app/Modules/StarlinkIntake/Services',
        'app/Modules/StarlinkIntake/Http',
        'app/Modules/StarlinkIntake/Console',
    ];

    public function test_no_runtime_code_reads_the_relay_group_environment_default(): void
    {
        $offenders = [];

        foreach (self::RUNTIME_ROOTS as $root) {
            /** @var iterable<\SplFileInfo> $files */
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    // Comments explaining WHY it is retired are the point of the
                    // change, not a violation of it.
                    $trimmed = ltrim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
                        continue;
                    }
                    if (str_contains($line, 'relay_group_id') || str_contains($line, 'STARLINK_INTAKE_RELAY_GROUP_ID')) {
                        $offenders[] = $file->getPathname().':'.($number + 1).' '.trim($line);
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "a private-relay destination is being read from configuration again:\n  ".implode("\n  ", $offenders)
            ."\nNo destination means no relay — never another group.",
        );
    }

    /**
     * The relay key itself survives, for its migration.
     *
     * A control: without it this file would pass just as well if somebody
     * deleted the whole intake config, and the assertion above would be
     * measuring nothing. It used to also assert that the SUBMISSION fallback
     * (`chat_id`) was still configured; that one was retired on 2026-09-25 and
     * is guarded by `SubmissionGroupFallbackRetiredTest` instead.
     */
    public function test_the_relay_key_is_still_configured_for_its_migration(): void
    {
        $this->assertArrayHasKey('relay_group_id', config('starlink_intake'));
        $this->assertArrayHasKey('bot_token', config('starlink_intake'));
    }
}
