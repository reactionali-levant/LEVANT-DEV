<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * The raw Starlink snapshot, and nothing the browser decided.
 *
 * Every LEVANT meaning — which account, its number, its device type, its plan
 * value, its status, whether it may be written — is derived on the server. So
 * a key that ASSERTS one of those is refused outright rather than ignored, at
 * any depth: a client that believed it set the number while the server chose
 * another would have learned the wrong contract, and silently dropping the key
 * would let it keep believing.
 *
 * The version is exact. A snapshot shaped by another contract fails as
 * `provider_sync_snapshot_unsupported` instead of being read under this one.
 */
final class SyncProviderSnapshotRequest extends FormRequest
{
    /**
     * Derived on the server, never received.
     *
     * @var list<string>
     */
    public const CLIENT_DERIVED = [
        'levent_account_number',
        'account_number',
        'starlink_account_id',
        'device_type',
        'financial_value_amount',
        'financial_status',
        'package',
        'service_status',
        'provider_alias',
        'classification_id',
        'entity_id',
        'distribution_place_id',
        'allocation_status',
        'availability_status',
        'billing_account',
        'billing_account_to_write',
        'outcome',
        'mode',
    ];

    /** Identifiers as the operations routes accept them: no spaces, no URL, bounded. */
    private const IDENTIFIER = 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/';

    /** A provider product id, as the catalogue capture accepts one. */
    private const PRODUCT_ID = 'regex:/^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/';

