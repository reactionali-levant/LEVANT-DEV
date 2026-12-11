<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only: who is who around one request, and which identity data disagrees.
 *
 *     php artisan intake:verify-identities --identifier=m903
 *     php artisan intake:verify-identities --submission=ABC123
 *     php artisan intake:verify-identities --telegram-id=123456789
 *     php artisan intake:verify-identities --username=@someone
 *     php artisan intake:verify-identities --all
 *
 * Exactly one selector per run. `--identifier` resolves the way the bot does
 * (`AccountIdentifierResolver`: account number, serial, UT, KIT or ACC, exact
 * and case-insensitive), then lists the requests filed against that device —
 * newest first, `--limit` of them. `--username` searches the only place a
 * Telegram username is stored: `intake_submissions.sender_username`, as
 * Telegram reported it when the request was filed; it identifies nobody.
 *
 * Safe on production. Every query is a SELECT, and while the command runs the
 * connection refuses any write statement outright, so a future change cannot
 * quietly turn a diagnostic into a repair. Exits non-zero when it finds an
 * ERROR, so the result can be read from a script as well as a screen. Ids,
 * roles, chats and states only — no names, emails, notes or money.
 *
 * `intake:verify-platform-identities` is the estate-wide gate on roles and
 * grants; this adds the question it does not ask — do the chats agree — and
 * the per-request view an incident needs.
 */
final class VerifyIntakeIdentitiesCommand extends Command
{
    protected $signature = 'intake:verify-identities
        {--identifier= : an account number, serial, UT, KIT or ACC — resolved the way the bot does}
        {--submission= : a request id or reference}
        {--telegram-id= : a numeric Telegram chat id}
        {--username= : a Telegram username as stored on requests (with or without @)}
        {--all : every active linked Sender, Supervisor and Operator, without a request}
        {--limit=20 : how many requests to show, newest first}
        {--json : machine-readable output}';

    protected $description = 'Read-only: report Intake Sender/Supervisor/Operator identity drift around a request, device or chat.';

