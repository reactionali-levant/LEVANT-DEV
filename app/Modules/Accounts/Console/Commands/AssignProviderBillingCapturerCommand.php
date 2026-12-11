<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;

/**
 * Give one person the right to record supplier cost for one billing mailbox.
 *
 * The second half of the capture authority. `provider-billing.capture` says the
 * person may capture at all; a row here says which mailbox — and the supplier's
 * claim about which Starlink login they are signed into only ever selects among
 * these.
 *
 * A console command rather than an admin page, deliberately, for tonight: the
 * set changes when a supplier is onboarded, which is rarely, and a page to
 * manage four rows is a surface to secure for no benefit. If the set starts
 * moving weekly, that is when it earns a page.
 *
 *   php artisan accounts:assign-provider-billing-capturer supplier@example.com bg.6
 *   php artisan accounts:assign-provider-billing-capturer supplier@example.com bg.6 --revoke
 */
final class AssignProviderBillingCapturerCommand extends Command
{
    protected $signature = 'accounts:assign-provider-billing-capturer
                            {target : Exact numeric user ID or exact email}
                            {billing_account : A billing mailbox key or address, e.g. bg.6 or bg-6@example.com}
                            {--revoke : Deactivate the assignment instead of creating it}';

    protected $description = 'Assign (or revoke) a billing mailbox a person may record provider billing for.';

    public function handle(AuditLogger $audit): int
    {
        $targetValue = trim((string) $this->argument('target'));
        $target = ctype_digit($targetValue)
            ? User::query()->whereKey((int) $targetValue)->first()
            : User::query()->where('email', mb_strtolower($targetValue))->first();

        if ($target === null || $target->isDisabled()) {
            $this->error('Target must be an existing active user selected by exact ID or email.');

            return self::FAILURE;
        }

        // Accepts the address as well as the key, because the operator is
        // reading a Starlink mailbox off a screen and `bg-6@…` is what it says.
        $key = BillingAccountKey::tryParseMailbox((string) $this->argument('billing_account'));
        if ($key === null) {
            $this->error('Billing account must parse as bg.<day> or bg.<day>.<NN> (an address is accepted).');

            return self::FAILURE;
        }

        $revoking = (bool) $this->option('revoke');

        $row = ProviderBillingCapturer::query()->firstOrNew([
            'user_id' => $target->id,
            'billing_account' => $key->value,
        ]);
        $row->is_active = ! $revoking;
        $row->save();

        $audit->success('accounts', $revoking
            ? 'provider_billing.capturer.revoked'
            : 'provider_billing.capturer.assigned', null, [
                'target_user_id' => $target->id,
                'billing_account' => $key->value,
                'via' => 'console',
            ]);

        $this->info(sprintf(
            '%s %s for user #%d (%s).',
            $revoking ? 'Revoked' : 'Assigned',
            $key->value,
            $target->id,
            $target->email,
        ));

        $this->line('Remember the other half: php artisan platform:grant-explicit-permission '
            .$target->email.' provider-billing.capture');

        return self::SUCCESS;
    }
}
