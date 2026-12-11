<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates POST /api/latest-code.
 *
 *  - `alias` accepts either a short alias ("m600", "bg-25") or a full email.
 *  - We strictly limit the character set so user input can never be used to
 *    smuggle CR/LF into the IMAP connection string or shell-escape into logs.
 *  - `fresh_within_seconds` (optional) asks for a code that ARRIVED within
 *    that many seconds of this request. The sign-in assist sends it, measured
 *    from the moment Sign In was pressed, so a code from an earlier attempt is
 *    never handed back as this attempt's. A duration rather than a timestamp:
 *    the browser's clock is not the server's, but elapsed time is the same on
 *    both.
 */
class LatestCodeRequest extends FormRequest
{
    /** The longest window a client may ask for — the reset flow's own default. */
    public const MAX_FRESH_WITHIN_SECONDS = 900;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'alias' => [
                'required',
                'string',
                'min:1',
                'max:120',
                // Letters, digits, dot, hyphen, underscore, plus, @ — nothing else.
                'regex:/^[A-Za-z0-9._\-+@]+$/',
            ],
            // Refused, never ignored, when malformed: a window the server
            // silently dropped would hand back the stale code it exists to stop.
            'fresh_within_seconds' => [
                'nullable',
                'integer',
                'min:1',
                'max:'.self::MAX_FRESH_WITHIN_SECONDS,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'alias.regex' => __('platform.starlink.alias_invalid_chars'),
        ];
    }

    /**
     * Normalize input to a single canonical field `alias`. Accept three names
     * in priority order: alias_or_email (Chrome extension, preferred), alias
     * (legacy), email (legacy). Anything missing or non-string is dropped.
     */
    protected function prepareForValidation(): void
    {
        $candidates = ['alias_or_email', 'alias', 'email'];
        foreach ($candidates as $key) {
            $value = $this->input($key);
            if (is_string($value) && trim($value) !== '') {
                $this->merge(['alias' => trim($value)]);
                break;
            }
        }
    }
}