    public function handle(IntakeIdentityVerifier $verifier): int
    {
        $selectors = array_filter([
            'identifier' => $this->option('identifier'),
            'submission' => $this->option('submission'),
            'telegram-id' => $this->option('telegram-id'),
            'username' => $this->option('username'),
            'all' => $this->option('all') ? true : null,
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== false);

        if (count($selectors) !== 1) {
            $this->error('Give exactly one of --identifier, --submission, --telegram-id, --username or --all.');

            return self::INVALID;
        }
        $limit = max(1, min(200, (int) $this->option('limit')));

        $armed = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && preg_match('/^\s*(insert|update|delete|replace|upsert|alter|create|drop|truncate)\b/i', $query) === 1) {
                throw new RuntimeException('intake:verify-identities is read-only and refused a write statement.');
            }
        });

        try {
            $report = match (array_key_first($selectors)) {
                'identifier' => $verifier->forIdentifier((string) $selectors['identifier'], $limit),
                'submission' => $verifier->forSubmission((string) $selectors['submission']),
                'telegram-id' => $verifier->forTelegramId((string) $selectors['telegram-id'], $limit),
                'username' => $verifier->forUsername((string) $selectors['username'], $limit),
                default => $verifier->forEstate(),
            };
        } finally {
            $armed = false;
        }

        $findings = IntakeIdentityVerifier::allFindings($report);
        $errors = $findings->where('level', IntakeIdentityVerifier::ERROR)->count();
        $warnings = $findings->where('level', IntakeIdentityVerifier::WARNING)->count();

        if ($this->option('json')) {
            $this->line((string) json_encode(
                $report + ['summary' => ['errors' => $errors, 'warnings' => $warnings]],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
            ));
        } else {
            $this->render($report);
            $this->line('');
            $this->line(sprintf('SUMMARY: %d error(s), %d warning(s). Read-only — nothing was written.', $errors, $warnings));
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string,mixed> $report */
    private function render(array $report): void
    {
        $this->line('intake:verify-identities — READ-ONLY. '.json_encode($report['query'], JSON_UNESCAPED_UNICODE));

        if (array_key_exists('account', $report)) {
            $this->section('ACCOUNT');
            $account = $report['account']['account'];
            match ($report['account']['outcome']) {
                'matched' => $this->status('OK', sprintf(
                    'account #%d %s (matched by %s) · device %s · service %s · classification %s · entity %s · place %s',
                    $account['id'], $account['account_number'], $report['account']['matched_by'],
                    $this->text($account['device_type']), $this->text($account['service_status']),
                    $this->text($account['classification_id']), $this->text($account['entity_id']),
                    $this->text($account['distribution_place_id']),
                )),
                'ambiguous' => $this->status('WARNING', 'the identifier matches more than one account; none is chosen — requests are listed by the identifier as typed'),
                default => $this->status('WARNING', 'no account matches this identifier; requests are listed by the identifier as typed'),
            };
        }

        foreach (['users' => 'USER', 'senders' => 'SENDER ROW', 'supervisors' => 'SUPERVISOR ROW', 'operators' => 'OPERATOR ROW'] as $key => $label) {
            foreach ($report[$key] ?? [] as $row) {
                $this->section($label.' #'.$row['id']);
                $this->identity($key, $row);
            }
        }

        if (array_key_exists('submissions', $report)) {
            if ($report['submissions'] === []) {
                $this->section('REQUESTS');
                $this->line('  none found');
            }
            foreach ($report['submissions'] as $submission) {
                $this->submission($submission);
            }
        }
    }

    /** @param array<string,mixed> $s */
    private function submission(array $s): void
    {
        $this->section(sprintf(
            'REQUEST #%d %s · %s (revision %d) · status %s · approval %s%s',
            $s['id'], $s['reference'], $s['command'], $s['command_revision'], $s['status'], $s['approval_status'],
            $s['deleted'] ? ' · DELETED' : '',
        ));
        $this->line(sprintf(
            '  classification %s · entity %s · filed %s · created_by_user_id %s · sender_telegram_id %s',
            $this->text($s['classification_id']), $this->text($s['entity_id']), $this->text($s['created_at']),
            $this->text($s['created_by_user_id']), $this->text($s['sender_telegram_id']),
        ));
        $this->line('  sender_username (as Telegram reported it at filing) '.$this->text($s['sender_username']));
        $this->line(sprintf(
            '  approved_by_supervisor_id %s · rejected_by_supervisor_id %s',
            $this->text($s['approved_by_supervisor_id']), $this->text($s['rejected_by_supervisor_id']),
        ));

        $c = $s['conversion'];
        $this->line($c === null ? '  conversion: none' : sprintf(
            '  conversion: revision %d %s → %s by user %s / operator %s at %s (%s)',
            $c['revision'], $c['from'], $c['to'], $this->text($c['converted_by_user_id']),
            $this->text($c['converted_by_operator_id']), $this->text($c['at']),
            $c['is_current'] ? 'produced the current command' : 'NOT the current revision',
        ));

        if ($s['creator'] !== null) {
            $this->line('  CREATOR '.$this->userLine($s['creator']));
        }
        foreach ($s['senders'] as $row) {
            $this->line('  SENDER ROW #'.$row['id']);
            $this->identity('senders', $row, '    ');
        }
        foreach ($s['supervisors'] as $row) {
            $this->line('  SUPERVISOR ROW #'.$row['id']);
            $this->identity('supervisors', $row, '    ');
        }
        $this->findings($s['findings'], '  ');
    }

    /** @param array<string,mixed> $row */
    private function identity(string $kind, array $row, string $indent = '  '): void
    {
        if ($kind === 'users') {
            $this->line($indent.$this->userLine($row));

            return;
        }

        $this->line(sprintf(
            '%suser %s · telegram_id %s · %s%s',
            $indent, $this->text($row['user_id']), $this->text($row['telegram_id']),
            $row['is_active'] ? 'active' : 'inactive',
            isset($row['classification_id']) ? ' · classification '.$this->text($row['classification_id']) : '',
        ));
        if (($row['user'] ?? null) !== null) {
            $this->line($indent.'linked '.$this->userLine($row['user']));
        }
        if (($row['decision'] ?? null) !== null) {
            $d = $row['decision'];
            $this->line(sprintf(
                '%sdecision: %s · receives a card: %s · a press from chat %s resolves to %s',
                $indent,
                $d['may_approve'] ? 'may approve' : 'refused ('.$d['refusal'].')',
                $d['receives_card'] ? 'yes' : 'no',
                $this->text($d['press_from_chat']),
                $d['press_resolves_to_row'] === null ? 'NO Supervisor row («ليس ضمن نطاق إشرافك»)' : 'row #'.$d['press_resolves_to_row'],
            ));
        }
        $this->findings($row['findings'] ?? [], $indent);
    }

    /** @param list<array{level:string,code:string,detail:string}> $findings */
    private function findings(array $findings, string $indent): void
    {
        if ($findings === []) {
            $this->status('OK', 'no inconsistency found', $indent);

            return;
        }
        foreach ($findings as $finding) {
            $this->status($finding['level'], $finding['code'].' — '.$finding['detail'], $indent);
        }
    }

    private function status(string $level, string $text, string $indent = '  '): void
    {
        $line = $indent.'['.$level.'] '.$text;
        match ($level) {
            IntakeIdentityVerifier::ERROR => $this->error($line),
            IntakeIdentityVerifier::WARNING => $this->warn($line),
            default => $this->info($line),
        };
    }

    /** @param array<string,mixed> $user */
    private function userLine(array $user): string
    {
        return sprintf(
            'user %d · role %s · %s · telegram_chat_id %s',
            $user['id'], $this->text($user['role']), $user['enabled'] ? 'enabled' : 'DISABLED', $this->text($user['telegram_chat_id']),
        );
    }

    private function section(string $title): void
    {
        $this->line('');
        $this->line($title);
    }

    private function text(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return $value === null || $value === '' ? '—' : (string) $value;
    }
}
