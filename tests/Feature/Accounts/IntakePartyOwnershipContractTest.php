<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The intake party owns nothing, and this test is what keeps it that way.
 *
 * `intake_parties` and every `party_id` / `intake_party_id` column survive only
 * as a read-only compatibility window and are dropped in the contract release.
 * The risk is not the code that exists today — it is the next change that
 * reaches for the old column because it is still there.
 *
 * So: any production file that writes a party column, or creates/updates an
 * IntakeParty, must appear in the allowlist below with a stated reason. A new
 * one fails this test, and the failure names the file. Removing a file from the
 * allowlist is the checklist for the contract release.
 *
 * A plain PHPUnit\Framework\TestCase on purpose: this is a static check over
 * source text, so it needs no database and no application.
 */
final class IntakePartyOwnershipContractTest extends TestCase
{
    /**
     * Files permitted to write a party column, and why.
     *
     * Every entry is one of the four allowed categories:
     *   deprecated shim               fills the column so pre-switch readers keep working
     *   compatibility delegate        translates an old request onto the new owner
     *   migration / verifier          moves or checks the data itself
     *   fixture seeder                builds historical shapes for local demos
     *
     * @var array<string,string>
     */
    private const ALLOWLIST = [
        // Writes the deprecated column beside the real one for the window's
        // duration. Deleted with legacyPartyId() in the contract release.
        'app/Modules/Accounts/Services/ClassificationIntakeConfigService.php' => 'deprecated shim: stamps the legacy column next to classification_id',

        // The data migration and its read-only verifiers.
        'app/Modules/Accounts/Services/IntakePartyConsolidationService.php' => 'migration: performs the party -> classification move',
        'app/Modules/Accounts/Console/Commands/AuditIntakePartyMergeCommand.php' => 'verifier: read-only preflight over the party tables',
        'app/Modules/Accounts/Console/Commands/VerifyIntakeConsolidationCommand.php' => 'verifier: read-only post-migration check',

        // Model shims that derive classification_id from the party column for
        // rows written by code that has not been switched over.
        'app/Modules/StarlinkIntake/Models/IntakeSender.php' => 'deprecated shim: derives classification_id from party_id',
        'app/Modules/StarlinkIntake/Models/IntakePartySupervisor.php' => 'deprecated shim: derives classification_id from intake_party_id',

        // Local demo data, which deliberately includes pre-consolidation shapes.
        'app/Modules/Accounts/Database/Seeders/HierarchyDemoSeeder.php' => 'fixture seeder: local demo data only',

        // Deprecated API surface. None of these persist ownership: they accept a
        // `party_id` field and translate it, or echo the deprecated column back
        // in a response. Each one loses that field in the contract release, so
        // the list doubles as the cleanup checklist.
        'app/Modules/StarlinkIntake/Http/Requests/StoreIntakePartySupervisorRequest.php' => 'compatibility delegate: validates the deprecated party_id field',
        'app/Modules/StarlinkIntake/Http/Requests/UpdateIntakePartySupervisorRequest.php' => 'compatibility delegate: validates the deprecated party_id field',
        'app/Modules/Accounts/Http/Requests/MapPendingClassificationRequest.php' => 'compatibility delegate: accepts intake_party_id as an alias for classification_id',
        'app/Modules/StarlinkIntake/Http/Resources/IntakePartySupervisorResource.php' => 'historical read: echoes the deprecated column in the response shape',
        'app/Modules/Accounts/Http/Resources/StarlinkAccountResource.php' => 'historical read: echoes the deprecated column in the response shape',
        'app/Modules/StarlinkIntake/Services/BotAdminService.php' => 'compatibility delegate: party_id is a conversation-state key, resolved to a classification before any write',
    ];

    /**
     * Later migrations permitted to name a party column, and why.
     *
     * Only for migrations that *retire* the column's reach rather than write
     * ownership through it. Each entry still belongs on the contract-release
     * checklist, which is the point of naming them here rather than widening
     * the rule.
     *
     * @var array<string,string>
     */
    private const MIGRATION_ALLOWLIST = [
        'app/Modules/StarlinkIntake/Database/migrations/2026_08_01_000001_protect_supervisor_approval_attribution.php' => 'retires the deprecated column\'s cascade: intake_party_id CASCADE -> SET NULL, so deleting a party can no longer delete supervisors and erase approval attribution. Writes no ownership.',
        'app/Modules/StarlinkIntake/Database/migrations/2026_09_08_000003_resolve_unlinked_operator_classification_assignments.php' => 'retires the deprecated column’s last reach: reads intake_operator_party.intake_party_id ONE final time, to resolve pivot rows whose classification_id is still null from before the consolidation, and never again. It writes classification_id and removes rows that would duplicate an assignment already held; it writes no party column and creates no party. After it, every operator assignment is expressed as a classification.',
    ];

