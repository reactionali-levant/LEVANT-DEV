<?php

declare(strict_types=1);

namespace App\Platform\Support;

/**
 * The sentence to send beside a refusal code, when a controller has none of
 * its own — chosen by what KIND of refusal it is.
 *
 * The provider-billing controllers sent «البيانات المُرسلة غير صالحة.» with
 * every non-403 code — a refused correction (`settlement_conflict`, 409), a
 * missing entry (404) and a server fault alike — and «متاح للمسؤولين فقط» with
 * every 403, to Finance users refused a named permission (FE-05). The code is
 * still what a client branches on; this only keeps the sentence true.
 */
final class ErrorMessage
{
    public static function forStatus(int $status): string
    {
        return match (true) {
            $status === 403 => __('platform.permission_denied'),
            $status === 404 => __('platform.errors.not_found'),
            $status === 409 => __('platform.errors.conflict'),
            $status === 422 => __('platform.validation_error'),
            $status >= 500 => __('platform.errors.internal'),
            default => __('platform.errors.generic'),
        };
    }
}
