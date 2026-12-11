<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Responses;

use App\Modules\StarlinkHelper\Services\Operations\BillingTargetResolver;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;

/**
 * The answer when `BillingTargetResolver` names no account.
 *
 * One mapping for every route that asks it — the billing reservation and the
 * Extension's account context — so the two cannot drift into telling a client
 * different things about the same evidence. Each refusal names nothing: not
 * the other account, not its number.
 */
final class UnresolvedOperationsTarget
{
    public static function for(string $code): JsonResponse
    {
        return match ($code) {
            OperationsAuthorizer::ERR_IDENTITY_CONFLICT => self::json($code, 409, 'The device identifiers disagree about which account this is.'),
            BillingTargetResolver::ERR_DEVICE_REGISTERED_ELSEWHERE => self::json($code, 409, 'This device is registered on another account. No billing mailbox was reserved.'),
            BillingTargetResolver::ERR_ALIAS_AMBIGUOUS => self::json($code, 409, 'The signed-in logins name more than one account.'),
            BillingTargetResolver::ERR_ALIAS_MISSING => self::json($code, 422, 'No company login was found for this Starlink account.'),
            default => self::json(OperationsAuthorizer::ERR_NOT_MATCHED, 404, 'No matching account.'),
        };
    }

    private static function json(string $code, int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