    /** Patterns that indicate a write to party ownership. */
    private const WRITE_PATTERNS = [
        "/'intake_party_id'\s*=>/",
        "/'party_id'\s*=>/",
        '/->intake_party_id\s*=[^=]/',
        '/->party_id\s*=[^=]/',
        '/IntakeParty::create\s*\(/',
        '/IntakeParty::(?:query\(\)->)?(?:updateOrCreate|insert|firstOrCreate)\s*\(/',
    ];

    public function test_no_production_file_outside_the_allowlist_writes_intake_party_ownership(): void
    {
        $offenders = [];

        foreach ($this->productionFiles() as $relative => $contents) {
            if (array_key_exists($relative, self::ALLOWLIST)) {
                continue;
            }

            foreach (self::WRITE_PATTERNS as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $offenders[$relative][] = $pattern;
                }
            }
        }

        $this->assertSame([], $offenders, $this->explain($offenders));
    }

    /**
     * Database migrations are exempt from the pattern scan — moving the columns
     * is their job — but the ones that touch them must still be named, so the
     * contract release has a complete list.
     */
    public function test_every_migration_touching_a_party_column_is_a_consolidation_migration(): void
    {
        $unexpected = [];

        foreach ($this->files('app', '/Database\/migrations\/.*\.php$/') as $relative => $contents) {
            if (preg_match('/party_id/', $contents) !== 1) {
                continue;
            }
            // A migration that created the column in the first place, or one of
            // the 2026_07_29_* consolidation steps, is expected. Anything else
            // is a new migration reaching for a retired column.
            $isConsolidation = str_contains($relative, '2026_07_29_');
            $isHistorical = preg_match('/\/20(?:2[0-5]|26_0[1-7])/', $relative) === 1;
            $isNamedException = array_key_exists($relative, self::MIGRATION_ALLOWLIST);

            if (! $isConsolidation && ! $isHistorical && ! $isNamedException) {
                $unexpected[] = $relative;
            }
        }

        $this->assertSame([], $unexpected, "New migrations must not write party columns:\n".implode("\n", $unexpected));
    }

    /**
     * The allowlist must not rot: an entry naming a file that no longer exists
     * hides the fact that the cleanup already happened.
     */
    public function test_the_allowlist_has_no_stale_entries(): void
    {
        $missing = [];

        foreach (array_keys(self::ALLOWLIST) as $relative) {
            if (! is_file($this->root().'/'.$relative)) {
                $missing[] = $relative;
            }
        }

        $this->assertSame([], $missing, "Allowlisted files that no longer exist:\n".implode("\n", $missing));
    }

    /** @return array<string,string> */
    private function productionFiles(): array
    {
        // Migrations and their support classes are excluded here and covered by
        // the migration test above.
        return array_filter(
            $this->files('app', '/\.php$/'),
            fn (string $contents, string $relative): bool => ! str_contains($relative, 'Database/migrations/')
                && ! str_contains($relative, 'Database/Support/'),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @return array<string,string> relative path => contents */
    private function files(string $directory, string $pattern): array
    {
        $root = $this->root();
        $found = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string) $file);
            if (preg_match($pattern, $path) !== 1) {
                continue;
            }
            $found[ltrim(str_replace(str_replace('\\', '/', $root), '', $path), '/')] = (string) file_get_contents($path);
        }

        ksort($found);

        return $found;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @param array<string,list<string>> $offenders */
    private function explain(array $offenders): string
    {
        if ($offenders === []) {
            return '';
        }

        $lines = [
            'These files write intake-party ownership and are not allowlisted.',
            'The classification owns senders, supervisors, operators, the group and the allocation queue.',
            'Write classification_id instead — or, if this really is compatibility code, add the file to',
            self::class.'::ALLOWLIST with the reason and the release that removes it.',
            '',
        ];

        foreach ($offenders as $file => $patterns) {
            $lines[] = sprintf('  %s (matched: %s)', $file, implode(', ', $patterns));
        }

        return implode("\n", $lines);
    }
}
