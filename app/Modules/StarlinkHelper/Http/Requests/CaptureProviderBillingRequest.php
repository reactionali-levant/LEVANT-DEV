<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use App\Modules\Accounts\ValueObjects\BillingDueDate;
use App\Modules\Accounts\ValueObjects\UsdAmount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What the supplier's extension may say about one payment.
 *
 * The shape is deliberately small. Everything the provider states — the ACC,
 * the due date, the currency, the payment ids — is EVIDENCE, carried so the
 * entry can be reconciled later. Exactly one field is a business decision:
 * `amount_usd`, typed by the person who paid.
 *
 * Two families of key are refused rather than ignored, because an ignored
 * parameter reads to the next maintainer like an accepted one:
 *
 *  - `starlink_account_id`, `account_id`, `account_number` — the client never
 *    names a LEVANT row. The only locator is `acc`, resolved server-side by
 *    exact match.
 *  - `billing_month`, `match_state`, `recorded_by` — server decisions. The
 *    month in particular is derived from `due_date` and never received, which
 *    is what keeps "arbitrary month" off the threat list.
 */
final class CaptureProviderBillingRequest extends FormRequest
{
    /** Coarse only. The person and the mailbox are authorised in the controller. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            // The client's idempotency key. A repeat of the same uuid is the
            // same request arriving twice, never a second cost.
            'submission_uuid' => ['required', 'uuid'],

            // The provider's account reference for the SELECTED account. A
            // capture-time locator, not permanent device identity — the
            // Serial -> KIT -> UT architecture is untouched by this feature.
            'acc' => ['required', 'string', 'max:64'],

            /*
             * The Starlink Billing address the extension is signed in as.
             *
             * A CLAIM. It selects among mailboxes this person was already
             * assigned and grants nothing on its own — see
             * ProviderBillingAuthorizer::resolveMailbox().
             */
            'provider_billing_email' => ['required', 'string', 'max:190'],

            /*
             * The only manual financial input, and the only number that becomes
             * LEVANT's cost.
             *
             * WHOLE DOLLARS in integer syntax: `115`, not `115.50` and not
             * `115.00`. The owner's rule is that packages are priced in whole
             * dollars, so the decimal point never carries information — and
             * accepting two spellings of one number would mean every consumer
             * had to decide which one it emits.
             *
             * Not `numeric`, which accepts `1e5` and `0x1A`, and not a float
             * anywhere. Storage stays DECIMAL(12,2) and reads return `115.00`;
             * that is the READ contract and deliberately not the write one.
             * `UsdAmount` is where both are stated.
             */
            'amount_usd' => ['required'],

            // Which invoice is being paid. The month is derived from it.
            'due_date' => ['required', 'date_format:Y-m-d'],

            // Deliberate second entry for an ACC and month that already has one.
            'acknowledge_duplicate' => ['sometimes', 'boolean'],

            /*
             * The supplier's own words about this payment — a rare package, an
             * unusual arrangement, a clarification the number cannot carry.
             *
             * Optional, and CONTEXT rather than money: nothing reads it to
             * decide anything. It becomes part of the historical capture and is
             * never editable afterwards, because restating a committed payment
             * is what the append-only correction is for.
             */
            'supplier_note' => ['nullable', 'string', 'max:1000'],

            /*
             * Which operation this payment was for.
             *
             * Shape only here — whether it is REQUIRED, and which values are
             * allowed, depends on the mode the server derives from the provider
             * login, so that decision lives in the capture service where the
             * mode is known. Validating it as required here would reject a
             * legitimate mailbox capture, which never sends one.
             */
            'operation_type' => ['nullable', 'string', 'max:32'],

            // ---- provider evidence, all optional, none of it authoritative --
            'provider_subject_id' => ['nullable', 'string', 'max:64'],
            'provider_currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'provider_amount' => ['nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'provider_payment_public_id' => ['nullable', 'string', 'max:64'],
            'provider_processor_charge_id' => ['nullable', 'string', 'max:128'],
            'provider_paid_at' => ['nullable', 'date'],

