<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A person's explicit review, never a fabricated provider operation. */
final class ProviderUpgradeReview
{
    public function __construct(private ProviderSyncAccess $access, private AccountCapabilities $capabilities, private PlatformPermissionService $permissions) {}

    public function mayReview(User $actor, StarlinkAccount $account): bool
    {
        return $this->access->mayIdentify($actor, (int) $account->id)
            && ! $this->capabilities->isRestricted($actor) && $this->capabilities->canViewSensitive($actor)
            && $this->permissions->allows($actor, PlatformPermissionService::PLANS_MANAGE);
    }

    public function revision(StarlinkAccount $account): string
    {
        return hash('sha256', json_encode([$account->getRawOriginal('updated_at'), $account->getRawOriginal('manual_package_confirmed_at'),
            (int) DB::table('provider_upgrade_review_states')->where('starlink_account_id', $account->id)->lockForUpdate()->value('generation')], JSON_THROW_ON_ERROR));
    }

    public function invalidateConflicts(StarlinkAccount $account, ProviderSnapshot $snapshot): void
    {
        $state = DB::table('provider_upgrade_review_states')->where('starlink_account_id', $account->id)->lockForUpdate()->first();
        if ($state === null) {
            DB::table('provider_upgrade_review_states')->insert(['starlink_account_id' => $account->id, 'generation' => 0, 'evidence_digest' => $snapshot->evidenceDigest()]);
        } elseif ($state->evidence_digest !== $snapshot->evidenceDigest()) {
            DB::table('provider_upgrade_review_states')->where('starlink_account_id', $account->id)
                ->update(['generation' => DB::raw('generation + 1'), 'evidence_digest' => $snapshot->evidenceDigest()]);
        }
        DB::table('provider_upgrade_reviews')->where('starlink_account_id', $account->id)->whereNull('invalidated_at')
            ->where(fn ($q) => $q->where('evidence_digest', '!=', $snapshot->evidenceDigest())
                ->orWhere('account_revision', '!=', $this->revision($account))
                ->orWhere('operation_watermark', '!=', $this->watermark($account, $snapshot)))
            ->update(['invalidated_at' => now()]);
    }

    public function watermark(StarlinkAccount $account, ProviderSnapshot $snapshot): int
    {
        return (int) StarlinkOperationEvent::query()->where('starlink_account_id', $account->id)
            ->where(fn ($q) => $q->where('service_line_id', $snapshot->serviceLineId)->orWhereNull('service_line_id'))
            ->whereIn('operation', [StarlinkOperationEvent::OP_DATA_BLOCK_CHANGE, StarlinkOperationEvent::OP_SERVICE_PLAN_CHANGE,
                StarlinkOperationEvent::OP_SUBSCRIPTION_UPDATE, StarlinkOperationEvent::OP_SERVICE_REACTIVATE])
            ->where('result', '!=', StarlinkOperationEvent::RESULT_FAILURE)->orderByDesc('id')->lockForUpdate()->value('id');
    }

    public function find(StarlinkAccount $account, ProviderSnapshot $snapshot): ?object
    {
        if ($snapshot->observedAt === null) {
            return null;
        }

        return DB::table('provider_upgrade_reviews')->where('starlink_account_id', $account->id)
            ->whereNull('invalidated_at')->where('account_revision', $this->revision($account))
            ->where('service_line_id', $snapshot->serviceLineId)->where('evidence_digest', $snapshot->evidenceDigest())
            ->where('commercial_plan_id', $account->commercial_plan_id)->where('commercial_plan_price_id', $account->commercial_plan_price_id)
            ->where('operation_watermark', $this->watermark($account, $snapshot))
            ->where('reviewed_at', '<=', $snapshot->observedAt)->where('expires_at', '>', now())
            ->where('expires_at', '>', $snapshot->observedAt)->orderByDesc('id')->first();
    }

    private function scope(User $actor, StarlinkAccount $account, ProviderSnapshot $snapshot, array $match): array
    {
        return ['actor' => $actor->id, 'account' => $account->id, 'line' => $snapshot->serviceLineId,
            'digest' => $snapshot->evidenceDigest(), 'from_plan' => $account->commercial_plan_id,
            'from_price' => $account->commercial_plan_price_id, 'to_plan' => $match['plan_id'],
            'to_price' => $match['price_id'], 'mapping' => $match['mapping_id'],
            'watermark' => $this->watermark($account, $snapshot), 'account_revision' => $this->revision($account)];
    }

    public function challenge(User $actor, StarlinkAccount $account, ProviderSnapshot $snapshot, array $match): array
    {
        $expires = now()->addMinutes(5);

        return ['token' => Crypt::encryptString(json_encode($this->scope($actor, $account, $snapshot, $match) + ['expires' => $expires->timestamp], JSON_THROW_ON_ERROR)),
            'account_number' => (string) $account->account_number, 'service_line_id' => $snapshot->serviceLineId,
            'from_plan' => $this->label($account->commercial_plan_id, $account->commercial_plan_price_id),
            'to_plan' => $this->label($match['plan_id'], $match['price_id']), 'expires_at' => $expires->toISOString()];
    }

    private function label(?int $planId, ?int $priceId): array
    {
        $plan = CommercialPlan::find($planId);
        $price = CommercialPlanPrice::find($priceId);

        return ['name' => $plan?->name_ar, 'price_minor' => $price?->sell_price_minor, 'currency' => $price?->currency];
    }

    public function accepts(User $actor, StarlinkAccount $account, ProviderSnapshot $snapshot, array $match): bool
    {
        if (! $this->mayReview($actor, $account) || $snapshot->reviewedUpgradeConfirmation === null || $snapshot->observedAt === null
            || $snapshot->observedAt->isBefore(now()->subMinutes(5)) || $snapshot->observedAt->isAfter(now()->addSeconds(30))) {
            return false;
        }
        if (base64_encode(base64_decode($snapshot->reviewedUpgradeConfirmation, true) ?: '') !== $snapshot->reviewedUpgradeConfirmation) {
            return false;
        }
        try {
            $payload = json_decode(Crypt::decryptString($snapshot->reviewedUpgradeConfirmation), true, 16, JSON_THROW_ON_ERROR);
            $expires = $payload['expires'] ?? 0;
            unset($payload['expires']);

            return is_int($expires) && $expires > now()->timestamp && $payload === $this->scope($actor, $account, $snapshot, $match);
        } catch (Throwable) {
            return false;
        }
    }

    /** Inside the account-locked binding transaction, immediately before its write. */
    public function record(User $actor, StarlinkAccount $account, ProviderSnapshot $snapshot, array $match): int
    {
        $expiry = now()->addDays(35);
        foreach ($snapshot->dataPool['current_cycle'] ?? [] as $block) {
            if (! empty($block['expires_at'])) {
                $end = CarbonImmutable::parse($block['expires_at']);
                if ($end->lessThan($expiry)) {
                    $expiry = $end;
                }
            }
        }

        return DB::table('provider_upgrade_reviews')->insertGetId([
            'starlink_account_id' => $account->id, 'reviewed_by_user_id' => $actor->id,
            'service_line_id' => $snapshot->serviceLineId, 'evidence_digest' => $snapshot->evidenceDigest(),
            'commercial_plan_id' => $match['plan_id'], 'commercial_plan_price_id' => $match['price_id'],
            'operation_watermark' => $this->watermark($account, $snapshot), 'sync_operation_id' => $snapshot->clientOperationId,
            'reviewed_at' => now(), 'expires_at' => $expiry, 'account_revision' => $this->revision($account),
        ]);
    }
}
