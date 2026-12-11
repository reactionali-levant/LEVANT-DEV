<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class PendingClassificationService
{
    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /** @return array{items:list<array<string,mixed>>,meta:array<string,int>} */
    public function list(User $actor, int $page = 1, int $perPage = 50): array
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || ! $this->permissions->hasExplicitPermission($canonical, PlatformPermissionService::ACCOUNTS_IMPORT)) {
            throw new InvalidArgumentException('permission_denied');
        }
        $query = StarlinkAccount::query()
            ->whereNotNull('starlink_accounts.pending_classification_hash')
            ->whereNotNull('starlink_accounts.pending_classification_name')
            ->select(['starlink_accounts.pending_classification_hash', 'starlink_accounts.pending_classification_name'])
            ->selectRaw('COUNT(*) AS account_count')
            // ready_count retired with the queue: whether a mapped account
            // becomes issuable stock is a deliberate `جاهز للتفعيل` status
            // decision now, not a side effect of mapping.
            ->groupBy('starlink_accounts.pending_classification_hash', 'starlink_accounts.pending_classification_name')
            ->orderBy('starlink_accounts.pending_classification_name');
        $result = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => $result->getCollection()->map(fn (StarlinkAccount $row): array => [
                'key' => $row->pending_classification_hash,
                'name' => $row->pending_classification_name,
                'account_count' => (int) $row->getAttribute('account_count'),
            ])->values()->all(),
            'meta' => [
                'page' => $result->currentPage(),
                'per_page' => $result->perPage(),
                'total' => $result->total(),
                'last_page' => $result->lastPage(),
            ],
        ];
    }

    /**
     * Files a group of pending-classification accounts under a classification.
     *
     * Restated for V2: mapping answers exactly one question — which
     * classification these rows belong to — and writes exactly that. The old
     * implementation also decided queue membership (available/disabled, order
     * conflicts, bucket walks); the queue is gone, and pool membership is a
     * deliberate `جاهز للتفعيل` status decision made per account, never a
     * side effect of a mapping click.
     *
     * @return array{mapped:int,classification_id:int}
     */
    public function map(User $actor, string $pendingHash, int $classificationId): array
    {
        try {
            return DB::transaction(function () use ($actor, $pendingHash, $classificationId): array {
                $canonical = User::query()->lockForUpdate()->find($actor->id);
                if ($canonical === null || ! $this->permissions->hasExplicitPermission($canonical, PlatformPermissionService::ACCOUNTS_IMPORT)) {
                    throw new InvalidArgumentException('permission_denied');
                }
                $classification = Classification::query()->lockForUpdate()->find($classificationId);
                if ($classification === null) {
                    throw new InvalidArgumentException('classification_not_found');
                }
                $accounts = StarlinkAccount::query()
                    ->where('pending_classification_hash', $pendingHash)
                    ->orderBy('id')->lockForUpdate()->get();
                if ($accounts->isEmpty()) {
                    throw new InvalidArgumentException('pending_classification_not_found');
                }

                /*
                 * The legacy allocation_order is cleared with the mapping.
                 *
                 * The V1 unique index (classification_id, device_type,
                 * allocation_order) survives the compatibility window, and a
                 * dead position carried into the target classification can
                 * collide with an equally dead position already there — a
                 * refusal over two numbers nothing reads any more. Pending
                 * rows are CHECK-bound to activated|disabled, so no 'available'
                 * row (whose CHECK requires an order) can reach this write.
                 */
                StarlinkAccount::query()->whereKey($accounts->modelKeys())->update([
                    'classification_id' => $classification->id,
                    'allocation_order' => null,
                    'pending_classification_name' => null,
                    'pending_classification_hash' => null,
                ]);

                $result = [
                    'mapped' => $accounts->count(),
                    'classification_id' => $classification->id,
                ];
                $this->audit->success('accounts', 'accounts.pending_classification_mapped', $canonical, [
                    'pending_classification_hash' => $pendingHash,
                    'pending_classification_name' => $accounts->first()->pending_classification_name,
                    'classification_id' => $classification->id,
                    'result' => $result,
                ]);

                return $result;
            }, 3);
        } catch (InvalidArgumentException $e) {
            $this->audit->denied('accounts', 'accounts.pending_classification_map_denied', $actor, [
                'pending_classification_hash' => $pendingHash,
                'reason' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