            /*
             * ---- invoice attribution -----------------------------------
             *
             * Which Starlink invoice this payment settled, as the extension
             * found it. Shape only here; every rule that decides whether the
             * two halves agree lives in ProviderInvoiceAttributionResolver,
             * because it is a relationship between the payment and the
             * invoices rather than a property of either.
             *
             * All optional. A capture with no attribution is an ordinary
             * capture — Starlink publishes the link a short while after the
             * charge, and refusing the money until it appears would trade a
             * known payment for an unknown one.
             *
             * The resulting STATE is never accepted, only derived. A client
             * that could send `attributed` could assert an attribution the
             * provider never made.
             */
            'provider_payment' => ['nullable', 'array'],
            'provider_payment.publicId' => ['nullable', 'string', 'max:64'],
            'provider_payment.status' => ['nullable', 'string', 'max:32'],
            'provider_payment.amount' => ['nullable'],
            'provider_payment.currencyCode' => ['nullable', 'string', 'max:8'],
            'provider_payment.paymentDate' => ['nullable', 'string', 'max:64'],
            'provider_payment.appliedInvoiceNumbers' => ['nullable', 'array', 'max:50'],
            'provider_payment.appliedInvoiceNumbers.*' => ['string', 'max:128'],

            // A ceiling rather than a promise: one payment settling more than a
            // handful of invoices is a provider anomaly, and an unbounded array
            // is an unbounded write.
            'provider_invoices' => ['nullable', 'array', 'max:50'],
            'provider_invoices.*' => ['array'],
            'provider_invoices.*.payableEntityReferenceId' => ['required', 'string', 'max:128'],
            'provider_invoices.*.accountNumber' => ['nullable', 'string', 'max:64'],
            'provider_invoices.*.paymentDueDate' => ['nullable', 'string', 'max:64'],
            'provider_invoices.*.payableEntityCreatedDate' => ['nullable', 'string', 'max:64'],
            'provider_invoices.*.totalAmount' => ['nullable'],
            'provider_invoices.*.isoCurrencyCode' => ['nullable', 'string', 'max:8'],
            'provider_invoices.*.payableEntityType' => ['nullable', 'integer'],
            'provider_invoices.*.payableEntityStatus' => ['nullable', 'integer'],

            /*
             * WHY the extension could not resolve attribution.
             *
             * Diagnostic only, and validated against the resolver's own
             * allow-list there — the STATE stays derived from the evidence, so
             * a client writing a note cannot assert an outcome. Bounded here to
             * a short string so it cannot become a free-text channel into the
             * audit trail.
             */
            'provider_attribution_note' => ['nullable', 'string', 'max:64'],

            /*
             * ---- the billing cycle's evidence --------------------------
             *
             * The cycle is what Starlink PUBLISHES for the account, read from
             * `/subscriptions/query`. It is not inferred from what the account
             * has paid: a reactivation was observed resuming a cycle that began
             * two weeks earlier, and a terminated account was observed
             * publishing a start date that kept rolling a year past the end of
             * real billing.
             *
             * Shape only here. `CurrentBillingCycleResolver` decides; a client
             * sends the provider's own fields and may never send a month, a due
             * date or a state.
             *
             * Minimum necessary. The resolver requires three of these:
             * `customerAccountId` ties the answer to the account (the request
             * carries no ACC, so the echoed one is the only identity), and the
             * two dates are the cycle and the proof it is current.
             * `subscriptionNumber` and `billingDayOfMonth` are diagnostic and
             * can never make a valid cycle unresolved. The provider's `status`
             * is deliberately NOT accepted: its enum is not understood and it
             * is not persisted, so carrying it across a trust boundary on a
             * financial path buys nothing.
             */
            'provider_current_cycle' => ['nullable', 'array'],
            'provider_current_cycle.customerAccountId' => ['nullable', 'string', 'max:64'],
            'provider_current_cycle.subscriptionNumber' => ['nullable', 'string', 'max:64'],
            'provider_current_cycle.previousDueDate' => ['nullable', 'string', 'max:64'],
            'provider_current_cycle.nextDueDate' => ['nullable', 'string', 'max:64'],
            'provider_current_cycle.billingDayOfMonth' => ['nullable'],

            /*
             * WHY the extension sent no cycle evidence.
             *
             * Diagnostic only, validated against `ProviderCycleNote`'s own
             * allow-list — the STATE stays derived from the evidence, so a
             * client writing a note cannot assert an outcome. Bounded here so
             * it cannot become a free-text channel into a financial row.
             *
             * It exists so that a provider that published no cycle stays
             * distinguishable from a request that failed and from the
             * extension's own code throwing. Collapsing those three is what let
             * a `ReferenceError` survive three releases.
             */
            'provider_current_cycle_note' => ['nullable', 'string', 'max:64'],

