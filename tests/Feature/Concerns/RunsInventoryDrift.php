<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

/**
 * Ledgers, exports and drift reports as files, the way an administrator runs
 * them: every report here goes through the real artisan commands and is read
 * back from the JSON file `--out` wrote.
 */
trait RunsInventoryDrift
{
    private ?string $inventoryDirectory = null;

    protected function tearDownRunsInventoryDrift(): void
    {
        if ($this->inventoryDirectory === null) {
            return;
        }
        foreach (glob($this->inventoryDirectory.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->inventoryDirectory);
        $this->inventoryDirectory = null;
    }

    protected function inventoryPath(string $name): string
    {
        if ($this->inventoryDirectory === null) {
            $this->inventoryDirectory = sys_get_temp_dir().'/levant-inventory-'.bin2hex(random_bytes(6));
            mkdir($this->inventoryDirectory, 0700);
        }

        return $this->inventoryDirectory.'/'.$name;
    }

    /**
     * @param  list<array{0:string,1:string,2?:list<string>}>  $accounts  [number, scanned_at with offset, operation ids]
     * @param  int|string|null  $hermes  written into the ledger as given
     */
    protected function writeLedger(array $accounts, int|string|null $hermes = null, string $name = 'ledger.json'): string
    {
        $document = ['batch' => 'inventory-2026-11-20'];
        if ($hermes !== null) {
            $document['hermes_user_id'] = $hermes;
        }
        $document['accounts'] = array_map(static fn (array $a): array => [
            'account_number' => $a[0], 'scanned_at' => $a[1], 'sync_operation_ids' => $a[2] ?? [],
        ], $accounts);

        $path = $this->inventoryPath($name);
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * Runs the drift command and returns the report it wrote.
     *
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    protected function drift(string $ledger, array $options = []): array
    {
        $out = $this->inventoryPath('drift-'.bin2hex(random_bytes(4)).'.json');
        $exit = Artisan::call('accounts:inventory-drift', ['--ledger' => $ledger, '--out' => $out] + $options);
        $this->assertSame(0, $exit, 'the drift command refused: '.Artisan::output());
        $this->assertFileExists($out, 'the drift command reported success and wrote no report');

        return json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** @param array<string,mixed> $options */
    protected function driftRefusal(string $ledger, array $options = []): string
    {
        $exit = Artisan::call('accounts:inventory-drift', ['--ledger' => $ledger] + $options);
        $this->assertSame(1, $exit, 'the drift command accepted what it should refuse');

        return Artisan::output();
    }

    /** @return array<string,mixed> */
    protected function accountIn(array $report, string $number): array
    {
        foreach ($report['accounts'] as $account) {
            if ($account['account_number'] === $number) {
                return $account;
            }
        }
        $this->fail("account {$number} is missing from the drift report");
    }

    /** @return list<string> */
    protected function pathsOf(array $account): array
    {
        return array_values(array_unique(array_column($account['changes'], 'path')));
    }

    protected function exportInventory(string $name, ?string $accounts = null): string
    {
        $out = $this->inventoryPath($name);
        $exit = Artisan::call('accounts:inventory-export', ['--out' => $out] + ($accounts === null ? [] : ['--accounts' => $accounts]));
        $this->assertSame(0, $exit, 'the export refused: '.Artisan::output());

        return $out;
    }

    /** An ISO-8601 time with a +03:00 offset, the way a worker in Damascus writes it. */
    protected static function damascus(CarbonImmutable $instant): string
    {
        return $instant->setTimezone('+03:00')->format('Y-m-d\TH:i:sP');
    }
}
