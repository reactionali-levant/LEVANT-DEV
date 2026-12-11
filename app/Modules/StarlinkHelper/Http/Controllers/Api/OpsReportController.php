<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Services\DeviceIdentityResolver;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkHelper\Http\Requests\SendOpsReportRequest;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use App\Modules\StarlinkHelper\Services\Telegram\OpsReportTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * The operations report, delivered by us instead of by the browser.
 *
 * What this replaces: the ops extension posted straight to
 * `api.telegram.org/bot<TOKEN>/sendMessage` with the token written into a file
 * every employee unzips. The credential is now ours; the extension gets an
 * endpoint.
 *
 * The client sends a message. It does not send — and cannot send — a bot token,
 * a chat id, a thread id or any destination override; those are configuration,
 * and the Form Request refuses the parameters outright rather than ignoring
 * them.
 */
final class OpsReportController extends Controller
{
    private const MODULE = 'starlink';

    public function send(
        SendOpsReportRequest $request,
        OperationsAuthorizer $authorizer,
        OpsReportTelegramClient $telegram,
        AuditLogger $audit,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return $this->json(OperationsAuthorizer::ERR_FORBIDDEN, 403, __('platform.admin.forbidden'));
        }

        /*
         * Optional, but resolved when given: the report attributes itself to
         * the account the device belongs to — any account, under the Extension
         * rule (`OperationsAuthorizer`). A contradiction between the device's
         * own identifiers is refused and names no account; evidence that
         * resolves nowhere is `account_not_matched`. The response carries no
         * account data either way.
         */
        $identity = ProviderDeviceIdentity::fromRequest((array) $request->validated());
        $account = null;
        if ($identity->hasEvidence()) {
            $resolution = $authorizer->resolveDevice($user, $identity);
            if ($resolution->reason === DeviceIdentityResolver::CONFLICT) {
                return $this->json(
                    OperationsAuthorizer::ERR_IDENTITY_CONFLICT,
                    409,
                    'The device identifiers disagree about which account this is.',
                );
            }
            if (! $resolution->isMatched()) {
                return $this->json(OperationsAuthorizer::ERR_NOT_MATCHED, 404, 'No matching account.');
            }
            $account = $resolution->account;
        }

        $message = (string) $request->validated('message');
        if (mb_strlen($message) > $telegram->maxLength()) {
            // Refused, not truncated. Half an operations report reads exactly
            // like a whole one and nobody would know which half was missing.
            return $this->json('ops_report_too_long', 422, 'The report is too long to deliver.');
        }

        $result = $telegram->send($message);

        /*
         * The audit records that a report went, and enough to reconstruct
         * which one — never the body. An operations report names accounts,
         * financial state and operator actions; copying it into `audit_events`
         * would put it somewhere with a different retention and a different
         * audience. Length plus a digest identifies it if the same report ever
         * has to be matched against a chat message.
         */
        $metadata = [
            'account_id' => $account?->getKey(),
            'account_number' => $account?->account_number,
            'message_length' => mb_strlen($message),
            'message_sha256' => hash('sha256', $message),
            'telegram_message_id' => $result['message_id'],
        ];

        if (! $result['ok']) {
            $audit->error(self::MODULE, 'ops_report.failed', $user, $metadata + ['reason' => $result['code']]);

            return $this->json((string) $result['code'], 502, 'The report could not be delivered.');
        }

        $audit->success(self::MODULE, 'ops_report.sent', $user, $metadata);

        return response()->json(['outcome' => 'sent', 'message_id' => $result['message_id']]);
    }

    private function json(string $code, int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
