<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class StoreIntakeOperatorRequest extends FormRequest
{
    /**
     * Creating an Operator is the record AND puts its user's chat on duty as
     * an Operator — the bot answers that chat as one from then on — so both
     * authorities are asked, and nothing else confers either.
     *
     * Decided here, before the rules run: `exists:users,id` would otherwise
     * answer an unauthorised caller whether a user id exists.
     */
    public function authorize(IntakeIdentityManagementAuthorizer $authorizer): bool
    {
        $actor = $this->user();

        return $actor !== null && $authorizer->allows(
            $actor,
            IntakeIdentityManagementAuthorizer::OPERATOR,
            lifecycle: true,
            telegram: true,
        );
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            // A disabled or deleted person is refused under the user's lock
            // (`OperatorTelegramBinding::create()`), with this same answer.
            'user_id' => ['required', 'integer', 'exists:users,id'],
            /*
             * The Operator's chat is its user's (2026-10-17), copied by the
             * server from `users.telegram_chat_id`. A typed one was a second,
             * independently writable value for one person, and is refused by
             * name rather than ignored.
             */
            'telegram_id' => ['prohibited'],
            // The relay group is set after the Operator exists, from the
            // Operators page (`PATCH .../operators/{id}`), as it always was —
            // creating one names the person, not a group. Refused by name
            // rather than ignored.
            'relay_chat_id' => ['prohibited'],
            'relay_chat_title' => ['prohibited'],
            'relay_enabled' => ['prohibited'],
        ];
    }

    /** The platform's refusal shape, not the framework's bare "unauthorized". */
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->json(['code' => 'permission_denied'], 403));
    }
}
