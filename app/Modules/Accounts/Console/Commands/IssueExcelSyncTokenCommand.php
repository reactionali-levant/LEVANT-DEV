<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * php artisan accounts:issue-excel-sync-token <user-email>
 *
 * Mints the one credential the workbook holds. The plaintext is printed once
 * and only its hash is stored, exactly like the extension's token.
 *
 * The token carries a single ability and therefore reaches a single endpoint.
 * It is not an account for the workbook: it acts AS the named person, so every
 * row it writes is scope-checked and audited against them. Revoking is
 * `--revoke`, and disabling the user revokes it implicitly like any other
 * token.
 *
 * The operator stores the value in Windows Credential Manager, which is where
 * the workbook already reads it from. It must never be pasted into a cell, a
 * workbook setting or a VBA module.
 */
final class IssueExcelSyncTokenCommand extends Command
{
    protected $signature = 'accounts:issue-excel-sync-token
                            {email : The person the token acts as}
                            {--name=excel-sync : A label shown beside the token}
                            {--ttl-days=90 : How many days the token stays valid}
                            {--revoke : Revoke every Excel-sync token this person holds and issue nothing}';

    protected $description = 'Issue (or revoke) the Excel workbook sync token for a user.';

    public function __construct(private readonly AuditLogger $audit)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user with email {$email}.");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            return $this->revoke($user);
        }

        if ($user->isDisabled()) {
            $this->error('That account is disabled. Enable it first, or issue the token to somebody else.');

            return self::FAILURE;
        }

        $ttlDays = max(1, (int) $this->option('ttl-days'));
        $label = (string) $this->option('name');

        $token = $user->createToken(
            name: $label,
            abilities: [ExcelAccountSyncService::ABILITY],
            expiresAt: now()->addDays($ttlDays),
        );

        $this->audit->success('accounts', 'excel_sync.token_issued', $user, [
            'target_user_id' => $user->id,
            'label' => $label,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ]);

        $this->info('Token issued. Copy it now — it will NOT be shown again:');
        $this->line('');
        $this->line($token->plainTextToken);
        $this->line('');
        $this->comment("Acts as: {$user->email}");
        $this->comment('Ability: '.ExcelAccountSyncService::ABILITY);
        $this->comment('Expires: '.($token->accessToken->expires_at?->toIso8601String() ?? 'never'));
        $this->comment('Store it in Windows Credential Manager. Never in a cell, a setting or VBA source.');

        return self::SUCCESS;
    }

    private function revoke(User $user): int
    {
        $revoked = 0;
        foreach ($user->tokens as $token) {
            /** @var PersonalAccessToken $token */
            if (in_array(ExcelAccountSyncService::ABILITY, (array) $token->abilities, true)) {
                $token->delete();
                $revoked++;
            }
        }

        $this->audit->success('accounts', 'excel_sync.token_revoked', $user, [
            'target_user_id' => $user->id,
            'revoked' => $revoked,
        ]);

        $this->info("Revoked {$revoked} Excel-sync token(s) for {$user->email}.");

        return self::SUCCESS;
    }
}
