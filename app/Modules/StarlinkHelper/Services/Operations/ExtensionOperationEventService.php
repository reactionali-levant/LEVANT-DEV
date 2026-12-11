<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolver;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentFollowUpService;
use Carbon\CarbonImmutable;

/**
 * An operation the Extension performed on Starlink, or saw the employee
 * perform on Starlink's own page, recorded against the person holding the
 * token.
 *
 * Success AND failure: a failed pause is as much a fact about the account as a
 * successful one, and the page is where somebody goes to find out why a line
 * did not stop.
 *
 * ## Which account
 *
 * The company login first, the device second — the order billing uses — and
 * across the whole estate, because the Extension rule lets the person operate
 * every account. An event that resolves to no LEVANT account is STILL
 * recorded, with the identifiers the Extension read: the operation happened on
 * Starlink whether or not LEVANT has a row for the line yet.
 *
 * Nothing about the resolution is returned. The reply confirms the event was
 * recorded and says nothing about which account, if any, it matched.
 *
 * ## When it happened
 *
 * The Extension's outbox may deliver an event days after the operation, so
 * the time is the client's `client_occurred_at` when `ClientOperationTime`
 * trusts it — the client's clock measured against LEVANT's through
 * `client_sent_at` — and otherwise the receipt time, marked as such. An
 * untrusted time never refuses the event: the operation is recorded either
 * way, and only its standing as evidence of ORDER differs.
 *
 * ## A replay is the same event
 *
 * An event id seen before is answered as a replay only for the same person
 * AND the same `OperationEventFingerprint` of what they sent. Anything else
 * under that id — another account, source, product, correlation or detail — is
 * `operation_event_reused`, never a quiet 200 that drops the new event.
 */
final readonly class ExtensionOperationEventService
{
    /** The event id is already recorded, for another person or another operation. */
    public const ERR_EVENT_REUSED = 'operation_event_reused';

    public function __construct(
        private OperationsAuthorizer $authorizer,
        private CompanyAliasResolver $aliases,
        private StarlinkOperationEventRecorder $recorder,
        private ReactivationPaymentFollowUpService $reactivationPayments,
    ) {}

    /**
     * @param  array<string,mixed>  $data  a validated `ReportOperationEventRequest`
     * @return StarlinkOperationEvent|string the event, or a refusal code
     */
    public function report(User $user, array $data): StarlinkOperationEvent|string
    {
        if (! $this->authorizer->mayOperate($user)) {
            return OperationsAuthorizer::ERR_FORBIDDEN;
        }

        $digest = OperationEventFingerprint::of($data);
        $clientTime = ClientOperationTime::assess(
            $this->text($data['client_occurred_at'] ?? null),
            $this->text($data['client_sent_at'] ?? null),
            CarbonImmutable::now(),
        );
        $device = (array) ($data['device'] ?? []);
        $identity = new ProviderDeviceIdentity(
            dishSerialNumber: $this->text($device['dish_serial_number'] ?? null),
            kitNumber: $this->text($device['kit_number'] ?? null),
            userTerminalId: $this->text($device['user_terminal_id'] ?? null),
        );

        $event = $this->recorder->record(
            eventUuid: (string) $data['event_id'],
            operation: (string) $data['operation'],
            source: (string) $data['source'],
            result: (string) $data['result'],
            account: $this->account($user, $data, $identity),
            performedBy: $user,
            identifiers: [
                'service_line_id' => $this->text($data['service_line_id'] ?? null),
                'serial_number' => $identity->dishSerialNumber,
                'acc_number' => $this->text($data['provider_account_reference'] ?? null),
            ],
            previousValue: $this->text($data['previous_value'] ?? null),
            newValue: $this->text($data['new_value'] ?? null),
            productId: $this->text($data['product_id'] ?? null),
            errorCode: $this->text($data['error_code'] ?? null),
            extensionVersion: $this->text($data['extension_version'] ?? null),
            correlationId: $this->text($data['correlation_id'] ?? null),
            details: $this->details((array) ($data['details'] ?? [])),
            clientDigest: $digest,
            clientTime: $clientTime,
        );

        $replayOfThis = (int) $event->performed_by_user_id === (int) $user->getKey()
            && is_string($event->client_digest)
            && hash_equals($event->client_digest, $digest);
        if (! $event->wasRecentlyCreated && ! $replayOfThis) {
            return self::ERR_EVENT_REUSED;
        }

        // A reactivation read back active may leave the supplier a payment.
        // Asked on a replay too: it is idempotent on the event, and a first
        // attempt that died after recording the event must not have lost it.
        $this->reactivationPayments->considerRecordedReactivation($event);

        return $event;
    }

    /** @param array<string,mixed> $data */
    private function account(User $user, array $data, ProviderDeviceIdentity $identity): ?StarlinkAccount
    {
        $emails = [];
        foreach ((array) ($data['alias_evidence'] ?? []) as $item) {
            $email = $this->text(is_array($item) ? ($item['email'] ?? null) : null);
            if ($email !== null) {
                $emails[] = $email;
            }
        }

        if ($emails !== []) {
            $alias = $this->aliases->resolve($emails);
            if ($alias->isResolved()) {
                // The exact string: `271` is never `M271`.
                $account = StarlinkAccount::query()->where('account_number', $alias->accountNumber())->first();
                if ($account !== null) {
                    return $account;
                }
            }
        }

        $resolution = $this->authorizer->resolveDevice($user, $identity);

        return $resolution->isMatched() ? $resolution->account : null;
    }

    /**
     * The details as stored: `effective_at` in UTC, one spelling, so the
     * explanation rule compares instants rather than strings.
     *
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function details(array $details): array
    {
        if (isset($details['effective_at']) && is_string($details['effective_at'])) {
            $details['effective_at'] = CarbonImmutable::parse($details['effective_at'])->utc()->format('Y-m-d\TH:i:s\Z');
        }

        return $details;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
