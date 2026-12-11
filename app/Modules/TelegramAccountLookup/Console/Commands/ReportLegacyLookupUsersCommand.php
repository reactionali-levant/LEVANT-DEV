<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Console\Commands;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Console\Command;

/**
 * Read-only mapping report for Levant Link lookup users.
 *
 * Takes a CSV exported from Levant Link (`telegram_chat_id,email`) and reports
 * what would happen if each row were applied here. It writes nothing: no link
 * is created, changed or removed, and it takes no database credentials for the
 * other system — the operator exports the two columns and hands over a file.
 *
 * Every row lands in exactly one bucket:
 *
 *   ready          the email matches a live HELPER user with no chat id yet
 *   already_linked same email, same chat id — nothing to do
 *   conflict_user  that chat id is already linked to a DIFFERENT HELPER user
 *   conflict_chat  that user already has a DIFFERENT chat id
 *   unmatched      no HELPER user with that email
 *   disabled       user exists but is disabled
 *   no_permission  user exists but cannot use the lookup bot
 *   invalid        the row itself is malformed
 *
 * Only `ready` rows are safe to apply, and even those are applied by hand
 * through the admin page so the fresh-2FA requirement is not bypassed. The
 * conflict buckets are the ones that need a human decision: overwriting a
 * HELPER link automatically would silently move an identity from one employee
 * to another.
 */
final class ReportLegacyLookupUsersCommand extends Command
{
    protected $signature = 'telegram-lookup:report-legacy-users
        {file : CSV path with a telegram_chat_id,email header}
        {--json : Emit JSON instead of a table}';

    protected $description = 'Report (never apply) how Levant Link lookup users would map onto HELPER users.';

    public function __construct(private readonly PlatformPermissionService $permissions)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return self::FAILURE;
        }

        $rows = $this->readCsv($path);
        if ($rows === []) {
            $this->error('No usable rows. Expected a header with telegram_chat_id and email columns.');

            return self::FAILURE;
        }

        $results = [];
        $seenChatIds = [];

        foreach ($rows as $line => $row) {
            $chatId = trim((string) ($row['telegram_chat_id'] ?? ''));
            $email = mb_strtolower(trim((string) ($row['email'] ?? '')));

            if ($chatId === '' || $email === '' || preg_match('/^\d{1,32}$/', $chatId) !== 1) {
                $results[] = $this->result($line, $chatId, $email, 'invalid', 'malformed chat id or empty email');

                continue;
            }
            if (isset($seenChatIds[$chatId])) {
                $results[] = $this->result($line, $chatId, $email, 'invalid', 'chat id repeated within the file');

                continue;
            }
            $seenChatIds[$chatId] = true;

            $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($user === null) {
                $results[] = $this->result($line, $chatId, $email, 'unmatched', 'no HELPER user with this email');

                continue;
            }

            $chatOwner = User::query()->where('telegram_chat_id', $chatId)->first();
            if ($chatOwner !== null && $chatOwner->id !== $user->id) {
                $results[] = $this->result(
                    $line, $chatId, $email, 'conflict_user',
                    "chat id already linked to {$chatOwner->email}",
                );

                continue;
            }
            if ($user->telegram_chat_id !== null && $user->telegram_chat_id !== $chatId) {
                $results[] = $this->result(
                    $line, $chatId, $email, 'conflict_chat',
                    'user already linked to a different chat id',
                );

                continue;
            }
            if ($user->telegram_chat_id === $chatId) {
                $results[] = $this->result($line, $chatId, $email, 'already_linked', 'nothing to do');

                continue;
            }
            if ($user->isDisabled()) {
                $results[] = $this->result($line, $chatId, $email, 'disabled', 'enable the user first');

                continue;
            }
            // The platform's permission service, not Gate: these keys are not
            // registered as Gate abilities, so `can()` would answer false for
            // everyone and mark every row no_permission.
            if (! $this->permissions->allows($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE)) {
                $results[] = $this->result(
                    $line, $chatId, $email, 'no_permission',
                    'grant lookup access before linking',
                );

                continue;
            }

            $results[] = $this->result($line, $chatId, $email, 'ready', 'link by hand from the admin page');
        }

        return $this->option('json') ? $this->emitJson($results) : $this->emitTable($results);
    }

    /**
     * @return array<int,array<string,string>> keyed by 1-based line number
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $header = null;
        $rows = [];
        $line = 0;

        while (($fields = fgetcsv($handle)) !== false) {
            $line++;
            if ($fields === [null] || $fields === []) {
                continue;
            }
            $fields = array_map(fn ($v): string => trim((string) $v), $fields);

            if ($header === null) {
                $header = array_map(
                    fn (string $v): string => mb_strtolower(preg_replace('/^\x{FEFF}/u', '', $v) ?? $v),
                    $fields,
                );

                continue;
            }
            if (count($fields) < count($header)) {
                $fields = array_pad($fields, count($header), '');
            }
            $rows[$line] = array_combine($header, array_slice($fields, 0, count($header)));
        }
        fclose($handle);

        if ($header === null || ! in_array('telegram_chat_id', $header, true) || ! in_array('email', $header, true)) {
            return [];
        }

        return $rows;
    }

    /** @return array<string,string|int> */
    private function result(int $line, string $chatId, string $email, string $bucket, string $note): array
    {
        return [
            'line' => $line,
            // The chat id is echoed so the operator can act on the row; this is
            // their own export, read back to them.
            'telegram_chat_id' => $chatId,
            'email' => $email,
            'outcome' => $bucket,
            'note' => $note,
        ];
    }

    /** @param list<array<string,string|int>> $results */
    private function emitJson(array $results): int
    {
        $this->line((string) json_encode([
            'summary' => $this->summary($results),
            'rows' => $results,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** @param list<array<string,string|int>> $results */
    private function emitTable(array $results): int
    {
        $this->table(['line', 'chat id', 'email', 'outcome', 'note'], array_map('array_values', $results));

        $this->newLine();
        $this->info('Summary');
        foreach ($this->summary($results) as $bucket => $count) {
            $this->line(sprintf('  %-15s %d', $bucket, $count));
        }

        $this->newLine();
        $this->warn('Nothing was changed. Apply `ready` rows from the admin page, which requires fresh 2FA.');
        $this->warn('Every conflict_* and unmatched row needs an explicit human decision.');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string,string|int>>  $results
     * @return array<string,int>
     */
    private function summary(array $results): array
    {
        $counts = [];
        foreach ($results as $row) {
            $bucket = (string) $row['outcome'];
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
