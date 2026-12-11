<?php

declare(strict_types=1);

namespace App\Platform\Admin\Requests;

use App\Platform\SystemLogs\SystemLogReader;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What a client may say about which log entries it wants.
 *
 * The important rule is the first one: `file` is a 32-character hex id that
 * `LogFileCatalog` minted, and nothing else is a valid value. A path, a
 * filename, a traversal sequence and an encoded traversal sequence all fail the
 * pattern here, before any code goes near the filesystem — the catalog then
 * resolves the id by enumerating, so the string is never turned into a path at
 * all.
 *
 * `per_page` is capped rather than clamped, so a client asking for ten thousand
 * entries is told no instead of quietly receiving a hundred and believing it
 * got everything.
 */
final class SystemLogQueryRequest extends FormRequest
{
    /** The route's middleware is the authorization; this is shape only. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'file' => ['nullable', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'level' => ['nullable', 'string', 'in:ERROR,WARNING,INFO,DEBUG'],
            'module' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:200'],
            'cursor' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.SystemLogReader::MAX_LIMIT],
        ];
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