            /*
             * The cycle start the SUPPLIER chose, for an account Starlink
             * publishes no cycle for.
             *
             * Deliberately its own key rather than a reuse of `due_date`: that
             * one names which INVOICE was settled and may be months earlier,
             * and conflating the two would make one field mean two things on a
             * row managers reconcile against.
             *
             * `date_format:Y-m-d` and nothing else. It is exact — verified
             * against this project's own validator, it refuses `2026-02-31`,
             * `2026-13-01`, `2026-2-8`, a provider `T00:00:00` suffix and any
             * relative expression — so a day/month/year picker cannot produce
             * a date that silently rolls into the next month. A calendar day
             * carries no timezone and none is applied.
             *
             * OPTIONAL, and that is a compatibility decision rather than
             * laxity: an older extension sends nothing here, and refusing the
             * request would lose a real payment over a missing date. Absent
             * simply means the row stays unresolved exactly as it does today.
             * Whether the supplier is ALLOWED to use it is decided on the
             * server from the provider evidence, never from this field's
             * presence.
             */
            'supplier_cycle_start' => ['nullable', 'date_format:Y-m-d'],

            /*
             * ---- DEPRECATED, accepted so an older extension is not refused --
             *
             * The payment-attempt history no longer decides anything: no
             * financial value reads it. The rules stay so a client that still
             * sends it is not rejected, which is what lets the transition
             * extension ship BEFORE the server that reads the cycle and keeps
             * any field release from producing a review storm. Removed from the
             * extension first, from here afterwards — never the reverse.
             */
            'provider_payment_history' => ['nullable', 'array', 'max:120'],
            'provider_payment_history.*' => ['array'],
            'provider_payment_history.*.status' => ['nullable', 'string', 'max:32'],
            'provider_payment_history.*.paidDate' => ['nullable', 'string', 'max:64'],
            'provider_payment_history.*.paymentDate' => ['nullable', 'string', 'max:64'],
            'provider_payment_history.*.publicId' => ['nullable', 'string', 'max:64'],
            'provider_history_note' => ['nullable', 'string', 'max:64'],

            /*
             * Also deprecated, and deliberately still ACCEPTED rather than
             * refused.
             *
             * Extension 0.8.5 is in the field and sends this at the top level,
             * read from `accounts/v2/accounts` — the endpoint the provider
             * evidence rejects as a cycle source. The server now takes the day
             * from the cycle response instead and ignores this. Refusing it
             * would 422 every capture from an extension that has not been
             * updated yet, which is precisely the field breakage the staged
             * rollout exists to avoid.
             */
            'billing_day_of_month' => [
                'nullable', 'integer', 'between:1,'.BillingDueDate::PROVIDER_MAX_DAY,
            ],
        ];
    }

    /**
     * The whole-dollar contract, stated once in the value object.
     *
     * Duplicating the pattern as a `regex:` rule would put the money contract in
     * two files that could disagree. `UsdAmount::tryParse()` is the single
     * definition, and every writer — capture, correction, whatever comes next —
     * gets the same answer from it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if (UsdAmount::tryParse($this->input('amount_usd')) === null) {
                $v->errors()->add('amount_usd', __('platform.validation_error'));
            }
        });
    }

    protected function prepareForValidation(): void
    {
        foreach ([
            'starlink_account_id', 'account_id', 'account_number',
            'billing_month', 'match_state', 'recorded_by', 'recorded_by_user_id',
            'billing_account', 'public_id',
            // Derived from the evidence, never claimed. A client able to send
            // `attributed` could assert a provider relationship that does not
            // exist, which is the one thing this whole feature is for.
            'invoice_attribution_state', 'invoice_attribution_note',
            /*
             * The billing CYCLE is derived from the provider's published
             * cycle, never claimed. A client able to assert a period could
             * file this month's
             * cost into one finance had already closed — the same threat the
             * derived `billing_month` closes, on a field managers reconcile
             * against.
             */
            'billing_period_month', 'billing_period_state', 'billing_period_reason',
            'billing_period_anchor_failed_at', 'billing_period_previous_paid_at',
            'billing_due_date',
            // The new cycle columns join the same list. A client able to assert
            // a boundary or a provenance could claim the provider proved a
            // cycle it never published, or claim a human confirmed one nobody
            // did — which is what makes a later correction refuse to overwrite.
            'billing_cycle_next_boundary_on', 'billing_period_source',
        ] as $forbidden) {
            if ($this->has($forbidden)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'validation_error',
                    'message' => __('platform.validation_error'),
                    'errors' => [$forbidden => [__('platform.validation_error')]],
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
