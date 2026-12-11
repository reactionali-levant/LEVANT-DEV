<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

/**
 * Why Billing pressed «لم يتم التفعيل» — the structured catalog.
 *
 * The machine code is the stable key (stored in
 * `intake_activation_jobs.failure_reason_code`, never localised); the Arabic
 * label is presentation for the button and for `failure_reason`. Adding a
 * reason the owner asks for later is one case plus one label line — the
 * keyboard, the callback route and the storage all read this enum.
 *
 * `Other` is deliberately not a concluding reason: choosing it opens the
 * existing typed free-text flow, and every free-text reason — Telegram or web
 * — is stamped with it, so the code column is complete without guessing.
 *
 * `EmailUsed` is not a concluding reason either, and not a failure of the
 * request. The supplier found that the generated Starlink email is already
 * taken — a fact about LEVANT's stock, not about the requester's device — so
 * choosing it offers «خذ التالي» (`ActivationRolloverService`): the account is
 * blocked and the SAME request continues on the next attempt. Only that
 * attempt's job carries the code; the request never does.
 */
enum ActivationFailureReason: string
{
    case AlreadyActivated = 'already_activated';
    case InvalidSerial = 'invalid_serial';
    case EmailUsed = 'email_used';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AlreadyActivated => 'الجهاز مفعل بالفعل',
            self::InvalidSerial => 'Serial Number غير صحيح',
            self::EmailUsed => 'الايميل مستخدم',
            self::Other => 'سبب آخر',
        };
    }

    /**
     * The one-tap conclusions the reason keyboard offers, in display order.
     *
     * @return list<self>
     */
    public static function structured(): array
    {
        return [self::AlreadyActivated, self::InvalidSerial];
    }
}
