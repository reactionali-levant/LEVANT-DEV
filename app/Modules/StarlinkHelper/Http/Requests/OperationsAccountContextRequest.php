<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What the Extension's LEVANT panel may say about the page it is on: the
 * signed-in company logins, the device the service line describes, and the
 * product that line is on.
 *
 * The same evidence a billing reservation sends, minus the day, so
 * `BillingTargetResolver` answers both the same way. The login is REQUIRED
 * here: this route is new, its only client always reads the logins, and a
 * device-only lookup would name an account the login does not.
 *
 * A LEVANT identifier is refused, never ignored. The panel exists to show what
 * LEVANT decides about this page; a client able to say which account it means
 * — or what LEVANT holds for it — could make the panel describe an account the
 * evidence does not name.
 */
final class OperationsAccountContextRequest extends FormRequest
{
    /**
     * Keys only the server may derive. Present at the top level, any of them
     * is a `validation_error` naming it.
     */
    public const SERVER_DERIVED = [
        'account_number', 'account_id', 'starlink_account_id', 'levent_account_number',
        'billing_account', 'billing_email', 'financial_status', 'financial_value_amount',
        'service_status', 'package', 'payment_due_date', 'classification_id', 'entity_id',
        'distribution_place_id', 'user_id', 'last_synced_at',
        // How a product is known is the SERVER's word (0.10.8): a client that
        // could say `known_product_id` could make a description a write target.
        'source', 'plan_source', 'confidence', 'trusted_for_provider_write', 'provider_plan', 'offered_plans',
    ];

    /** The only keys an offered product carries; anything else is refused by name. */
    public const OFFERED_PRODUCT_KEYS = ['product_id', 'product_description'];

    /** A change-options read lists a handful; the observed one listed seven. */
    public const OFFERED_MAX = 24;

    /** Coarse only. The person and the account are authorised in the controller. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        return [
            // Present, possibly empty: no company login on the page is an
            // answer (`alias_missing`), not a reason to look the device up.
            'alias_evidence' => ['present', 'array', 'max:10'],
            'alias_evidence.*.source' => ['required', 'string', 'regex:/^[a-z_]{1,32}$/'],
            'alias_evidence.*.email' => ['required', 'string', 'max:254'],

            // Validation of the account the login names, across the estate.
            'dish_serial_number' => ['nullable', 'string', 'max:64'],
            'kit_number' => ['nullable', 'string', 'max:64'],
            'user_terminal_id' => ['nullable', 'string', 'max:64'],

            // Metadata. Never used to identify.
            'account_reference_id' => ['nullable', 'string', 'max:64'],

            // The SELECTED line's product, raw, as Starlink reported it. The
            // server says which LEVANT plan it is (`ProviderPlanValue`) so the
            // panel can compare it with what LEVANT recorded; a client never
            // says which plan anything is (`package` above is refused).
            'product_id' => ['nullable', 'string', 'max:128'],
            'product_description' => ['nullable', 'string', 'max:255'],

            // The products Starlink OFFERS this line (change-options), raw:
            // which LEVANT package each is, so a Standby reactivation can
            // restore the package LEVANT recorded through the server's own
            // mapping — the client keeps no table of its own.
            'offered_products' => ['sometimes', 'array', 'max:'.self::OFFERED_MAX],
            'offered_products.*.product_id' => ['required', 'string', 'max:128'],
            'offered_products.*.product_description' => ['nullable', 'string', 'max:255'],

            // The whole snapshot the page read — the body a Provider Sync
            // sends, minus the operation's ids — so LEVANT can say whether the
            // account is synchronized by the sync's own decision
            // (`ProviderConvergence`). Validated by the sync's rules, not a
            // copy of them; an older Extension sends none.
            'provider_snapshot' => ['sometimes', 'nullable', 'array'],
            ...(is_array($this->input('provider_snapshot')) ? [
                'provider_snapshot.snapshot_version' => ['required', 'integer'],
                ...SyncProviderSnapshotRequest::evidenceRules('provider_snapshot'),
            ] : []),
        ];
    }

    /** The snapshot, as Provider Sync reads one; null when the page sent none. */
    public function providerSnapshot(): ?ProviderSnapshot
    {
        $snapshot = $this->validated('provider_snapshot');

        return is_array($snapshot) ? ProviderSnapshot::fromValidated($snapshot) : null;
    }

    /** @return list<array{product_id:string,product_description:?string}> */
    public function offeredProducts(): array
    {
        return array_values(array_map(static fn (array $item): array => [
            'product_id' => (string) $item['product_id'],
            'product_description' => isset($item['product_description']) ? (string) $item['product_description'] : null,
        ], (array) ($this->validated('offered_products') ?? [])));
    }

    /** @return list<string> */
    public function aliasEmails(): array
    {
        $evidence = $this->validated('alias_evidence');

        return array_values(array_map(static fn (array $item): string => (string) $item['email'], (array) $evidence));
    }

    protected function prepareForValidation(): void
    {
        foreach (self::SERVER_DERIVED as $key) {
            if ($this->has($key)) {
                $this->refuseKey($key);
            }
        }
        // Inside the snapshot, at any depth, exactly what a sync refuses.
        $snapshot = $this->input('provider_snapshot');
        if (is_array($snapshot)) {
            foreach (SyncProviderSnapshotRequest::derivedKeysIn($snapshot, 'provider_snapshot') as $path) {
                $this->refuseKey($path);
            }
            $version = $snapshot['snapshot_version'] ?? null;
            if ($version !== null && (string) $version !== (string) ProviderSnapshot::VERSION) {
                throw new HttpResponseException(response()->json([
                    'code' => 'provider_sync_snapshot_unsupported',
                    'message' => 'This extension version sends a snapshot this server does not accept.',
                    'supported_version' => ProviderSnapshot::VERSION,
                ], 422));
            }
        }
        // An offered product is a closed object: its id and Starlink's words.
        // A `package`, a `source` or anything else beside them is a client
        // naming the plan — refused, never ignored.
        $offered = $this->input('offered_products');
        if (is_array($offered)) {
            foreach ($offered as $index => $item) {
                foreach (is_array($item) ? array_keys($item) : [] as $key) {
                    if (! in_array($key, self::OFFERED_PRODUCT_KEYS, true)) {
                        $this->refuseKey('offered_products.'.$index.'.'.$key);
                    }
                }
            }
        }
    }

    private function refuseKey(string $key): never
    {
        throw new HttpResponseException(response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => [$key => ['The server derives this; it may not be sent.']],
        ], 422));
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
