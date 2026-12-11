<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Services\Identity\BotSenderProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Turn a resolved Telegram roster into bot-ready senders.
 *
 * The file this reads is produced by `tools/telegram-sender-import/resolve.py`,
 * which is the only thing that talks to Telegram. That separation is the point:
 * an external lookup that can rate-limit, time out or return a channel where a
 * person was expected has no business holding a database transaction open, and
 * the intermediate CSV is reviewable by a human before anything is written.
 *
 * A dry run is the default and prints exactly what an apply would do, because
 * both ask the same service the same question. `--apply` is the only thing that
 * writes.
 */
final class ImportBotSendersCommand extends Command
{
    protected $signature = 'intake:import-bot-senders
        {file : resolved CSV from tools/telegram-sender-import/resolve.py}
        {--classification= : the Classification id every row belongs to}
        {--apply : actually write. Without it this only reports}
        {--extend-existing-scopes : allow adding a branch to somebody who already exists}
        {--actor= : id or email of the administrator this runs as}';

    protected $description = 'Provision bot-only Telegram senders from a resolved roster (dry run unless --apply).';

    /** The columns the resolver writes, and the only ones read here. */
    private const REQUIRED = ['entity', 'telegram_username', 'telegram_user_id', 'display_name', 'resolution_status'];

    public function handle(BotSenderProvisioningService $provisioning): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }

        $classification = Classification::query()->find((int) $this->option('classification'));
        if ($classification === null) {
            $this->error('Pass --classification=<id> naming a Classification that exists.');

            return self::FAILURE;
        }
        if (! $classification->is_active) {
            $this->error("Classification {$classification->id} is not active.");

            return self::FAILURE;
        }

        $actor = $this->resolveActor();
        if ($actor === null) {
            $this->error('Pass --actor=<id|email> naming an administrator.');

            return self::FAILURE;
        }

        $rows = $this->readCsv($path);
        if ($rows === []) {
            $this->error('The file has no rows, or is missing one of: '.implode(', ', self::REQUIRED));

            return self::FAILURE;
        }

        $extend = (bool) $this->option('extend-existing-scopes');
        $apply = (bool) $this->option('apply');

        // Entities once, by exact name, never fuzzily. A name that does not
        // match is a row that fails, not a row that guesses.
        $entities = Entity::query()
            ->where('classification_id', $classification->getKey())
            ->get()
            ->keyBy(fn (Entity $e): string => $this->fold((string) $e->name));

        $seenTelegram = [];
        $report = [];
        $totals = ['ready' => 0, 'existing' => 0, 'invalid' => 0, 'conflicts' => 0];

        foreach ($rows as $index => $row) {
            $line = $index + 2;   // 1-based, past the header
            $entityName = trim((string) ($row['entity'] ?? ''));
            $username = trim((string) ($row['telegram_username'] ?? ''));
            $telegramId = trim((string) ($row['telegram_user_id'] ?? ''));
            $displayName = trim((string) ($row['display_name'] ?? ''));

            [$status, $reason] = $this->preflight(
                $row, $entityName, $telegramId, $displayName, $entities, $seenTelegram,
            );

            if ($status === null) {
                $entity = $entities[$this->fold($entityName)];
                $seenTelegram[$telegramId] = $entityName;

                $verdict = $apply
                    ? $provisioning->apply($actor, $classification, $entity, $telegramId, $displayName, $extend)
                    : $provisioning->inspect($classification, $entity, $telegramId, $extend);

                $status = $verdict['status'];
                $reason = $verdict['reason'];
            }

            $report[] = [$line, $entityName, $username, $telegramId, $displayName, $status, $reason ?? ''];
            $totals[$this->bucket($status)]++;
        }

        $this->table(['ROW', 'ENTITY', 'USERNAME', 'TELEGRAM ID', 'NAME', 'STATUS', 'REASON'], $report);
        $this->newLine();
        $this->line(sprintf(
            'ready %d   existing %d   invalid %d   conflicts %d',
            $totals['ready'], $totals['existing'], $totals['invalid'], $totals['conflicts'],
        ));

        if (! $apply) {
            $this->newLine();
            $this->comment('Dry run. Nothing was written. Re-run with --apply once the table reads correctly.');
        }

        // A file with anything wrong in it exits non-zero, so a scripted run
        // cannot report success over a page of refusals.
        return $totals['invalid'] + $totals['conflicts'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Everything decidable without touching the estate.
     *
     * @param  array<string,string>  $row
     * @param  Collection<string,Entity>  $entities
     * @param  array<string,string>  $seenTelegram
     * @return array{0:?string,1:?string} status and reason, or [null, null] to continue
     */
    private function preflight(
        array $row,
        string $entityName,
        string $telegramId,
        string $displayName,
        $entities,
        array $seenTelegram,
    ): array {
        $resolution = trim((string) ($row['resolution_status'] ?? ''));
        if ($resolution !== '' && $resolution !== 'ok') {
            // The resolver already said this one is not a person. Never guessed at.
            return [BotSenderProvisioningService::STATUS_INVALID, $row['resolution_error'] ?: $resolution];
        }
        if ($entityName === '') {
            return [BotSenderProvisioningService::STATUS_INVALID, 'entity_missing'];
        }
        if (preg_match('/^\d{1,32}$/', $telegramId) !== 1) {
            return [BotSenderProvisioningService::STATUS_INVALID, 'telegram_user_id_invalid'];
        }
        if ($displayName === '') {
            // Explicit rather than substituted: a blank name would become the
            // account name and the allow-list label for good.
            return [BotSenderProvisioningService::STATUS_INVALID, 'display_name_missing'];
        }
        if (! $entities->has($this->fold($entityName))) {
            return [BotSenderProvisioningService::STATUS_INVALID, 'entity_not_found_in_classification'];
        }
        if (array_key_exists($telegramId, $seenTelegram)) {
            $reason = $seenTelegram[$telegramId] === $entityName
                ? 'duplicate_row_in_file'
                : 'same_telegram_id_two_entities';

            return [BotSenderProvisioningService::STATUS_CONFLICT, $reason];
        }

        return [null, null];
    }

    private function bucket(string $status): string
    {
        return match ($status) {
            BotSenderProvisioningService::STATUS_READY,
            BotSenderProvisioningService::STATUS_CREATED,
            BotSenderProvisioningService::STATUS_SCOPE_ADDED => 'ready',
            BotSenderProvisioningService::STATUS_ALREADY_PRESENT => 'existing',
            BotSenderProvisioningService::STATUS_INVALID => 'invalid',
            default => 'conflicts',
        };
    }

    /** Exact comparison, with only whitespace and case folded away. */
    private function fold(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    private function resolveActor(): ?User
    {
        $raw = trim((string) $this->option('actor'));
        if ($raw === '') {
            return null;
        }

        $actor = ctype_digit($raw)
            ? User::query()->find((int) $raw)
            : User::query()->where('email', mb_strtolower($raw))->first();

        return $actor !== null && $actor->isAdmin() ? $actor : null;
    }

    /** @return list<array<string,string>> */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);

            return [];
        }

        // A UTF-8 BOM on the first header would otherwise make that column
        // unfindable by name, which reads as "the file is missing a column".
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map(fn ($h): string => mb_strtolower(trim((string) $h)), $header);

        foreach (self::REQUIRED as $column) {
            if (! in_array($column, $header, true)) {
                fclose($handle);

                return [];
            }
        }

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }
            $rows[] = array_combine(
                $header,
                array_pad(array_slice($line, 0, count($header)), count($header), ''),
            );
        }
        fclose($handle);

        return $rows;
    }
}
