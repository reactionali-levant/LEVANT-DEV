<?php

declare(strict_types=1);

namespace App\Platform\Extensions;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Platform-wide help link surfaced on /extensions above the extension
 * cards. Admin-curated, per-platform (NOT per-extension).
 *
 * `created_by_user_id` / `updated_by_user_id` are written via service
 * methods (forceFill) — they're not in $fillable so a stray PUT body
 * can't reassign attribution.
 */
final class PlatformHelpLink extends Model
{
    use HasFactory;

    protected $table = 'platform_help_links';

    protected $fillable = [
        'title',
        'url',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }
}