    /** One petabyte: far past any pool, and inside a signed 64-bit integer. */
    private const MAX_BYTES = 1_000_000_000_000_000;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'snapshot_version' => ['required', 'integer'],
            'client_operation_id' => ['required', 'uuid'],
            // The recorded operation this sync follows, when it follows one.
            'correlation_id' => ['nullable', 'uuid'],
            'reviewed_upgrade_confirmation' => ['nullable', 'string', 'max:8192'],
            ...self::evidenceRules(),
        ];
    }

    /**
     * The snapshot's EVIDENCE — everything but the operation's own ids — under
     * a prefix, so another route that carries a snapshot (the LEVANT panel's
     * account-context, asking whether the account is synchronized) validates
     * it by these rules and no copy of them.
     *
     * @return array<string,mixed>
     */
    public static function evidenceRules(string $prefix = ''): array
    {
        $p = $prefix === '' ? '' : $prefix.'.';

        return [
            $p.'extension_version' => ['nullable', 'string', 'max:32'],
            $p.'observed_at' => ['required', 'date'],

            $p.'account' => ['present', 'array'],
            $p.'account.provider_account_reference' => ['nullable', 'string', self::IDENTIFIER],
            $p.'account.account_name' => ['nullable', 'string', 'max:255'],
            $p.'account.account_name_source' => ['nullable', Rule::in([ProviderSnapshot::NAME_FROM_ACCOUNT, ProviderSnapshot::NAME_FROM_SIGNED_IN_USER])],

            // Where each login was read. The list is bounded: two endpoints
            // report the signed-in user today.
            $p.'alias_evidence' => ['present', 'array', 'max:10'],
            $p.'alias_evidence.*.source' => ['required', 'string', 'regex:/^[a-z_]{1,32}$/'],
            $p.'alias_evidence.*.email' => ['required', 'string', 'max:254'],

            $p.'service_line' => ['nullable', 'array'],
            $p.'service_line.service_line_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.account_reference_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.terminal_status' => ['required_with:'.$p.'service_line', Rule::in([
                ProviderSnapshot::TERMINAL_SELECTED,
                ProviderSnapshot::TERMINAL_NONE,
                ProviderSnapshot::TERMINAL_AMBIGUOUS,
            ])],
            $p.'service_line.terminal' => ['nullable', 'array', 'required_if:'.$p.'service_line.terminal_status,'.ProviderSnapshot::TERMINAL_SELECTED],
            $p.'service_line.terminal.dish_serial_number' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.terminal.kit_number' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.terminal.user_terminal_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.subscription' => ['nullable', 'array'],
            $p.'service_line.subscription.product_id' => ['nullable', 'string', 'max:128'],
            $p.'service_line.subscription.product_description' => ['nullable', 'string', 'max:255'],
            $p.'service_line.subscription.subscription_reference_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.subscription.delayed_product_id' => ['nullable', 'string', 'max:128'],
            // Omitted is unread; explicit null is provider evidence of no end.
            $p.'service_line.subscription.end_date' => ['sometimes', 'nullable', 'string', 'max:40', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/'],
            $p.'service_line.subscription.can_resume_service' => ['sometimes', 'nullable', 'boolean'],
            $p.'service_line.subscription.active' => ['nullable', 'boolean'],
            $p.'service_line.subscription.is_suspended' => ['nullable', 'boolean'],
            $p.'service_line.subscription.is_paused' => ['nullable', 'boolean'],
            // Raw Starlink flags. The server decides what a Standby line means;
            // a client never sends a status for it.
            $p.'service_line.subscription.is_standby' => ['nullable', 'boolean'],
            $p.'service_line.subscription.is_standby_pending' => ['nullable', 'boolean'],
            // A data-block (Priority) line's pool, raw. Absent from a line
            // that has none, and from every extension before 0.16.0.
            $p.'service_line.subscription.data_pool_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.subscription.delayed_data_pool_id' => ['nullable', 'string', self::IDENTIFIER],
            $p.'service_line.subscription.consume_from_pool' => ['nullable', 'boolean'],

            $p.'billing' => ['nullable', 'array'],
            $p.'billing.account_reference' => ['nullable', 'string', self::IDENTIFIER],
            $p.'billing.billing_day_of_month' => ['nullable', 'integer', 'between:1,31'],
            $p.'billing.previous_due_date' => ['nullable', 'string', 'max:40'],
            $p.'billing.next_due_date' => ['nullable', 'string', 'max:40'],

            $p.'billing_contacts' => ['nullable', 'array'],
            $p.'billing_contacts.mailboxes' => ['nullable', 'array', 'max:20'],
            $p.'billing_contacts.mailboxes.*' => ['string', 'max:254'],

            // The line's data pool, read with its own GET: the recurring
            // blocks (`reservedDataBlocks`) and this cycle's (`dataBlocks`).
            // A failed read says so HERE, as `read_error`, not in
            // `read_errors` — whose sources an older server validates, and
            // would refuse the whole sync over.
            $p.'data_pool' => ['nullable', 'array'],
            $p.'data_pool.data_pool_id' => ['required_with:'.$p.'data_pool', 'string', self::IDENTIFIER],
            $p.'data_pool.read_error' => ['nullable', 'string', 'regex:/^[a-z0-9_:.-]{1,64}$/'],
            $p.'data_pool.base_product_id' => ['nullable', 'string', 'max:128', self::PRODUCT_ID],
            $p.'data_pool.data_product_type' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z]+$/'],
            $p.'data_pool.usage_limit_bytes' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_BYTES],
            $p.'data_pool.automatic_top_up' => ['nullable', 'boolean'],
            $p.'data_pool.recurring' => ['nullable', 'array', 'max:20'],
            $p.'data_pool.recurring.*.product_id' => ['required', 'string', 'max:128', self::PRODUCT_ID],
            $p.'data_pool.recurring.*.units' => ['required', 'integer', 'min:0', 'max:10000'],
            $p.'data_pool.recurring.*.unit_bytes' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_BYTES],
            $p.'data_pool.current_cycle' => ['nullable', 'array', 'max:40'],
            $p.'data_pool.current_cycle.*.product_id' => ['required', 'string', 'max:128', self::PRODUCT_ID],
            $p.'data_pool.current_cycle.*.count' => ['required', 'integer', 'min:0', 'max:10000'],
            $p.'data_pool.current_cycle.*.bytes' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_BYTES],
            $p.'data_pool.current_cycle.*.type' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z]+$/'],
            $p.'data_pool.current_cycle.*.starts_at' => ['nullable', 'string', 'max:40'],
            $p.'data_pool.current_cycle.*.expires_at' => ['nullable', 'string', 'max:40'],

            // Why Starlink holds the ACCOUNT back: its category numbers, read
            // with their own GET (extension 0.22.0). Like the pool, a failed
            // read is `read_error` here, never a `read_errors` source.
            $p.'suspensions' => ['nullable', 'array'],
            $p.'suspensions.categories' => ['nullable', 'array', 'max:20'],
            $p.'suspensions.categories.*' => ['integer', 'between:-1,1000'],
            $p.'suspensions.read_error' => ['nullable', 'string', 'regex:/^[a-z0-9_:.-]{1,64}$/'],

            // Which reads FAILED. A reason is a short code the extension
            // chose — never a URL, a response body or an exception message.
            $p.'read_errors' => ['present', 'array', 'max:20'],
            $p.'read_errors.*.source' => ['required', Rule::in(ProviderSnapshot::SOURCES)],
            $p.'read_errors.*.reason' => ['required', 'string', 'regex:/^[a-z0-9_:.-]{1,64}$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $refused = self::derivedKeysIn($this->all());
        if ($refused !== []) {
            throw new HttpResponseException(response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => array_fill_keys($refused, ['This value is decided by the server and may not be sent.']),
            ], 422));
        }

        $version = $this->input('snapshot_version');
        if ($version !== null && (string) $version !== (string) ProviderSnapshot::VERSION) {
            throw new HttpResponseException(response()->json([
                'code' => 'provider_sync_snapshot_unsupported',
                'message' => 'This extension version sends a snapshot this server does not accept.',
                'supported_version' => ProviderSnapshot::VERSION,
            ], 422));
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }

    /**
     * Every path at which a server-derived key appears, however deep.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    public static function derivedKeysIn(array $data, string $prefix = ''): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_string($key) && in_array($key, self::CLIENT_DERIVED, true)) {
                $found[] = $path;
            }
            if (is_array($value)) {
                $found = [...$found, ...self::derivedKeysIn($value, $path)];
            }
        }

        return $found;
    }
}
