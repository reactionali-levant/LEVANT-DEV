<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Http\Requests\ChangeAccountCommercialPlanRequest;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChangePreview;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The account edit form's plan change: the plans it may choose, the warning
 * for one of them, and the change itself.
 *
 * Every route resolves the account through `AccountScopeResolver` first, so an
 * account outside the actor's scope and one that does not exist are the same
 * 404, and the service decides the permission (`mayChange()`) on each call.
 */
final class AccountCommercialPlanController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'account_not_found' => 404,
        'account_plan_change_busy' => 409,
        'account_plan_change_stale' => 409,
        'commercial_plan_unavailable' => 422,
        'account_plan_unchanged' => 422,
        'account_plan_configuration_owned' => 422,
    ];

    /** What a person reads; the code is what a client branches on. */
    private const MESSAGES = [
        'permission_denied' => 'تغيير باقة الحساب يحتاج صلاحية إدارة الباقات ورؤية البيانات المالية.',
        'account_not_found' => 'الحساب غير موجود.',
        'account_plan_change_busy' => 'هذا الحساب عليه طلب تغيير باقة أو تفعيل قيد التنفيذ. أكمله أولاً؛ لم يتغيّر شيء.',
        'account_plan_change_stale' => 'تغيّرت باقة الحساب أو سعر الباقة الجديدة منذ عرض التحذير. راجع التحذير من جديد؛ لم يتغيّر شيء.',
        'commercial_plan_unavailable' => 'هذه الباقة غير متاحة الآن أو ليس لها سعر حالي بالدولار. لم يتغيّر شيء.',
        'account_plan_unchanged' => 'الحساب على هذه الباقة أصلاً.',
        'account_plan_configuration_owned' => 'باقة هذا الحساب مسعّرة بتهيئة بلوكات، ولا تُغيَّر من هنا.',
    ];

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AccountScopeResolver $scope,
        private readonly AccountCommercialPlanChange $change,
        private readonly AccountCommercialPlanChangePreview $preview,
    ) {}

    public function options(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $this->change->mayChange($actor)) {
            return $this->fail('permission_denied');
        }
        if ($this->findInScope($actor, $id) === null) {
            return $this->fail('account_not_found');
        }

        return response()->json(['options' => $this->change->options()]);
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['commercial_plan_id' => ['required', 'integer', 'min:1']]);
        $actor = $this->actor($request);
        if (! $this->change->mayChange($actor)) {
            return $this->fail('permission_denied');
        }
        $account = $this->findInScope($actor, $id);
        if ($account === null) {
            return $this->fail('account_not_found');
        }

        try {
            return response()->json(['preview' => $this->preview->for($actor, $account, (int) $data['commercial_plan_id'])]);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function update(ChangeAccountCommercialPlanRequest $request, int $id): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validated();

        try {
            // Permission before scope, as on the reads; both refusals are audited.
            if (! $this->change->mayChange($actor)) {
                $this->change->refuse($actor, $id, 'permission_denied');
            }
            $account = $this->findInScope($actor, $id) ?? $this->change->refuse($actor, $id, 'account_not_found');
            $account = $this->change->apply($actor, (int) $account->id, (int) $data['commercial_plan_id'], (int) $data['commercial_plan_price_id'], [
                'commercial_plan_id' => self::intOrNull($data['expected_commercial_plan_id']),
                'commercial_plan_price_id' => self::intOrNull($data['expected_commercial_plan_price_id']),
                'commercial_price_quote_id' => self::intOrNull($data['expected_commercial_price_quote_id']),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json(['account' => [
            'id' => (int) $account->id,
            'commercial_plan_id' => (int) $account->commercial_plan_id,
            'commercial_plan_price_id' => (int) $account->commercial_plan_price_id,
        ]]);
    }

    private function findInScope(User $actor, int $id): ?StarlinkAccount
    {
        if (! $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_VIEW)) {
            return null;
        }

        return $this->scope->apply(StarlinkAccount::query(), $actor)->whereKey($id)->first();
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => self::MESSAGES[$code] ?? 'تعذّر تغيير الباقة.'], self::ERROR_STATUS[$code] ?? 422);
    }
}
