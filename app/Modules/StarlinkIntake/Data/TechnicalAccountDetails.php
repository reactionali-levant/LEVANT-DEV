<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use Illuminate\Support\Facades\Validator;

/**
 * The two answers of «إضافة حساب تقني» (owner, 2026-10-22): «الإيميل» and
 * «الرقم», as they are stored in the request's payload.
 *
 * One definition for every surface that files the request — the bot's wizard
 * step and `SenderRequestSubmissionService`, which every surface reaches — so
 * an answer the bot accepts is exactly what the submission files, and a caller
 * that skipped the wizard cannot file a value the wizard would have refused.
 *
 * ## الرقم is opaque
 *
 * The owner named it «الرقم» and nothing more, so it is stored as the
 * requester typed it, trimmed: never cast to a number (a leading zero is part
 * of it), never read as a phone number. Bounded, and a line break or another
 * control character is refused rather than stored.
 */
final readonly class TechnicalAccountDetails
{
    public const EMAIL_KEY = 'technical_email';

    public const NUMBER_KEY = 'technical_number';

    /** The length every other e-mail field on the platform validates against. */
    public const EMAIL_MAX = 255;

    public const NUMBER_MAX = 64;

    private function __construct(
        public string $email,
        public string $number,
    ) {}

    /** The e-mail as it is stored, or null when it is not one. */
    public static function email(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $value = trim($raw);
        $valid = Validator::make(
            ['email' => $value],
            ['email' => ['required', 'string', 'email', 'max:'.self::EMAIL_MAX]],
        )->passes();

        return $valid ? $value : null;
    }

    /** الرقم as it is stored, or null when it cannot be. */
    public static function number(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $value = trim($raw);
        if ($value === '' || mb_strlen($value) > self::NUMBER_MAX || preg_match('/\p{Cc}/u', $value) !== 0) {
            return null;
        }

        return $value;
    }

    /** Both answers from a stored or submitted payload, or null when either is missing or invalid. */
    public static function fromPayload(mixed $payload): ?self
    {
        if (! is_array($payload)) {
            return null;
        }
        $email = self::email($payload[self::EMAIL_KEY] ?? null);
        $number = self::number($payload[self::NUMBER_KEY] ?? null);

        return $email === null || $number === null ? null : new self($email, $number);
    }

    /** @return array{technical_email:string,technical_number:string} */
    public function payload(): array
    {
        return [self::EMAIL_KEY => $this->email, self::NUMBER_KEY => $this->number];
    }
}
