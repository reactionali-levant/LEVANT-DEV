<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Modules\Accounts\Services\Plans\ProviderProductCatalogCaptureService;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/** Captures the provider's read-only plan options for the admin catalogue. */
final class ProviderProductCatalogCaptureController extends Controller
{
    public function store(Request $request, OperationsAuthorizer $authorizer, ProviderProductCatalogCaptureService $capture): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $authorizer->mayOperate($user)) {
            return response()->json(['code' => OperationsAuthorizer::ERR_FORBIDDEN], 403);
        }

        $data = $request->validate([
            'products' => ['required', 'array', 'max:32'],
            'products.*.product_id' => ['required', 'string', 'max:128', 'regex:/^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/'],
            'products.*.name' => ['nullable', 'string', 'max:255'],
            'products.*.description' => ['nullable', 'string', 'max:300'],
            'products.*.currency' => ['nullable', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            // A data block's size and the role change-options gave it: evidence
            // for the person who classifies it, never a type by themselves.
            'products.*.data_amount_bytes' => ['nullable', 'integer', 'min:1', 'max:100000000000000'],
            'products.*.data_role' => ['nullable', 'string', Rule::in(ProviderProductCatalogCaptureService::DATA_ROLES)],
        ]);

        return response()->json(['captured' => $capture->capture($user, array_values($data['products']))]);
    }
}
