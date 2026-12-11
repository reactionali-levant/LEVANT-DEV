<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 *  POST /api/accounts/starlink-accounts/bulk/selection (auth + 2fa.verified)
 *  POST /api/accounts/starlink-accounts/bulk/preview   (auth + 2fa.verified)
 *  POST /api/accounts/starlink-accounts/bulk/apply     (auth + 2fa.verified + 2fa.fresh:15)
 *
 * One change to 1–100 selected accounts. The body names the accounts by id and
 * the change by one operation of a closed list; every decision — who may, which rows,
 * whether each row can take it — is `AccountBulkEditService`'s, taken again on
 * apply whatever the preview said. A preview is never an authorization.
 */
final class AccountBulkEditController extends Controller
{
    /** Service error code => HTTP status, as the one-row edit answers them. */
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'hierarchy_outside_scope' => 403,
        AccountBulkRefused::NOT_FOUND => 404,
        'classification_not_found' => 404,
        'entity_not_found' => 404,
        'distribution_place_not_found' => 404,
        // The plan's price moved since the preview: the one-row change's own status.
        'account_plan_change_stale' => 409,
    ];

    public function __construct(private readonly AccountBulkEditService $bulk) {}

    /** Which of a kept selection a bulk edit would take now; reads only. */
    public function selection(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.AccountBulkOperation::MAX_ROWS],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        try {
            return response()->json($this->bulk->selection($this->actor($request), array_map('intval', $data['ids'])));
        } catch (InvalidArgumentException $e) {
            return $this->refusal($e);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        [$ids, $operation] = $this->validated($request, applying: false);

        try {
            return response()->json($this->bulk->preview($this->actor($request), $ids, $operation));
        } catch (InvalidArgumentException $e) {
            return $this->refusal($e);
        }
    }

    public function apply(Request $request): JsonResponse
    {
        [$ids, $operation, $previewToken] = $this->validated($request, applying: true);

        try {
            return response()->json($this->bulk->apply($this->actor($request), $ids, $operation, $previewToken));
        } catch (InvalidArgumentException $e) {
            return $this->refusal($e);
        }
    }

    /**
     * The shape, before anything is read: ids and one operation with a value
     * of that operation's shape. Duplicate ids are refused rather than folded,
     * so a selection is exactly the rows it names.
     *
     * `preview_token` is the server's, issued by the preview of a notes append
     * or a plan and required by its apply (AccountBulkNotesBasis,
     * AccountBulkPlanBasis). Anywhere else a client sending one is refused by
     * name rather than ignored.
     *
     * @return array{0:list<int>,1:AccountBulkOperation,2:?string}
     */
    private function validated(Request $request, bool $applying): array
    {
        $request->validate([
            'operation' => ['required', 'string', Rule::in(AccountBulkOperation::KINDS)],
        ]);
        $operation = (string) $request->input('operation');

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.AccountBulkOperation::MAX_ROWS],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            ...match ($operation) {
                AccountBulkOperation::SERVICE_STATUS => ['value' => ['required', 'string', 'max:120']],
                AccountBulkOperation::LOCATION => [
                    'value' => ['required', 'array'],
                    'value.classification_id' => ['required', 'integer', 'min:1'],
                    'value.entity_id' => ['required', 'integer', 'min:1'],
                    // Present, so a client that forgets the key is refused
                    // rather than read as "move to the Entity with no Place".
                    'value.distribution_place_id' => ['present', 'nullable', 'integer', 'min:1'],
                ],
                AccountBulkOperation::OWNERSHIP_TYPE,
                AccountBulkOperation::ACCOUNT_TYPE,
                AccountBulkOperation::FINANCIAL_STATUS => ['value' => ['present', 'nullable', 'string', 'max:120']],
                AccountBulkOperation::NOTES => [
                    'value' => ['required', 'array'],
                    'value.mode' => ['required', 'string', Rule::in(AccountBulkOperation::NOTES_MODES)],
                    // A clear names no text: a client sending one has not
                    // said which it meant, and is refused rather than guessed.
                    'value.text' => [
                        'nullable', 'string', 'max:'.AccountBulkOperation::NOTES_MAX,
                        'prohibited_if:value.mode,'.AccountBulkOperation::NOTES_CLEAR,
                    ],
                ],
                // The date's day becomes the billing day; a date that does not
                // exist is refused by name (invalid_due_date), not rolled over.
                AccountBulkOperation::DUE_DATE => ['value' => ['required', 'string', 'max:10']],
                // A mailbox the allocator's grammar reads (invalid_billing_account); never cleared in bulk.
                AccountBulkOperation::BILLING_ACCOUNT => ['value' => ['required', 'string', 'max:64']],
                AccountBulkOperation::PLAN => ['value' => ['required', 'integer', 'min:1']],
            },
        ]);

        $ids = array_map('intval', $data['ids']);
        try {
            $bulk = AccountBulkOperation::from($operation, $data['value'] ?? null);
        } catch (InvalidArgumentException $e) {
            abort(response()->json(['code' => $e->getMessage()], 422));
        }

        $bound = $bulk->isAppend() || $bulk->kind === AccountBulkOperation::PLAN;
        $token = $request->validate([
            'preview_token' => $applying && $bound ? ['required', 'string', 'max:16384'] : ['prohibited'],
        ])['preview_token'] ?? null;

        return [$ids, $bulk, $token];
    }

    private function refusal(InvalidArgumentException $e): JsonResponse
    {
        $code = $e->getMessage();
        $body = ['code' => $code];
        if ($e instanceof AccountBulkRefused && $e->rows !== []) {
            $body['rows'] = $e->rows;
        }

        return response()->json($body, self::ERROR_STATUS[$code] ?? 422);
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
