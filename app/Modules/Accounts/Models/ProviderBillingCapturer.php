<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which billing mailboxes one person may record supplier cost for.
 *
 * LEVANT has no session on starlink.com, so the supplier's claim about which
 * Starlink Billing login they are signed into cannot be verified. The claim
 * therefore grants nothing — it only SELECTS among the rows here, which an
 * administrator issued with `platform:assign-provider-billing-capturer`.
 *
 * No row means no capture. That is the fail-closed half, and it is why the
 * permission alone is not enough.
 *
 * @property int $user_id
 * @property string $billing_account
 * @property bool $is_active
 */
final class ProviderBillingCapturer extends Model
{
    protected $table = 'provider_billing_capturers';

    /** @var list<string> */
    protected $fillable = ['user_id', 'billing_account', 'is_active'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
