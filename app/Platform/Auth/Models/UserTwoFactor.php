<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * @property int                 $id
 * @property int                 $user_id
 * @property string              $secret_encrypted
 * @property string|null         $secret              decrypted accessor
 * @property \Carbon\Carbon|null $confirmed_at
 * @property \Carbon\Carbon|null $last_verified_at
 */
class UserTwoFactor extends Model
{
    protected $table = 'user_two_factor';

    protected $fillable = [
        'user_id',
        'secret_encrypted',
        'confirmed_at',
        'last_verified_at',
    ];

    protected $hidden = [
        'secret_encrypted',
        'secret',
    ];

    protected function casts(): array
    {
        return [
            'confirmed_at'      => 'datetime',
            'last_verified_at'  => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /**
     * Plaintext secret accessor/mutator. Decryption is wrapped in try/catch
     * because rotating APP_KEY invalidates existing payloads — in that case
     * we return null and force re-enrolment rather than throwing into the
     * auth flow.
     */
    protected function secret(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                if (empty($this->secret_encrypted)) {
                    return null;
                }
                try {
                    return Crypt::decryptString($this->secret_encrypted);
                } catch (Throwable) {
                    return null;
                }
            },
            set: fn (?string $plain) => [
                'secret_encrypted' => $plain === null ? '' : Crypt::encryptString($plain),
            ],
        );
    }
}
