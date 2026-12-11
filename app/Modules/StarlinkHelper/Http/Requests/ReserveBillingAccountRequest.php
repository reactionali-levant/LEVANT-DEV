<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What a client may say about a billing allocation: which account, which day.
 *
 * "Which account" is the signed-in company login's raw email evidence, with
 * the device identifiers as validation — see `BillingTargetResolver`.
 *
 * And nothing else. `billing_account` is deliberately absent and deliberately
 * REFUSED rather than ignored — an ignored parameter reads to a future
 * maintainer like an accepted one, and the whole point of moving allocation
 * server-side is that the browser cannot choose the mailbox.
 */
final class ReserveBillingAccountRequest extends FormRequest
{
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
            /*
             * WHICH DEVICE, as the provider's service line describes it.
             *
             * This was `account_number`, and the extension filled it with the
             * provider's `ACC-…`. A device can be transferred and its ACC
             * changes when it is, so that value identified the device only
             * until the first time it actually moved — and the failure looked
             * like a permissions problem.
             *
             * With alias evidence they are VALIDATION: optional, and checked
             * against the account the login names. Without it (an older
             * extension) at least one is required (`withValidator` below) and
             * the server picks the account from them in the order dish
             * serial, KIT, UT.
             */
            /*
             * WHICH ACCOUNT, as the signed-in Starlink login names it — raw
             * emails with where each was read. The server parses them
             * (`CompanyAliasResolver`); the client never sends the number.
             * Absent means an extension that predates it, identified by the
             * device as before.
             */
            'alias_evidence' => ['nullable', 'array', 'max:10'],
            'alias_evidence.*.source' => ['required', 'string', 'regex:/^[a-z_]{1,32}$/'],
            'alias_evidence.*.email' => ['required', 'string', 'max:254'],

            'dish_serial_number' => ['nullable', 'string', 'max:64'],
            'kit_number' => ['nullable', 'string', 'max:64'],
            'user_terminal_id' => ['nullable', 'string', 'max:64'],

            // Metadata. Carried for provider context and never used to identify.
            'account_reference_id' => ['nullable', 'string', 'max:64'],

            // As Starlink reports it. Normalised by BillingAccountKey — 29, 30
            // and 31 are administered as 28 — so the range is the calendar's,
            // not the rule's.
            'billing_day' => ['required', 'integer', 'min:1', 'max:31'],
        ];
    }

    /**
     * The signed-in emails, or null when the client sent no alias evidence.
     *
     * @return list<string>|null
     */
    public function aliasEmails(): ?array
    {
        $evidence = $this->validated('alias_evidence');
        if (! is_array($evidence)) {
            return null;
        }

        return array_values(array_map(static fn (array $item): string => (string) $item['email'], $evidence));
    }

    /**
     * Alias evidence, or at least one device identifier — or there is nothing
     * to identify with.
     *
     * A dedicated rule rather than `required_without_all` on each of the three,
     * because that spelling produces three separate messages for one missing
     * thing and names `account_number`-shaped keys the client did not send.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if (is_array($this->input('alias_evidence'))) {
                return;
            }
            foreach (['dish_serial_number', 'kit_number', 'user_terminal_id'] as $key) {
                if (is_string($this->input($key)) && trim((string) $this->input($key)) !== '') {
                    return;
                }
            }
            $v->errors()->add('dish_serial_number', __('platform.validation_error'));
        });
    }

    protected function prepareForValidation(): void
    {
        /*
         * The hard boundary, enforced before validation rather than after.
         *
         * A client that sends `billing_account` is not making a mistake we
         * should silently tidy up — it is trying to choose a mailbox, which is
         * the one thing this API exists to take away from it. Refusing loudly
         * means the attempt shows up in a test and in a log instead of looking
         * like it worked.
         */
        foreach (['billing_account', 'billing_email', 'chat_id', 'thread_id'] as $forbidden) {
            if ($this->has($forbidden)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'server_selects_billing_account',
                    'message' => 'The server selects the billing account.',
                ], 422));
            }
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
}
